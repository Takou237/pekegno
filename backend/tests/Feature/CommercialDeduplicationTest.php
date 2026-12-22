<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Commercial;
use App\Models\Invoice;
use App\Models\Prospect;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommercialDeduplicationTest extends TestCase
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

    public function test_creating_commercial_user_reuses_orphan_commercial_profile(): void
    {
        Mail::fake();
        $agency = Agency::factory()->create();
        $orphan = Commercial::create([
            'agency_id' => $agency->id,
            'kind' => 'commercial',
            'first_name' => 'Awa',
            'last_name' => 'Ndiaye',
            'email' => 'awa.ndiaye@example.com',
            'commission_type' => 'percent',
            'commission_value' => 20,
            'is_active' => true,
        ]);

        $superAdmin = $this->user('super-admin');
        $commercialRoleId = Role::where('name', 'commercial')->value('id');
        Sanctum::actingAs($superAdmin);

        $response = $this->postJson('/api/users', [
            'first_name' => 'Awa',
            'last_name' => 'Ndiaye',
            'username' => 'andiaye',
            'email' => 'awa.ndiaye@example.com',
            'role_id' => $commercialRoleId,
            'agency_id' => $agency->id,
        ])->assertCreated();

        $createdUserId = $response->json('id');

        $this->assertSame(1, Commercial::where('email', 'awa.ndiaye@example.com')->count());
        $this->assertSame($createdUserId, $orphan->fresh()->user_id);
    }

    public function test_creating_commercial_profile_links_existing_user_or_rejects_if_already_linked(): void
    {
        $agency = Agency::factory()->create();
        $superAdmin = $this->user('super-admin');
        $commercialUser = $this->user('commercial', [
            'first_name' => 'Moussa',
            'last_name' => 'Fall',
            'email' => 'moussa.fall@example.com',
        ]);

        Sanctum::actingAs($superAdmin);

        // Aucun profil existant : la création lie automatiquement user_id.
        $res = $this->postJson('/api/commercials', [
            'agency_id' => $agency->id,
            'first_name' => 'Moussa',
            'last_name' => 'Fall',
            'email' => 'moussa.fall@example.com',
        ])->assertCreated();

        $this->assertSame($commercialUser->id, $res->json('user_id'));

        // Un 2ᵉ utilisateur ayant déjà un profil lié est refusé en 422.
        $secondUser = $this->user('commercial', [
            'first_name' => 'Fatou',
            'last_name' => 'Sow',
            'email' => 'fatou.sow@example.com',
        ]);
        Commercial::create([
            'user_id' => $secondUser->id,
            'agency_id' => $agency->id,
            'kind' => 'commercial',
            'first_name' => 'Fatou',
            'last_name' => 'Sow',
            'email' => 'other@example.com',
            'commission_type' => 'percent',
            'commission_value' => 20,
            'is_active' => true,
        ]);

        $this->postJson('/api/commercials', [
            'agency_id' => $agency->id,
            'first_name' => 'Fatou',
            'last_name' => 'Sow',
            'email' => 'fatou.sow@example.com',
        ])->assertStatus(422);
    }

    public function test_merge_duplicates_command_repoints_relations_and_soft_deletes_duplicate(): void
    {
        $agency = Agency::factory()->create();
        $user = $this->user('commercial', [
            'first_name' => 'Koffi',
            'last_name' => 'Mensah',
            'email' => 'koffi@example.com',
        ]);

        $primary = Commercial::create([
            'user_id' => $user->id,
            'agency_id' => $agency->id,
            'kind' => 'commercial',
            'first_name' => 'Koffi',
            'last_name' => 'Mensah',
            'email' => 'koffi@example.com',
            'commission_type' => 'percent',
            'commission_value' => 20,
            'is_active' => true,
        ]);

        $duplicate = Commercial::create([
            'user_id' => null,
            'agency_id' => $agency->id,
            'kind' => 'commercial',
            'first_name' => 'Koffi',
            'last_name' => 'Mensah',
            'email' => null,
            'commission_type' => 'percent',
            'commission_value' => 20,
            'is_active' => true,
        ]);

        $invoice = Invoice::create([
            'number' => 'FAC-DUP-1',
            'agency_id' => $agency->id,
            'client_name' => 'Client',
            'commercial_id' => $duplicate->id,
            'seller_user_id' => $user->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'total_amount' => 10000,
            'amount_paid' => 0,
            'discount' => 0,
            'vat_rate' => 0,
            'status' => 'unpaid',
            'validation_status' => Invoice::VALIDATION_PENDING,
        ]);

        $prospect = Prospect::create([
            'commercial_id' => $duplicate->id,
            'agency_id' => $agency->id,
            'first_name' => 'Prospect',
            'last_name' => 'Test',
            'phone' => '0102030405',
            'status' => 'new',
        ]);

        // Simulation : rien ne bouge.
        $this->artisan('commercials:merge-duplicates')->assertExitCode(0);
        $this->assertNull($duplicate->fresh()->deleted_at);
        $this->assertSame($duplicate->id, $invoice->fresh()->commercial_id);

        // Application : repointe tout et soft-delete le doublon.
        $this->artisan('commercials:merge-duplicates', ['--apply' => true])->assertExitCode(0);
        $this->assertSoftDeleted('commercials', ['id' => $duplicate->id]);
        $this->assertSame($primary->id, $invoice->fresh()->commercial_id);
        $this->assertSame($primary->id, $prospect->fresh()->commercial_id);
    }
}
