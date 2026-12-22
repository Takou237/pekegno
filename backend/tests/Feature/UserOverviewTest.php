<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\CommissionEntry;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Retour du 03/12 : Paramètres → Utilisateurs, un clic sur un nom ouvre sa
 * fiche (ventes, factures saisies, commissions).
 */
class UserOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function role(string $name): string
    {
        return Role::where('name', $name)->value('id');
    }

    private function invoice(Agency $agency, array $attrs): Invoice
    {
        return Invoice::create($attrs + [
            'number' => 'FAC-'.uniqid(),
            'agency_id' => $agency->id,
            'client_name' => 'Client',
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'total_amount' => 10000,
            'amount_paid' => 10000,
            'discount' => 0,
            'vat_rate' => 0,
            'status' => 'paid',
            'validation_status' => Invoice::VALIDATION_VALIDATED,
        ]);
    }

    public function test_the_record_shows_sales_created_invoices_and_commissions(): void
    {
        $agency = Agency::factory()->create();
        $seller = User::factory()->create(['role_id' => $this->role('commercial')]);
        $cashier = User::factory()->create(['role_id' => $this->role('caissier')]);

        $sold = $this->invoice($agency, ['seller_user_id' => $seller->id, 'created_by' => $cashier->id, 'total_amount' => 50000, 'amount_paid' => 20000, 'status' => 'partial']);
        $this->invoice($agency, ['seller_user_id' => $seller->id, 'validation_status' => Invoice::VALIDATION_PENDING]);
        $this->invoice($agency, ['seller_user_id' => $seller->id, 'invoice_date' => now()->subMonths(3)->toDateString()]); // hors période
        $this->invoice($agency, ['seller_user_id' => User::factory()->create()->id]); // autre vendeur

        CommissionEntry::create([
            'invoice_id' => $sold->id,
            'beneficiary_user_id' => $seller->id,
            'base_amount' => 50000,
            'amount' => 5000,
            'rule_snapshot' => ['type' => 'percent', 'value' => 10],
            'status' => CommissionEntry::STATUS_CALCULATED,
            'category' => 'service',
        ]);

        Sanctum::actingAs(User::factory()->create(['role_id' => $this->role('super-admin')]));

        $month = '?from='.now()->startOfMonth()->toDateString().'&to='.now()->toDateString();
        $res = $this->getJson("/api/users/{$seller->id}/overview{$month}")->assertOk();
        $res->assertJsonPath('user.id', $seller->id)
            ->assertJsonPath('sales.count', 1)
            ->assertJsonPath('sales.pending_validation', 1)
            ->assertJsonCount(2, 'sales_invoices.data')
            ->assertJsonPath('commissions.entries.data.0.invoice', $sold->number)
            ->assertJsonCount(1, 'commissions.entries.data');
        $this->assertEquals(50000, $res->json('sales.revenue'));
        $this->assertEquals(20000, $res->json('sales.collected'));
        $this->assertEquals(5000, $res->json('commissions.total'));

        // La caissière a saisi la facture pour le vendeur : elle n'apparaît pas
        // dans ses ventes, mais dans « factures saisies ».
        $this->getJson("/api/users/{$cashier->id}/overview{$month}")->assertOk()
            ->assertJsonPath('sales.count', 0)
            ->assertJsonCount(1, 'created_invoices.data')
            ->assertJsonPath('created_invoices.data.0.number', $sold->number);
    }

    public function test_without_period_the_record_covers_the_whole_history_of_the_commercial_profile(): void
    {
        // Recette du 03/12 : la fiche de « Franck » était vide (ventes de novembre, période = décembre),
        // alors que sa fiche commerciale montrait 14 ventes.
        $agency = Agency::factory()->create(['name' => 'Agence Abidjan']);
        $user = User::factory()->create(['role_id' => $this->role('commercial')]);
        $commercial = \App\Models\Commercial::factory()->create(['user_id' => $user->id, 'agency_id' => $agency->id]);

        $old = $this->invoice($agency, ['commercial_id' => $commercial->id, 'invoice_date' => now()->subMonths(2)->toDateString(), 'total_amount' => 250000]);
        \App\Models\InvoiceItem::create(['invoice_id' => $old->id, 'label' => 'Pack Business', 'quantity' => 1, 'unit_price' => 250000, 'line_total' => 250000]);
        $this->invoice($agency, ['commercial_id' => $commercial->id, 'total_amount' => 15000]);

        Sanctum::actingAs(User::factory()->create(['role_id' => $this->role('super-admin')]));
        $res = $this->getJson("/api/users/{$user->id}/overview")->assertOk()
            ->assertJsonPath('period', null)
            ->assertJsonPath('sales.count', 2)
            ->assertJsonPath('commercial.id', $commercial->id)
            ->assertJsonPath('commercial.agency', 'Agence Abidjan')
            ->assertJsonPath('user.agencies.0', 'Agence Abidjan')
            ->assertJsonPath('services_sold.0.label', 'Pack Business')
            ->assertJsonCount(2, 'monthly');
        $this->assertEquals(265000, $res->json('sales.revenue'));
    }

    public function test_lists_are_paginated_by_ten(): void
    {
        $agency = Agency::factory()->create();
        $seller = User::factory()->create(['role_id' => $this->role('commercial')]);
        for ($i = 0; $i < 23; $i++) {
            $this->invoice($agency, ['seller_user_id' => $seller->id, 'total_amount' => 1000]);
        }
        Sanctum::actingAs(User::factory()->create(['role_id' => $this->role('super-admin')]));

        $this->getJson("/api/users/{$seller->id}/overview")->assertOk()
            ->assertJsonPath('sales.count', 23) // les totaux portent sur toute la période
            ->assertJsonCount(10, 'sales_invoices.data')
            ->assertJsonPath('sales_invoices.meta.total', 23)
            ->assertJsonPath('sales_invoices.meta.last_page', 3);
        $this->getJson("/api/users/{$seller->id}/overview?sales_page=3")->assertOk()
            ->assertJsonCount(3, 'sales_invoices.data')
            ->assertJsonPath('sales_invoices.meta.current_page', 3);
    }

    public function test_scope_is_respected(): void
    {
        $mine = Agency::factory()->create();
        $other = Agency::factory()->create();
        $chief = User::factory()->create(['role_id' => $this->role('responsable-agence')]);
        $chief->assignments()->attach($mine->id, ['is_primary' => true]);
        $colleague = User::factory()->create(['role_id' => $this->role('commercial')]);
        $colleague->assignments()->attach($mine->id, ['is_primary' => false]);
        $stranger = User::factory()->create(['role_id' => $this->role('commercial')]);
        $stranger->assignments()->attach($other->id, ['is_primary' => false]);
        $super = User::factory()->create(['role_id' => $this->role('super-admin')]);

        Sanctum::actingAs($chief);
        $this->getJson("/api/users/{$colleague->id}/overview")->assertOk();
        $this->getJson("/api/users/{$stranger->id}/overview")->assertForbidden();
        $this->getJson("/api/users/{$super->id}/overview")->assertNotFound();

        Sanctum::actingAs(User::factory()->create(['role_id' => $this->role('commercial')]));
        $this->getJson("/api/users/{$colleague->id}/overview")->assertForbidden();
    }
}
