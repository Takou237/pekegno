<?php

namespace Tests\Feature;

use App\Models\AccountingCategory;
use App\Models\Agency;
use App\Models\Expense;
use App\Models\Role;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\ExpenseService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * P12 (retour client du 01/12) : une dépense n'est jamais payée sans
 * justificatif, et une seule personne ne peut pas la créer, l'approuver et la payer.
 */
class ExpenseSegregationTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private User $cashier;

    private User $manager;

    private TreasuryAccount $cash;

    private AccountingCategory $category;

    private ExpenseService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->agency = Agency::factory()->create();
        $this->cashier = User::factory()->create(['role_id' => Role::where('name', 'caissier')->value('id')]);
        $this->manager = User::factory()->create(['role_id' => Role::where('name', 'responsable-agence')->value('id')]);
        $this->cash = TreasuryAccount::create([
            'agency_id' => $this->agency->id,
            'code' => 'C',
            'name' => 'Caisse',
            'type' => TreasuryAccount::TYPE_CASH,
            'opening_balance' => 500000,
            'currency_code' => 'XAF',
            'is_active' => true,
        ]);
        $this->category = AccountingCategory::create(['name' => 'Fournitures', 'type' => 'expense']);
        $this->service = app(ExpenseService::class);
    }

    private function expense(string $status, ?string $justification = 'expenses/recu.jpg'): Expense
    {
        return Expense::create([
            'number' => Expense::generateNextNumber(),
            'agency_id' => $this->agency->id,
            'category_id' => $this->category->id,
            'amount' => 10000,
            'expense_date' => now()->toDateString(),
            'status' => $status,
            'requested_by' => $this->cashier->id,
            'justification_path' => $justification,
        ]);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('Action acceptée alors qu\'elle devait être refusée.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_an_expense_without_justification_cannot_be_paid(): void
    {
        $expense = $this->expense(Expense::STATUS_APPROVED, null);

        $this->assertRefused(fn () => $this->service->pay($expense, $this->cash->id, $this->cashier->id), 'justificatif');
        $this->assertSame(Expense::STATUS_APPROVED, $expense->fresh()->status);
    }

    public function test_the_requester_cannot_approve_his_own_expense(): void
    {
        $expense = $this->expense(Expense::STATUS_SUBMITTED);

        $this->assertRefused(fn () => $this->service->approve($expense, $this->cashier->id), 'autre personne');
        $this->assertSame(Expense::STATUS_SUBMITTED, $expense->fresh()->status);
    }

    public function test_requested_by_one_approved_by_another_then_paid_by_the_cashier(): void
    {
        $expense = $this->expense(Expense::STATUS_SUBMITTED);

        $this->service->approve($expense, $this->manager->id);
        $this->service->pay($expense->fresh(), $this->cash->id, $this->cashier->id);

        $this->assertSame(Expense::STATUS_PAID, $expense->fresh()->status);
    }

    public function test_one_person_cannot_create_approve_and_pay(): void
    {
        // Données anciennes : approuvée par son propre demandeur avant la règle.
        $expense = $this->expense(Expense::STATUS_APPROVED);
        $expense->update(['approved_by' => $this->cashier->id]);

        $this->assertRefused(fn () => $this->service->pay($expense->fresh(), $this->cash->id, $this->cashier->id), 'même personne');
    }
}
