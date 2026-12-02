<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Invoice;
use App\Models\PaymentProof;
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
 * P23 (retour client du 01/12) : tant que la caissière n'a pas validé un
 * paiement (preuve en attente), aucun autre paiement n'est accepté sur la vente.
 */
class SinglePendingPaymentTest extends TestCase
{
    use \Tests\Concerns\LineCategory;
    use RefreshDatabase;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->agency = Agency::factory()->create();
        TreasuryAccount::create([
            'agency_id' => $this->agency->id, 'code' => 'C', 'name' => 'Caisse', 'type' => TreasuryAccount::TYPE_CASH,
            'opening_balance' => 0, 'currency_code' => 'XAF', 'is_active' => true, 'method_key' => 'cash',
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->value('id')]);
    }

    private function invoice(string $validation, float $paid = 0): Invoice
    {
        return Invoice::create([
            'number' => 'FAC-'.uniqid(),
            'agency_id' => $this->agency->id,
            'client_id' => $this->user('client')->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'total_amount' => 100000,
            'amount_paid' => $paid,
            'discount' => 0,
            'vat_rate' => 0,
            'status' => $paid > 0 ? 'partial' : 'pending',
            'validation_status' => $validation,
            'validated_at' => $validation === Invoice::VALIDATION_VALIDATED ? now() : null,
        ]);
    }

    private function pendingProof(Invoice $invoice, ?float $amount = null): PaymentProof
    {
        return PaymentProof::create([
            'invoice_id' => $invoice->id,
            'submitted_by' => $this->user('commercial')->id,
            'payment_method' => 'om',
            'file_path' => 'payment-proofs/preuve.png',
            'status' => PaymentProof::STATUS_PENDING,
            'amount' => $amount,
        ]);
    }

    public function test_the_cashier_cannot_collect_while_a_proof_is_pending(): void
    {
        $invoice = $this->invoice(Invoice::VALIDATION_VALIDATED, 40000);
        $this->pendingProof($invoice, 60000);

        Sanctum::actingAs($this->user('super-admin'));
        $this->postJson("/api/invoices/{$invoice->id}/payments", ['amount' => 60000, 'payment_method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('message', Invoice::PENDING_PAYMENT_MESSAGE);

        $this->assertEquals(40000, (float) $invoice->fresh()->amount_paid);
    }

    public function test_a_second_proof_cannot_be_sent_while_the_first_is_pending(): void
    {
        $invoice = $this->invoice(Invoice::VALIDATION_PENDING);
        $this->pendingProof($invoice);

        Sanctum::actingAs($this->user('super-admin'));
        $this->post("/api/invoices/{$invoice->id}/payment-proof", [
            'file' => $this->fakeProof(),
            'payment_method' => 'om',
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(1, $invoice->paymentProofs()->count());
    }

    public function test_once_the_proof_is_processed_a_new_payment_is_accepted(): void
    {
        $invoice = $this->invoice(Invoice::VALIDATION_VALIDATED, 40000);
        $this->pendingProof($invoice, 60000)->update(['status' => PaymentProof::STATUS_REJECTED]);

        Sanctum::actingAs($this->user('super-admin'));
        $this->postJson("/api/invoices/{$invoice->id}/payments", ['amount' => 10000, 'payment_method' => 'cash'])
            ->assertSuccessful();

        $this->assertEquals(50000, (float) $invoice->fresh()->amount_paid);
    }
}
