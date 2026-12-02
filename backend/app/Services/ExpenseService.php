<?php

namespace App\Services;

use App\Models\AccountingCategory;
use App\Models\AccountingTransaction;
use App\Models\Expense;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransaction;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    public function __construct(
        private readonly TreasuryService $treasuryService,
        private readonly AccountingService $accountingService,
        private readonly ActivityLogger $logger,
    ) {}

    public function submit(Expense $expense, string $actorUserId): Expense
    {
        $this->assertTransition($expense, Expense::STATUS_SUBMITTED);
        $expense->status = Expense::STATUS_SUBMITTED;
        $expense->save();
        $this->activity('soumise', $expense);

        return $expense;
    }

    public function approve(Expense $expense, string $actorUserId): Expense
    {
        $this->assertTransition($expense, Expense::STATUS_APPROVED);
        // P12 (retour du 01/12) : une seule personne ne peut pas créer, approuver
        // et payer la même dépense. L'approbation revient à une autre personne
        // que le demandeur (le paiement peut rester à la caissière qui l'a saisie).
        abort_if(
            $expense->requested_by !== null && $expense->requested_by === $actorUserId,
            422,
            'Vous avez créé cette dépense : elle doit être approuvée par une autre personne.'
        );
        $expense->status = Expense::STATUS_APPROVED;
        $expense->approved_by = $actorUserId;
        $expense->approved_at = now();
        $expense->rejected_by = null;
        $expense->rejection_reason = null;
        $expense->save();
        $this->activity('approuvée', $expense);

        return $expense;
    }

    public function reject(Expense $expense, string $reason, string $actorUserId): Expense
    {
        abort_if(trim($reason) === '', 422, 'Une raison de rejet est obligatoire.');
        $this->assertTransition($expense, Expense::STATUS_REJECTED);

        $expense->status = Expense::STATUS_REJECTED;
        $expense->rejected_by = $actorUserId;
        $expense->rejection_reason = $reason;
        $expense->save();
        $this->activity("rejetée ({$reason})", $expense);

        return $expense;
    }

    public function pay(Expense $expense, string $accountId, string $actorUserId): Expense
    {
        $this->assertTransition($expense, Expense::STATUS_PAID);

        // P12 : jamais de paiement sans justificatif (facture, reçu, photo…).
        abort_if(
            blank($expense->justification_path),
            422,
            'Ajoutez le justificatif de la dépense avant de la payer.'
        );
        // Ceinture et bretelles : celui qui a créé ET approuvé ne paie pas.
        abort_if(
            $expense->requested_by === $actorUserId && $expense->approved_by === $actorUserId,
            422,
            'Une même personne ne peut pas créer, approuver et payer une dépense.'
        );

        $account = TreasuryAccount::where('id', $accountId)->where('is_active', true)->first();
        abort_if(! $account, 422, 'Compte de trésorerie inexistant ou inactif.');
        abort_if(
            $expense->agency_id !== null && $account->agency_id !== $expense->agency_id,
            422,
            "La caisse choisie n'appartient pas à l'agence de la dépense."
        );
        // Dépense de l'Administration : payée depuis une caisse de l'Administration du même pays.
        abort_if(
            $expense->agency_id === null && $expense->country_id !== null
                && ($account->agency_id !== null || $account->country_id !== $expense->country_id),
            422,
            "Une dépense de l'Administration se paie depuis une caisse de l'Administration du même pays."
        );

        // Point 12 : une dépense ne peut pas mettre la caisse en négatif.
        abort_if(
            (float) $expense->amount > $this->treasuryService->balanceFor($account),
            422,
            'Solde insuffisant dans cette caisse.'
        );

        DB::transaction(function () use ($expense, $account, $actorUserId) {
            $this->treasuryService->recordMovement(
                account: $account,
                direction: 'out',
                amount: (float) $expense->amount,
                label: "Dépense {$expense->number}",
                sourceType: 'expense',
                sourceId: $expense->id,
                category: $expense->category?->name ?: 'depense',
                reference: $expense->number,
                createdBy: $actorUserId,
            );

            $this->writeExpenseAccounting($expense, $account, $actorUserId);

            $expense->status = Expense::STATUS_PAID;
            $expense->treasury_account_id = $account->id;
            $expense->paid_by = $actorUserId;
            $expense->paid_at = now();
            $expense->save();
        });

        $this->activity('payée', $expense);

        return $expense;
    }

    public function close(Expense $expense, string $actorUserId): Expense
    {
        $this->assertTransition($expense, Expense::STATUS_CLOSED);
        $expense->status = Expense::STATUS_CLOSED;
        $expense->save();
        $this->activity('clôturée', $expense);

        return $expense;
    }

    public function reopen(Expense $expense, string $actorUserId): Expense
    {
        abort_if($expense->cancelled_at !== null, 422, 'Cette dépense est annulée.');
        if ($expense->status !== Expense::STATUS_REJECTED) {
            abort(422, 'Seule une dépense rejetée peut être rouverte.');
        }
        $expense->status = Expense::STATUS_DRAFT;
        $expense->rejected_by = null;
        $expense->rejection_reason = null;
        $expense->save();
        $this->activity('rouverte', $expense);

        return $expense;
    }

    public function cancel(Expense $expense, string $actorUserId): Expense
    {
        abort_if($expense->cancelled_at !== null, 422, 'Cette dépense est déjà annulée.');

        DB::transaction(function () use ($expense, $actorUserId) {
            // Dépense déjà payée : on remet l'argent en caisse et on supprime
            // l'écriture comptable correspondante.
            if (in_array($expense->status, [Expense::STATUS_PAID, Expense::STATUS_CLOSED], true)) {
                $this->reversePaidOutcome($expense, $actorUserId);
            }

            $expense->cancelled_at = now();
            $expense->cancelled_by = $actorUserId;
            $expense->save();
        });

        $this->activity('annulée', $expense);

        return $expense;
    }

    private function reversePaidOutcome(Expense $expense, string $actorUserId): void
    {
        $transactions = TreasuryTransaction::query()
            ->where('source_type', 'expense')
            ->where('source_id', $expense->id)
            ->where('direction', 'out')
            ->get();

        foreach ($transactions as $transaction) {
            $alreadyReversed = TreasuryTransaction::query()
                ->where('source_type', 'reversal')
                ->where('source_id', $transaction->id)
                ->exists();

            if (! $alreadyReversed) {
                $this->treasuryService->reverse($transaction, $actorUserId);
            }
        }

        AccountingTransaction::query()
            ->where('reference', $expense->number)
            ->where('type', 'expense')
            ->delete();
    }

    private function assertTransition(Expense $expense, string $target): void
    {
        abort_if($expense->cancelled_at !== null, 422, 'Cette dépense est annulée.');

        $allowed = match ($target) {
            Expense::STATUS_SUBMITTED => in_array($expense->status, [Expense::STATUS_DRAFT], true),
            Expense::STATUS_APPROVED => in_array($expense->status, [Expense::STATUS_SUBMITTED], true),
            Expense::STATUS_REJECTED => in_array($expense->status, [Expense::STATUS_SUBMITTED], true),
            Expense::STATUS_PAID => in_array($expense->status, [Expense::STATUS_APPROVED], true),
            Expense::STATUS_CLOSED => in_array($expense->status, [Expense::STATUS_PAID], true),
            default => false,
        };

        abort_if(! $allowed, 422, "Transition '{$expense->status}' → '{$target}' interdite.");
    }

    private function writeExpenseAccounting(Expense $expense, TreasuryAccount $account, string $actorUserId): void
    {
        $category = AccountingCategory::where('id', $expense->category_id)->where('type', 'expense')->first();
        abort_if(! $category, 422, 'La catégorie comptable de la dépense doit être de type dépense.');

        // T3.12 : une dépense payée sur le budget pub d'un client reste une
        // sortie de caisse, mais n'est pas une dépense d'exploitation — elle est
        // marquée pour être exclue des synthèses, comme le budget l'est du CA.
        $passThrough = (bool) $expense->is_pass_through;

        AccountingTransaction::create([
            'number' => $this->accountingService->nextNumber(),
            'agency_id' => $expense->agency_id,
            'country_id' => $expense->country_id ?? ($expense->agency_id ? null : $account->country_id),
            'department_id' => $expense->department_id,
            'category_id' => $category->id,
            'treasury_account_id' => $account->id,
            'type' => 'expense',
            'is_pass_through' => $passThrough,
            'label' => ($passThrough ? 'Budget pub client — dépense ' : 'Dépense ')."{$expense->number} — {$category->name}",
            'reference' => $expense->number,
            'amount' => (float) $expense->amount,
            'transacted_at' => now(),
            'operator_id' => $actorUserId,
            'note' => $expense->note,
            'beneficiary' => $account->name,
            'justification' => $expense->justification_path,
        ]);
    }

    private function activity(string $action, Expense $expense): void
    {
        $this->logger->log(
            action: 'expense',
            entityType: 'expense',
            entityId: $expense->id,
            description: "Dépense {$expense->number} {$action} (".$expense->amount.' FCFA)',
            oldValues: null,
            newValues: ['status' => $expense->status, 'amount' => (float) $expense->amount],
        );
    }
}