<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Role;
use App\Models\TreasuryAccount;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P11 (retour client du 01/12) : un paiement Orange Money / MTN / Wave exige le
 * numéro de transaction ; un numéro déjà utilisé pour le même moyen est refusé.
 */
class TransactionReferenceTest extends TestCase
{
    use \Tests\Concerns\LineCategory;
    use RefreshDatabase;

    private Agency $agency;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));
        $this->agency = Agency::factory()->create();
        $this->client = User::factory()->create(['role_id' => Role::where('name', 'client')->value('id')]);
        foreach (['cash' => [TreasuryAccount::TYPE_CASH, 'C'], 'om' => [TreasuryAccount::TYPE_MOBILE_MONEY, 'O'], 'momo' => [TreasuryAccount::TYPE_MOBILE_MONEY, 'M'], 'wave' => [TreasuryAccount::TYPE_MOBILE_MONEY, 'W']] as $key => [$type, $code]) {
            TreasuryAccount::create([
                'agency_id' => $this->agency->id, 'code' => $code, 'name' => "Caisse {$key}", 'type' => $type,
                'opening_balance' => 0, 'currency_code' => 'XAF', 'is_active' => true, 'method_key' => $key,
            ]);
        }
    }

    private function sale(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/invoices', array_merge([
            'commercial_id' => auth()->id(),
            'agency_id' => $this->agency->id,
            'client_id' => $this->client->id,
            'advance' => 5000,
            'payer_phone' => '+237 690000000',
            'items' => [['category_id' => $this->lineCategoryId(), 'label' => 'Prestation', 'unit_price' => 20000, 'quantity' => 1]],
        ], $extra));
    }

    public function test_a_mobile_money_sale_without_transaction_number_is_refused(): void
    {
        $this->sale(['payment_type' => 'om', 'transaction_reference' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('transaction_reference');
    }

    public function test_the_transaction_number_is_kept_on_the_payment(): void
    {
        $this->sale(['payment_type' => 'wave', 'transaction_reference' => 'WV-2026-000123'])->assertCreated();

        $this->assertSame('WV-2026-000123', InvoicePayment::firstOrFail()->reference);
    }

    public function test_a_cash_sale_needs_no_transaction_number(): void
    {
        $this->sale(['payment_type' => 'cash'])->assertCreated();
    }

    public function test_the_same_number_cannot_be_used_twice_for_the_same_operator(): void
    {
        $this->sale(['payment_type' => 'om', 'transaction_reference' => 'PP251201.1530.A12345'])->assertCreated();

        $this->sale(['payment_type' => 'om', 'transaction_reference' => ' pp251201.1530.a12345 '])
            ->assertStatus(422)
            ->assertJsonValidationErrors('transaction_reference');

        // Même numéro chez un autre opérateur : c'est une autre transaction.
        $this->sale(['payment_type' => 'momo', 'transaction_reference' => 'PP251201.1530.A12345'])->assertCreated();
    }

    public function test_a_later_mobile_payment_needs_its_transaction_number(): void
    {
        $invoice = Invoice::findOrFail($this->sale(['payment_type' => 'cash'])->json('id'));

        $this->postJson("/api/invoices/{$invoice->id}/payments", ['amount' => 5000, 'payment_method' => 'momo', 'transaction_reference' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('transaction_reference');

        $this->postJson("/api/invoices/{$invoice->id}/payments", ['amount' => 5000, 'payment_method' => 'momo', 'transaction_reference' => 'MP261201.0001'])
            ->assertSuccessful();
        $this->assertTrue($invoice->payments()->where('payment_method', 'momo')->where('reference', 'MP261201.0001')->exists());
    }

    public function test_a_staff_proof_in_mobile_money_needs_its_transaction_number(): void
    {
        $commercial = User::factory()->create(['role_id' => Role::where('name', 'commercial')->value('id')]);
        $invoice = Invoice::create([
            'number' => 'FAC-P11-1', 'agency_id' => $this->agency->id, 'client_id' => $this->client->id,
            'invoice_date' => now()->toDateString(), 'payment_type' => 'om', 'total_amount' => 20000, 'amount_paid' => 0,
            'discount' => 0, 'vat_rate' => 0, 'status' => 'pending', 'validation_status' => Invoice::VALIDATION_PENDING,
        ]);

        $this->post("/api/invoices/{$invoice->id}/payment-proof", [
            'file' => $this->fakeProof(),
            'payment_method' => 'om',
            'reference' => '',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reference');
    }
}
