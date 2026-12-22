<?php

namespace Tests\Feature;

use App\Models\AccountingCategory;
use App\Models\AccountingTransaction;
use App\Models\Agency;
use App\Models\Income;
use App\Models\Role;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\IncomeService;
use App\Services\TreasuryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Entrée d'argent hors facture : la caisse n'est créditée qu'à l'encaissement,
 * après validation par un chef.
 */
class IncomeCircuitTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $cashier;

    private User $manager;

    private TreasuryAccount $cash;

    private AccountingCategory $category;

    private IncomeService $service;

    private TreasuryService $treasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->agency = Agency::factory()->create();
        $this->cashier = User::factory()->create(['role_id' => Role::where('name', 'caissier')->value('id')]);
        $this->manager = User::factory()->create(['role_id' => Role::where('name', 'responsable-agence')->value('id')]);
        $this->cash = $this->cashBox($this->agency, 20000);
        $this->category = AccountingCategory::create(['name' => 'Apport', 'type' => 'income']);
        $this->service = app(IncomeService::class);
        $this->treasury = app(TreasuryService::class);
    }

    private function cashBox(Agency $agency, float $opening): TreasuryAccount
    {
        return TreasuryAccount::create([
            'agency_id' => $agency->id,
            'code' => 'C',
            'name' => 'Caisse',
            'type' => TreasuryAccount::TYPE_CASH,
            'opening_balance' => $opening,
            'currency_code' => 'XAF',
            'is_active' => true,
        ]);
    }

    private function income(string $status = Income::STATUS_DRAFT, ?string $justification = 'income-justifications/recu.jpg'): Income
    {
        return Income::create([
            'number' => Income::generateNextNumber(),
            'agency_id' => $this->agency->id,
            'category_id' => $this->category->id,
            'amount' => 15000,
            'income_date' => now()->toDateString(),
            'payer' => 'M. Fotso',
            'status' => $status,
            'requested_by' => $this->cashier->id,
            'justification_path' => $justification,
        ]);
    }

    private function balance(): float
    {
        return $this->treasury->balanceFor($this->cash->fresh());
    }

    private function receivedIncome(): Income
    {
        $income = $this->income(Income::STATUS_SUBMITTED);
        $this->service->approve($income, $this->manager->id);

        return $this->service->receive($income->fresh(), $this->cash->id, $this->cashier->id);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail("Action acceptée alors qu'elle devait être refusée.");
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_full_circuit_credits_the_cash_box_only_on_receipt(): void
    {
        $income = $this->income();

        $this->service->submit($income, $this->cashier->id);
        $this->service->approve($income->fresh(), $this->manager->id);
        $this->assertSame(20000.0, $this->balance());

        $this->service->receive($income->fresh(), $this->cash->id, $this->cashier->id);

        $income->refresh();
        $this->assertSame(Income::STATUS_RECEIVED, $income->status);
        $this->assertSame($this->cashier->id, $income->received_by);
        $this->assertSame($this->cash->id, $income->treasury_account_id);
        $this->assertSame(35000.0, $this->balance());
        $this->assertTrue(TreasuryTransaction::where('source_type', 'income')
            ->where('source_id', $income->id)->where('direction', 'in')->exists());
        $this->assertTrue(AccountingTransaction::where('type', 'income')
            ->where('reference', $income->number)->where('treasury_account_id', $this->cash->id)->exists());

        $this->service->close($income, $this->manager->id);
        $this->assertSame(Income::STATUS_CLOSED, $income->fresh()->status);
    }

    public function test_receipt_requires_a_justification(): void
    {
        $income = $this->income(Income::STATUS_APPROVED, null);

        $this->assertRefused(
            fn () => $this->service->receive($income, $this->cash->id, $this->cashier->id),
            "Ajoutez le justificatif de l'entrée avant de l'encaisser."
        );
    }

    public function test_the_requester_cannot_approve_his_own_income(): void
    {
        $income = $this->income(Income::STATUS_SUBMITTED);

        $this->assertRefused(fn () => $this->service->approve($income, $this->cashier->id), 'autre personne');
    }

    public function test_same_person_cannot_create_approve_and_receive(): void
    {
        $income = $this->income(Income::STATUS_APPROVED);
        $income->update(['approved_by' => $this->cashier->id]);

        $this->assertRefused(
            fn () => $this->service->receive($income->fresh(), $this->cash->id, $this->cashier->id),
            'Une même personne ne peut pas créer, approuver et encaisser une entrée.'
        );
    }

    public function test_cash_box_of_another_agency_is_refused(): void
    {
        $other = $this->cashBox(Agency::factory()->create(), 0);
        $income = $this->income(Income::STATUS_APPROVED);

        $this->assertRefused(
            fn () => $this->service->receive($income, $other->id, $this->cashier->id),
            "La caisse choisie n'appartient pas à l'agence de l'entrée."
        );
    }

    public function test_category_must_be_an_income_category(): void
    {
        $income = $this->income(Income::STATUS_APPROVED);
        $income->update(['category_id' => AccountingCategory::create(['name' => 'Loyer', 'type' => 'expense'])->id]);

        $this->assertRefused(
            fn () => $this->service->receive($income->fresh(), $this->cash->id, $this->cashier->id),
            'La catégorie comptable de l\'entrée doit être de type recette.'
        );
        $this->assertSame(20000.0, $this->balance());
    }

    public function test_invalid_transitions_are_refused(): void
    {
        $income = $this->income();

        $this->assertRefused(
            fn () => $this->service->receive($income, $this->cash->id, $this->cashier->id),
            "Transition 'draft' → 'received' interdite."
        );
        $this->assertRefused(fn () => $this->service->approve($income, $this->manager->id), 'interdite');
    }

    public function test_cancelling_a_received_income_reverses_cash_and_accounting(): void
    {
        $income = $this->receivedIncome();

        $this->service->cancel($income, $this->manager->id);

        $this->assertTrue($income->fresh()->is_cancelled);
        $this->assertSame(20000.0, $this->balance());
        $this->assertFalse(AccountingTransaction::where('type', 'income')->where('reference', $income->number)->exists());
    }

    public function test_cancel_is_refused_when_the_cash_box_no_longer_holds_the_amount(): void
    {
        $income = $this->receivedIncome();
        $this->treasury->recordMovement(
            account: $this->cash->fresh(),
            direction: 'out',
            amount: 30000,
            label: 'Sortie',
            createdBy: $this->cashier->id,
        );

        $this->assertRefused(
            fn () => $this->service->cancel($income->fresh(), $this->manager->id),
            'Solde insuffisant dans cette caisse pour annuler cette entrée.'
        );
        $this->assertFalse($income->fresh()->is_cancelled);
        $this->assertSame(5000.0, $this->balance());
    }

    public function test_cancelling_a_draft_moves_no_money(): void
    {
        $income = $this->income();

        $this->service->cancel($income, $this->manager->id);

        $this->assertTrue($income->fresh()->is_cancelled);
        $this->assertSame(20000.0, $this->balance());
    }

    public function test_rejected_income_can_be_reopened_as_draft(): void
    {
        $income = $this->income(Income::STATUS_SUBMITTED);

        $this->service->reject($income, 'Montant à vérifier', $this->manager->id);
        $this->assertSame(Income::STATUS_REJECTED, $income->fresh()->status);

        $this->service->reopen($income->fresh(), $this->cashier->id);

        $income->refresh();
        $this->assertSame(Income::STATUS_DRAFT, $income->status);
        $this->assertNull($income->rejection_reason);
    }
}
