<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Category;
use App\Models\Country;
use App\Models\Invoice;
use App\Models\PaymentProof;
use App\Models\Role;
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
 * P13 : Lorsqu'un validateur (DG, super-admin, caissier, directeur) crée une
 * vente déjà validée en joignant une preuve de paiement, celle-ci est créée
 * directement en « accepted » et n'apparaît pas dans la file de la caissière.
 * À l'inverse, une vente créée par un chef d'agence reste en « pending ».
 */
class ValidatedSaleProofTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private Category $category;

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

    public function test_dg_validated_sale_creates_accepted_proof_not_in_cashier_queue(): void
    {
        $dg = $this->userWithRole('direction-generale');
        $seller = $this->userWithRole('commercial');
        $cashier = $this->userWithRole('caissier');

        Sanctum::actingAs($dg);

        $response = $this->post('/api/invoices', [
            'agency_id' => $this->agency->id,
            'seller_user_id' => $seller->id,
            'payment_type' => 'om',
            'payer_phone' => '+237690000000',
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 15000, 'quantity' => 1],
            ],
            'advance' => 15000,
            'proof_file' => UploadedFile::fake()->create('preuve.png', 20, 'image/png'),
        ]);

        $response->assertCreated();
        $invoiceId = $response->json('id');

        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame(Invoice::VALIDATION_VALIDATED, $invoice->validation_status);

        $proof = PaymentProof::where('invoice_id', $invoiceId)->firstOrFail();
        $this->assertSame(PaymentProof::STATUS_ACCEPTED, $proof->status);
        $this->assertSame($dg->id, $proof->reviewed_by);
        $this->assertNotNull($proof->reviewed_at);

        // Absente de la file d'attente de la caissière
        Sanctum::actingAs($cashier);
        $pending = $this->getJson('/api/payment-proofs?status=pending')
            ->assertOk()
            ->json('data');

        $this->assertNotContains($proof->id, array_column($pending, 'id'));
    }

    public function test_agency_chief_sale_keeps_proof_pending_in_cashier_queue(): void
    {
        $chief = $this->userWithRole('responsable-agence');
        $seller = $this->userWithRole('commercial');
        $cashier = $this->userWithRole('caissier');

        Sanctum::actingAs($chief);

        $response = $this->post('/api/invoices', [
            'agency_id' => $this->agency->id,
            'seller_user_id' => $seller->id,
            'payment_type' => 'om',
            'payer_phone' => '+237690000001',
            'items' => [
                ['category_id' => $this->category->id, 'label' => 'Prestation', 'unit_price' => 10000, 'quantity' => 1],
            ],
            'advance' => 10000,
            'proof_file' => UploadedFile::fake()->create('preuve.png', 20, 'image/png'),
        ]);

        $response->assertCreated();
        $invoiceId = $response->json('id');

        $invoice = Invoice::findOrFail($invoiceId);
        $this->assertSame(Invoice::VALIDATION_PENDING, $invoice->validation_status);

        $proof = PaymentProof::where('invoice_id', $invoiceId)->firstOrFail();
        $this->assertSame(PaymentProof::STATUS_PENDING, $proof->status);
        $this->assertNull($proof->reviewed_by);

        // Toujours présente dans la file d'attente de la caissière
        Sanctum::actingAs($cashier);
        $pending = $this->getJson('/api/payment-proofs?status=pending')
            ->assertOk()
            ->json('data');

        $this->assertContains($proof->id, array_column($pending, 'id'));
    }
}
