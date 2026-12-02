<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityAuditAccountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function user(string $role, array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role_id' => Role::where('name', $role)->value('id'),
        ], $attributes));
    }

    public function test_generic_accounts_are_reported_and_can_be_deactivated(): void
    {
        $generic = $this->user('caissier', [
            'first_name' => 'Caissier',
            'last_name' => 'Provisoire',
            'email' => 'caissier.provisoire@example.test',
        ]);
        $normal = $this->user('comptable', [
            'first_name' => 'Awa',
            'last_name' => 'Diop',
            'email' => 'awa.diop@example.test',
        ]);

        $this->artisan('security:audit-accounts')->assertExitCode(1);
        $this->assertTrue($generic->fresh()->is_active);

        $this->artisan('security:audit-accounts', ['--fix' => true])->assertExitCode(1);

        $this->assertFalse($generic->fresh()->is_active);
        $this->assertTrue($normal->fresh()->is_active);
    }

    public function test_a_clean_staff_is_reported_as_clean(): void
    {
        $this->user('comptable', [
            'first_name' => 'Awa',
            'last_name' => 'Diop',
            'email' => 'awa.diop@example.test',
            'two_factor_enabled' => true,
            'two_factor_secret' => 'secret',
        ]);

        $this->artisan('security:audit-accounts')->assertExitCode(0);
    }

    public function test_delete_option_soft_deletes_without_invoices_and_deactivates_with_invoices(): void
    {
        $agency = Agency::factory()->create();

        $mailinator = $this->user('commercial', [
            'first_name' => 'Test',
            'last_name' => 'Mail',
            'email' => 'foo@mailinator.com',
        ]);
        $emptyName = $this->user('commercial', [
            'first_name' => '',
            'last_name' => 'Inconnu',
            'email' => 'inconnu@example.test',
        ]);
        $pekegnoWithInvoice = $this->user('commercial', [
            'first_name' => 'Compte',
            'last_name' => 'Pekegno',
            'email' => 'pekegno.test@example.test',
        ]);
        $reservedSeller = $this->user('commercial', [
            'first_name' => 'Vendeur',
            'last_name' => 'PEKEGNO',
            'email' => 'vendeur@pekegno.local',
        ]);
        $superAdmin = $this->user('super-admin', [
            'first_name' => 'Admin',
            'last_name' => 'Root',
            'email' => 'admin.root@example.test',
        ]);

        Invoice::create([
            'number' => 'FAC-AUD-1',
            'agency_id' => $agency->id,
            'client_name' => 'Client',
            'seller_user_id' => $pekegnoWithInvoice->id,
            'created_by' => $pekegnoWithInvoice->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'total_amount' => 5000,
            'amount_paid' => 0,
            'discount' => 0,
            'vat_rate' => 0,
            'status' => 'unpaid',
            'validation_status' => Invoice::VALIDATION_PENDING,
        ]);

        $this->artisan('security:audit-accounts', ['--delete' => true])->assertExitCode(1);

        $this->assertSoftDeleted('users', ['id' => $mailinator->id]);
        $this->assertSoftDeleted('users', ['id' => $emptyName->id]);

        $this->assertNull($pekegnoWithInvoice->fresh()->deleted_at);
        $this->assertFalse($pekegnoWithInvoice->fresh()->is_active);

        $this->assertNull($reservedSeller->fresh()->deleted_at);
        $this->assertTrue($reservedSeller->fresh()->is_active);

        $this->assertNull($superAdmin->fresh()->deleted_at);
        $this->assertTrue($superAdmin->fresh()->is_active);
    }
}
