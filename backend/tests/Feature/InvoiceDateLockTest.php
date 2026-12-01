<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\CashClosing;
use App\Models\Category;
use App\Models\Country;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\TreasuryAccount;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P2 + P21 : Verrouillage des dates de vente et de paiement à la date du jour,
 * sauf dérogation tracée de la direction sur journée de caisse non clôturée.
 */
class InvoiceDateLockTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private Category $category;
    private TreasuryAccount $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Storage::fake('public');

        $country = Country::create([
            'name' => 'Cameroun',
            'code' => 'CMR',
            'currency_code' => 'XAF',
            'is_active' => true,
        ]);
        $this->agency = Agency::factory()->create(['country_id' => $country->id]);
        $this->category = Category::create([
            'name' => 'Formations',
            'type' => 'service',
            'is_active' => true,
        ]);
        $this->cashAccount = TreasuryAccount::create([
            'agency_id' => $this->agency->id,
            'name' => 'Caisse espèces',
            'code' => 'C',
            'type' => 'cash',
            'opening_balance' => 0,
            'is_active' => true,
        ]);
    }

    private function userWithRole(string $roleName): User
    {
        $user = User::factory()->create([
            'role_id' => Role::where('name', $roleName)->value('id'),
        ]);
        DB::table('user_assignments')->insert([
            'user_id' => $user->id,
            'agency_id' => $this->agency->id,
            'is_primary' => $roleName === 'responsable-agence',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }

    public function test_commercial_past_invoice_date_is_ignored_and_forced_to_today(): void
    {
        $commercial = $this->userWithRole('commercial');
        Sanctum::actingAs($commercial);

        $response = $this->post('/api/invoices', [
            'agency_id' => $this->agency->id,
            'invoice_date' => '2026-10-15',
            'payment_type' => 'cash',
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 10000, 'quantity' => 1],
            ],
            'advance' => 10000,
            'proof_file' => UploadedFile::fake()->create('preuve.png', 20, 'image/png'),
        ]);

        $response->assertCreated();
        $invoice = Invoice::findOrFail($response->json('id'));
        $this->assertSame(now()->toDateString(), $invoice->invoice_date->toDateString());
    }

    public function test_cashier_past_paid_at_is_ignored_and_forced_to_today(): void
    {
        $dg = $this->userWithRole('direction-generale');
        $seller = $this->userWithRole('commercial');
        $cashier = $this->userWithRole('caissier');

        Sanctum::actingAs($dg);
        $invoiceId = $this->postJson('/api/invoices', [
            'agency_id' => $this->agency->id,
            'seller_user_id' => $seller->id,
            'payment_type' => 'cash',
            'advance' => 2000,
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 10000, 'quantity' => 1],
            ],
        ])->assertCreated()->json('id');

        Sanctum::actingAs($cashier);
        $this->postJson("/api/invoices/{$invoiceId}/payments", [
            'amount' => 8000,
            'payment_method' => 'cash',
            'paid_at' => '2026-10-15',
        ])->assertOk();

        $payment = Invoice::findOrFail($invoiceId)->payments()->latest('id')->firstOrFail();
        $this->assertSame(now()->toDateString(), $payment->paid_at->toDateString());
    }

    public function test_dg_date_override_requires_reason_and_logs_when_day_open(): void
    {
        $dg = $this->userWithRole('direction-generale');
        $seller = $this->userWithRole('commercial');
        Sanctum::actingAs($dg);

        $pastDate = now()->subDays(2)->toDateString();

        // Sans motif -> 422
        $this->postJson('/api/invoices', [
            'agency_id' => $this->agency->id,
            'seller_user_id' => $seller->id,
            'payment_type' => 'cash',
            'advance' => 10000,
            'invoice_date' => $pastDate,
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 10000, 'quantity' => 1],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('date_override_reason');

        // Avec motif >= 10 caractères et journée ouverte -> 201 + ligne de journal date_override
        $invoiceId = $this->postJson('/api/invoices', [
            'agency_id' => $this->agency->id,
            'seller_user_id' => $seller->id,
            'payment_type' => 'cash',
            'advance' => 10000,
            'invoice_date' => $pastDate,
            'date_override_reason' => 'Régularisation vente saisie hors connexion',
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 10000, 'quantity' => 1],
            ],
        ])->assertCreated()->json('id');

        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame($pastDate, $invoice->invoice_date->toDateString());

        $this->assertTrue(
            ActivityLog::where('action', 'date_override')
                ->where('entity_type', 'invoice')
                ->where('entity_id', $invoiceId)
                ->exists()
        );
    }

    public function test_dg_date_override_is_rejected_when_cash_day_is_closed(): void
    {
        $dg = $this->userWithRole('direction-generale');
        $seller = $this->userWithRole('commercial');
        Sanctum::actingAs($dg);

        $yesterday = now()->subDay();
        CashClosing::create([
            'agency_id' => $this->agency->id,
            'treasury_account_id' => $this->cashAccount->id,
            'closing_date' => $yesterday->toDateString(),
            'closed_at' => $yesterday,
            'opening_balance' => 0,
            'theoretical_balance' => 0,
            'actual_balance' => 0,
            'difference' => 0,
            'status' => CashClosing::STATUS_CLOSED,
            'closed_by' => $dg->id,
        ]);

        $this->postJson('/api/invoices', [
            'agency_id' => $this->agency->id,
            'seller_user_id' => $seller->id,
            'payment_type' => 'cash',
            'advance' => 10000,
            'invoice_date' => now()->subDays(2)->toDateString(),
            'date_override_reason' => 'Tentative de saisie sur journée clôturée',
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 10000, 'quantity' => 1],
            ],
        ])->assertStatus(422);
    }
}
