<?php

namespace Tests\Feature;

use App\Models\AccountingCategory;
use App\Models\AccountingTransaction;
use App\Models\Agency;
use App\Models\Country;
use App\Models\Income;
use App\Models\Role;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\TreasuryAccountProvisioner;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Entrées d'argent par l'API : la caissière saisit et encaisse dans sa caisse,
 * un chef valide ; rien n'est visible hors de son agence.
 */
class IncomeApiTest extends TestCase
{
    use RefreshDatabase;

    private Country $country;
    private Agency $douala;
    private Agency $yaounde;
    private AccountingCategory $category;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        $this->country = Country::create([
            'name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF', 'exchange_rate' => 1, 'is_active' => true,
        ]);
        $this->douala = Agency::factory()->create(['name' => 'Douala', 'country_id' => $this->country->id]);
        $this->yaounde = Agency::factory()->create(['name' => 'Yaoundé', 'country_id' => $this->country->id]);
        $provisioner = app(TreasuryAccountProvisioner::class);
        $provisioner->ensureForAgency($this->douala);
        $provisioner->ensureForAgency($this->yaounde);
        $this->category = AccountingCategory::create(['name' => 'Apport', 'type' => 'income']);
        $this->cashier = $this->user('caissier', $this->douala);
    }

    private function user(string $role, ?Agency $agency = null): User
    {
        $user = User::factory()->create(['role_id' => Role::where('name', $role)->value('id')]);
        if ($agency) {
            DB::table('user_assignments')->insert([
                // is_primary = chef de l'agence (index unique uq_agency_chief).
                'user_id' => $user->id, 'agency_id' => $agency->id, 'is_primary' => $role === 'responsable-agence',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $user;
    }

    private function account(Agency $agency, string $code): TreasuryAccount
    {
        return TreasuryAccount::where('agency_id', $agency->id)->where('code', $code)->firstOrFail();
    }

    private function income(Agency $agency, string $status): Income
    {
        return Income::create([
            'number' => Income::generateNextNumber(),
            'agency_id' => $agency->id,
            'category_id' => $this->category->id,
            'amount' => 12000,
            'income_date' => '2026-12-22',
            'status' => $status,
            'requested_by' => $this->cashier->id,
            'justification_path' => 'income-justifications/recu.jpg',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'agency_id' => $this->douala->id,
            'category_id' => $this->category->id,
            'amount' => 12000,
            'income_date' => '2026-12-22',
            'payer' => 'M. Fotso',
            'note' => 'Apport du gérant',
        ];
    }

    public function test_cashier_records_an_income_in_her_agency(): void
    {
        Sanctum::actingAs($this->cashier);

        $response = $this->postJson('/api/incomes', $this->payload())->assertCreated();

        $this->assertStringStartsWith('ENT-', $response->json('number'));
        $this->assertSame(Income::STATUS_DRAFT, $response->json('status'));
        $this->assertSame('M. Fotso', $response->json('payer'));

        $id = $response->json('id');
        $this->postJson("/api/incomes/{$id}/submit")->assertOk()->assertJsonPath('status', Income::STATUS_SUBMITTED);
        $ids = collect($this->getJson('/api/incomes')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($id));
    }

    public function test_cashier_cannot_record_for_another_agency(): void
    {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/incomes', $this->payload(['agency_id' => $this->yaounde->id]))->assertForbidden();
    }

    public function test_income_of_another_agency_is_invisible(): void
    {
        $other = $this->income($this->yaounde, Income::STATUS_DRAFT);
        Sanctum::actingAs($this->cashier);

        $this->getJson("/api/incomes/{$other->id}")->assertNotFound();
        $this->postJson("/api/incomes/{$other->id}/submit")->assertNotFound();
        $ids = collect($this->getJson('/api/incomes')->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($other->id));
        $this->assertSame(Income::STATUS_DRAFT, $other->fresh()->status);
    }

    public function test_cashier_cannot_approve(): void
    {
        $income = $this->income($this->douala, Income::STATUS_SUBMITTED);
        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/incomes/{$income->id}/approve")->assertForbidden();
    }

    public function test_cashier_cannot_receive_into_a_hidden_cash_box(): void
    {
        $income = $this->income($this->douala, Income::STATUS_APPROVED);
        $income->update(['approved_by' => $this->user('responsable-agence', $this->douala)->id]);
        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/incomes/{$income->id}/receive", [
            'treasury_account_id' => $this->account($this->douala, 'O')->id,
        ])->assertForbidden()->assertJsonPath('message', "Vous n'avez pas accès à cette caisse.");

        $this->assertSame(Income::STATUS_APPROVED, $income->fresh()->status);
    }

    public function test_expense_or_transfer_category_is_refused(): void
    {
        Sanctum::actingAs($this->cashier);
        $expenseCategory = AccountingCategory::create(['name' => 'Loyer', 'type' => 'expense']);
        $transferCategory = AccountingCategory::create(['name' => 'Transfert caisse', 'type' => 'income']);

        $this->postJson('/api/incomes', $this->payload(['category_id' => $expenseCategory->id]))->assertUnprocessable();
        $this->postJson('/api/incomes', $this->payload(['category_id' => $transferCategory->id]))
            ->assertUnprocessable()
            ->assertJsonPath('message', \App\Http\Controllers\Api\IncomeController::TRANSFER_NOT_INCOME_MESSAGE);
        $this->assertSame(0, Income::count());
    }

    public function test_administration_income_is_reserved_to_administration_roles(): void
    {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/incomes', $this->payload(['agency_id' => null, 'country_id' => $this->country->id]))
            ->assertForbidden();
    }

    public function test_only_draft_submitted_or_rejected_incomes_can_be_edited(): void
    {
        $income = $this->income($this->douala, Income::STATUS_SUBMITTED);
        Sanctum::actingAs($this->user('responsable-agence', $this->douala));

        $this->putJson("/api/incomes/{$income->id}", $this->payload(['amount' => 9000]))
            ->assertOk()->assertJsonPath('amount', '9000.00');

        $income->update(['status' => Income::STATUS_APPROVED]);
        $this->putJson("/api/incomes/{$income->id}", $this->payload(['amount' => 1]))->assertUnprocessable();
        $this->assertSame('9000.00', $income->fresh()->amount);
    }

    public function test_chief_approves_then_cashier_receives_into_her_cash_box(): void
    {
        $chief = $this->user('responsable-agence', $this->douala);
        $cash = $this->account($this->douala, 'C');

        Sanctum::actingAs($this->cashier);
        $id = $this->postJson('/api/incomes', $this->payload())->assertCreated()->json('id');
        Income::whereKey($id)->update(['justification_path' => 'income-justifications/recu.jpg']);
        $this->postJson("/api/incomes/{$id}/submit")->assertOk();

        Sanctum::actingAs($chief);
        $this->postJson("/api/incomes/{$id}/approve")->assertOk()->assertJsonPath('status', Income::STATUS_APPROVED);

        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/incomes/{$id}/receive", ['treasury_account_id' => $cash->id])
            ->assertOk()
            ->assertJsonPath('status', Income::STATUS_RECEIVED)
            ->assertJsonPath('treasury_account.id', $cash->id);

        $number = Income::find($id)->number;
        Sanctum::actingAs($chief);
        $references = collect($this->getJson('/api/accounting/transactions?type=income&per_page=50')->assertOk()->json('transactions.data'))
            ->pluck('reference');
        $this->assertTrue($references->contains($number));
    }

    public function test_accounting_entry_of_a_received_income_cannot_be_edited_or_deleted_directly(): void
    {
        $chief = $this->user('responsable-agence', $this->douala);
        $cash = $this->account($this->douala, 'C');
        $income = $this->income($this->douala, Income::STATUS_SUBMITTED);
        app(\App\Services\IncomeService::class)->approve($income, $chief->id);
        app(\App\Services\IncomeService::class)->receive($income->fresh(), $cash->id, $this->cashier->id);
        $entry = AccountingTransaction::where('reference', $income->number)->firstOrFail();
        $balance = fn () => app(\App\Services\TreasuryService::class)->balanceFor($cash->fresh());
        $this->assertSame(12000.0, $balance());

        Sanctum::actingAs($chief);
        $this->putJson("/api/accounting/transactions/{$entry->id}", [
            'type' => 'income', 'label' => $entry->label, 'amount' => 12000,
            'transacted_at' => '2026-12-22', 'note' => 'Note modifiée', 'treasury_account_id' => $cash->id,
        ])->assertUnprocessable()->assertJsonPath('message', "Cette écriture vient du circuit des entrées : modifiez l'entrée elle-même.");
        $this->deleteJson("/api/accounting/transactions/{$entry->id}")->assertUnprocessable();

        $this->assertSame(12000.0, $balance());
        $this->assertNotNull($entry->fresh());
    }
}
