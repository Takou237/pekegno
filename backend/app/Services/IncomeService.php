<?php

namespace App\Services;

use App\Models\AccountingCategory;
use App\Models\AccountingTransaction;
use App\Models\Income;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Circuit des entrées d'argent hors facture, pendant de ExpenseService :
 * la caisse n'est créditée qu'à l'encaissement, après validation.
 */
class IncomeService
{
    public function __construct(
        private readonly TreasuryService $treasuryService,
        private readonly AccountingService $accountingService,
        private readonly ActivityLogger $logger,
    ) {}

    public function submit(Income $income, string $actorUserId): Income
    {
        $this->assertTransition($income, Income::STATUS_SUBMITTED);
        $income->status = Income::STATUS_SUBMITTED;
        $income->save();
        $this->activity('soumise', $income);

        return $income;
    }

    public function approve(Income $income, string $actorUserId): Income
    {
        $this->assertTransition($income, Income::STATUS_APPROVED);
        abort_if(
            $income->requested_by !== null && $income->requested_by === $actorUserId,
            422,
            'Vous avez créé cette entrée : elle doit être approuvée par une autre personne.'
        );
        $income->status = Income::STATUS_APPROVED;
        $income->approved_by = $actorUserId;
        $income->approved_at = now();
        $income->rejected_by = null;
        $income->rejection_reason = null;
        $income->save();
        $this->activity('approuvée', $income);

        return $income;
    }

    public function reject(Income $income, string $reason, string $actorUserId): Income
    {
        abort_if(trim($reason) === '', 422, 'Une raison de rejet est obligatoire.');
        $this->assertTransition($income, Income::STATUS_REJECTED);

        $income->status = Income::STATUS_REJECTED;
        $income->rejected_by = $actorUserId;
        $income->rejection_reason = $reason;
        $income->save();
        $this->activity("rejetée ({$reason})", $income);

        return $income;
    }

    public function receive(Income $income, string $accountId, string $actorUserId): Income
    {
        $this->assertTransition($income, Income::STATUS_RECEIVED);

        abort_if(
            blank($income->justification_path),
            422,
            "Ajoutez le justificatif de l'entrée avant de l'encaisser."
        );
        abort_if(
            $income->requested_by === $actorUserId && $income->approved_by === $actorUserId,
            422,
            'Une même personne ne peut pas créer, approuver et encaisser une entrée.'
        );

        $account = TreasuryAccount::where('id', $accountId)->where('is_active', true)->first();
        abort_if(! $account, 422, 'Compte de trésorerie inexistant ou inactif.');
        abort_if(
            $income->agency_id !== null && $account->agency_id !== $income->agency_id,
            422,
            "La caisse choisie n'appartient pas à l'agence de l'entrée."
        );
        abort_if(
            $income->agency_id === null && $income->country_id !== null
                && ($account->agency_id !== null || $account->country_id !== $income->country_id),
            422,
            "Une entrée de l'Administration s'encaisse dans une caisse de l'Administration du même pays."
        );

        $category = AccountingCategory::where('id', $income->category_id)->where('type', 'income')->first();
        abort_if(! $category, 422, "La catégorie comptable de l'entrée doit être de type recette.");

        DB::transaction(function () use ($income, $account, $category, $actorUserId) {
            $this->treasuryService->recordMovement(
                account: $account,
                direction: 'in',
                amount: (float) $income->amount,
                label: "Entrée {$income->number}",
                sourceType: 'income',
                sourceId: $income->id,
                category: $category->name,
                reference: $income->number,
                createdBy: $actorUserId,
            );

            AccountingTransaction::create([
                'number' => $this->accountingService->nextNumber(),
                'agency_id' => $income->agency_id,
                'country_id' => $income->country_id ?? ($income->agency_id ? null : $account->country_id),
                'department_id' => $income->department_id,
                'category_id' => $category->id,
                'treasury_account_id' => $account->id,
                'type' => 'income',
                'label' => "Entrée {$income->number} — {$category->name}",
                'reference' => $income->number,
                'amount' => (float) $income->amount,
                'transacted_at' => now(),
                'operator_id' => $actorUserId,
                'note' => $income->note,
                'beneficiary' => $account->name,
                'justification' => $income->justification_path,
            ]);

            $income->status = Income::STATUS_RECEIVED;
            $income->treasury_account_id = $account->id;
            $income->received_by = $actorUserId;
            $income->received_at = now();
            $income->save();
        });

        $this->activity('encaissée', $income);

        return $income;
    }

    public function close(Income $income, string $actorUserId): Income
    {
        $this->assertTransition($income, Income::STATUS_CLOSED);
        $income->status = Income::STATUS_CLOSED;
        $income->save();
        $this->activity('clôturée', $income);

        return $income;
    }

    public function reopen(Income $income, string $actorUserId): Income
    {
        abort_if($income->cancelled_at !== null, 422, 'Cette entrée est annulée.');
        abort_if($income->status !== Income::STATUS_REJECTED, 422, 'Seule une entrée rejetée peut être rouverte.');

        $income->status = Income::STATUS_DRAFT;
        $income->rejected_by = null;
        $income->rejection_reason = null;
        $income->save();
        $this->activity('rouverte', $income);

        return $income;
    }

    public function cancel(Income $income, string $actorUserId): Income
    {
        abort_if($income->cancelled_at !== null, 422, 'Cette entrée est déjà annulée.');

        DB::transaction(function () use ($income, $actorUserId) {
            if (in_array($income->status, [Income::STATUS_RECEIVED, Income::STATUS_CLOSED], true)) {
                $this->reverseReceipt($income, $actorUserId);
            }

            $income->cancelled_at = now();
            $income->cancelled_by = $actorUserId;
            $income->save();
        });

        $this->activity('annulée', $income);

        return $income;
    }

    /** Retire l'argent de la caisse et supprime l'écriture comptable de l'entrée. */
    private function reverseReceipt(Income $income, string $actorUserId): void
    {
        $transactions = TreasuryTransaction::query()
            ->where('source_type', 'income')
            ->where('source_id', $income->id)
            ->where('direction', 'in')
            ->get()
            ->reject(fn (TreasuryTransaction $transaction) => TreasuryTransaction::query()
                ->where('source_type', 'reversal')
                ->where('source_id', $transaction->id)
                ->exists());

        // La caisse a pu dépenser cet argent depuis : la contre-passation ne
        // doit pas la mettre en négatif.
        foreach ($transactions->groupBy('treasury_account_id') as $movements) {
            $account = $movements->first()->account;
            abort_if(
                (float) $movements->sum('amount') > $this->treasuryService->balanceFor($account),
                422,
                'Solde insuffisant dans cette caisse pour annuler cette entrée.'
            );
        }

        foreach ($transactions as $transaction) {
            $this->treasuryService->reverse($transaction, $actorUserId);
        }

        AccountingTransaction::query()
            ->where('reference', $income->number)
            ->where('type', 'income')
            ->delete();
    }

    private function assertTransition(Income $income, string $target): void
    {
        abort_if($income->cancelled_at !== null, 422, 'Cette entrée est annulée.');

        $allowed = match ($target) {
            Income::STATUS_SUBMITTED => $income->status === Income::STATUS_DRAFT,
            Income::STATUS_APPROVED => $income->status === Income::STATUS_SUBMITTED,
            Income::STATUS_REJECTED => $income->status === Income::STATUS_SUBMITTED,
            Income::STATUS_RECEIVED => $income->status === Income::STATUS_APPROVED,
            Income::STATUS_CLOSED => $income->status === Income::STATUS_RECEIVED,
            default => false,
        };

        abort_if(! $allowed, 422, "Transition '{$income->status}' → '{$target}' interdite.");
    }

    private function activity(string $action, Income $income): void
    {
        $this->logger->log(
            action: 'income',
            entityType: 'income',
            entityId: $income->id,
            description: "Entrée {$income->number} {$action} (".$income->amount.' FCFA)',
            oldValues: null,
            newValues: ['status' => $income->status, 'amount' => (float) $income->amount],
        );
    }
}
