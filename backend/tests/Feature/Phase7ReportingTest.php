<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Commercial;
use App\Models\Country;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccountingCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Phase7ReportingTest extends TestCase
{
    use \Tests\Concerns\LineCategory;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, AccountingCategorySeeder::class]);
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create([
            'role_id' => Role::where('name', 'super-admin')->value('id'),
        ]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function createCommercial(array $attributes = []): array
    {
        return $this->postJson('/api/commercials', array_merge([
            'first_name' => 'Jean',
            'last_name' => 'Dupont',
            'commission_type' => 'percent',
            'commission_value' => 10,
        ], $attributes))->assertStatus(201)->json();
    }

    private function createInvoice(array $attributes = []): array
    {
        return $this->postJson('/api/invoices', array_merge([
            'commercial_id' => auth()->id(),
            'advance' => 10000,
            'items' => [
                ['category_id' => $this->lineCategoryId(), 'label' => 'Formation', 'unit_price' => 10000, 'quantity' => 1],
            ],
        ], $attributes))->assertStatus(201)->json();
    }

    private int $prospectSeq = 0;

    private function createProspect(array $attributes = []): array
    {
        // P22 : chaque prospect est une personne différente (les doublons sont refusés).
        $n = ++$this->prospectSeq;

        return $this->postJson('/api/prospects', array_merge([
            'first_name' => 'Paul',
            'last_name' => "Prospect {$n}",
            'email' => "prospect{$n}@example.com",
        ], $attributes))->assertStatus(201)->json();
    }

    /**
     * Ticket T2 : le CA d'une agence vu depuis sa propre page doit correspondre
     * au CA de la même agence agrégé dans les stats groupe (mêmes définitions
     * : payée + validée + non annulée, même période).
     */
    public function test_agency_revenue_matches_group_aggregate(): void
    {
        $this->actingAsAdmin();

        $agency = Agency::factory()->create();
        $period = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()];

        // Facture validée payée : comptée partout (1 ligne × 10 000).
        $this->createInvoice(['agency_id' => $agency->id, 'advance' => 10000, 'payment_type' => 'cash']);

        // Facture créée par un commercial : reste pending, ne doit être comptée
        // ni au niveau agence ni au niveau groupe.
        $commercialUser = Commercial::factory()->create(['agency_id' => $agency->id]);
        Sanctum::actingAs(User::factory()->create([
            'role_id' => Role::where('name', 'commercial')->value('id'),
        ]));
        $this->postJson('/api/invoices', [
            'agency_id' => $agency->id,
            'commercial_id' => auth()->id(),
            'items' => [['category_id' => $this->lineCategoryId(), 'label' => 'Formation', 'unit_price' => 10000, 'quantity' => 1]],
            'advance' => 1000,
            'payment_type' => 'cash',
            'proof_file' => $this->fakeProof(),
        ])->assertStatus(201);

        Sanctum::actingAs(User::factory()->create([
            'role_id' => Role::where('name', 'super-admin')->value('id'),
        ]));

        $agencyStats = $this->getJson('/api/stats/agency/'.$agency->id.'?'.http_build_query($period))->assertOk()->json();
        $groupStats = $this->getJson('/api/stats/group?'.http_build_query($period))->assertOk()->json();

        $this->assertEquals(10000, $agencyStats['revenue']);
        $this->assertEquals($agencyStats['revenue'], $groupStats['revenue'], 'Le CA agence doit correspondre au CA groupe pour une agence unique.');
    }

    /**
     * Ticket T11 : chaque pays facture dans sa monnaie ; les agrégats
     * PEKEGNO GROUP sont convertis via le taux d'équivalence du pays.
     */
    public function test_group_aggregates_convert_country_currency(): void
    {
        $this->actingAsAdmin();

        $organizationId = Organization::query()->value('id')
            ?? Organization::create(['name' => 'PEKEGNO GROUP', 'code' => 'PKG'])->id;
        $cmr = Country::create(['organization_id' => $organizationId, 'name' => 'Cameroun', 'code' => 'CMX', 'currency_code' => 'XAF', 'exchange_rate' => 1]);
        $civ = Country::create(['organization_id' => $organizationId, 'name' => 'Côte d\'Ivoire', 'code' => 'CIX', 'currency_code' => 'XOF', 'exchange_rate' => 2]);
        $agencyCmr = Agency::factory()->create(['country_id' => $cmr->id]);
        $agencyCiv = Agency::factory()->create(['country_id' => $civ->id]);
        $period = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()];

        $this->createInvoice(['agency_id' => $agencyCmr->id, 'advance' => 10000, 'payment_type' => 'cash']);
        $civInvoice = $this->createInvoice(['agency_id' => $agencyCiv->id, 'advance' => 10000, 'payment_type' => 'cash']);

        $this->assertSame('XOF', $civInvoice['currency_code']);

        $group = $this->getJson('/api/stats/group?'.http_build_query($period))->assertOk()->json();
        $this->assertSame('XAF', $group['currency_code']);
        $this->assertEquals(10000 + 10000 * 2, $group['revenue']);

        $dashboard = $this->getJson('/api/dashboard?'.http_build_query($period))->assertOk()->json();
        $this->assertEquals(30000, $dashboard['kpis']['revenue']);

        // Au niveau pays : monnaie locale, aucune conversion.
        $countryLevel = $this->getJson('/api/dashboard?'.http_build_query($period + ['country_id' => $civ->id]))->assertOk()->json();
        $this->assertSame('XOF', $countryLevel['currency_code']);
        $this->assertEquals(10000, $countryLevel['kpis']['revenue']);
    }

    public function test_monthly_report_options_include_all_staff_accounts_without_a_limit(): void
    {
        $this->actingAsAdmin();

        $commercialRoleId = Role::where('name', 'commercial')->value('id');
        for ($i = 0; $i < 12; $i++) {
            $user = User::factory()->create(['role_id' => $commercialRoleId]);
            Commercial::factory()->create(['user_id' => $user->id]);
        }

        $cashier = User::factory()->create([
            'role_id' => Role::where('name', 'caissier')->value('id'),
            'username' => 'monthly-cashier',
        ]);

        $options = $this->getJson('/api/commercials/report/options')->assertOk()->json();

        $this->assertCount(14, $options, 'Les 12 commerciaux liés, le caissier sans profil et le super-admin doivent être proposés.');
        $cashierOption = collect($options)->firstWhere('user_id', $cashier->id);
        $this->assertNotNull($cashierOption);
        $this->assertSame($cashier->id, $cashierOption['id']);

        $this->getJson('/api/commercials/report/options?q=monthly-cashier')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.user_id', $cashier->id);

        $this->getJson('/api/commercials/report/detail?commercial_id='.$cashier->id)
            ->assertOk()
            ->assertJsonPath('commercial.id', $cashier->id);
    }

    public function test_report_aggregates_sales_payments_and_commissions(): void
    {
        $this->actingAsAdmin();

        $commercial = $this->createCommercial();
        $employee = $this->createCommercial([
            'first_name' => 'Eve',
            'last_name' => 'Employée',
            'kind' => 'employe',
            'commission_type' => 'fixed',
            'commission_value' => 500,
        ]);

        $invoice = $this->createInvoice([
            'commercial_id' => $commercial['id'],
            'advance' => 5000,
            'payment_type' => 'cash',
        ]);

        $this->postJson("/api/invoices/{$invoice['id']}/payments", [
            'amount' => 5000,
            'payment_method' => 'om',
        ])->assertOk();

        $what = $this->createInvoice([
            'commercial_id' => $employee['id'],
            'advance' => 10000,
            'payment_type' => 'cash',
        ]);
        $this->assertNotEmpty($what['id']);

        $report = $this->getJson('/api/commercials/report')
            ->assertOk()
            ->json();

        $this->assertCount(2, $report['ranking']);

        $row = collect($report['ranking'])->firstWhere('id', $commercial['id']);
        $this->assertEquals(1, $row['sales_count']);
        $this->assertEquals(10000, $row['revenue_billed']);
        $this->assertEquals(10000, $row['revenue_received']);
        $this->assertEquals(2, $row['payments_count']);
        $this->assertEquals(1000, $row['commissions']);

        $employeeRow = collect($report['ranking'])->firstWhere('id', $employee['id']);
        $this->assertEquals('employe', $employeeRow['kind']);
        $this->assertEquals(1, $employeeRow['sales_count']);

        $this->assertEquals(2, $report['totals']['sales_count']);
        $this->assertEquals(20000, $report['totals']['revenue_billed']);
        $this->assertEquals(20000, $report['totals']['revenue_received']);
        $this->assertEquals(1500, $report['totals']['commissions']);
    }

    public function test_report_filters_by_kind_agency_and_commercial(): void
    {
        $this->actingAsAdmin();

        $agency = $this->postJson('/api/agencies', [
            'name' => 'Agence Douala',
            'code' => 'DLA',
            'country' => 'Cameroun',
            'city' => 'Douala',
        ])->assertStatus(201)->json();

        $commercial = $this->createCommercial(['agency_id' => $agency['id']]);
        $employee = $this->createCommercial([
            'kind' => 'employe',
            'commission_type' => 'none',
        ]);

        $this->createInvoice(['commercial_id' => $commercial['id'], 'advance' => 10000, 'payment_type' => 'cash']);
        $this->createInvoice([
            'commercial_id' => $employee['id'],
            'items' => [['category_id' => $this->lineCategoryId(), 'label' => 'Formation', 'unit_price' => 20000, 'quantity' => 1]],
            'advance' => 20000,
            'payment_type' => 'cash',
        ]);

        $byKind = $this->getJson('/api/commercials/report?kind=employe')->assertOk()->json();
        $this->assertCount(1, $byKind['ranking']);
        $this->assertSame($employee['id'], $byKind['ranking'][0]['id']);

        $byAgency = $this->getJson('/api/commercials/report?agency_id='.$agency['id'])->assertOk()->json();
        $this->assertCount(1, $byAgency['ranking']);
        $this->assertSame($agency['name'], $byAgency['ranking'][0]['agency_name']);

        $byCommercial = $this->getJson('/api/commercials/report?commercial_id='.$commercial['id'])->assertOk()->json();
        $this->assertCount(1, $byCommercial['ranking']);

        $period = $this->getJson('/api/commercials/report?from=2025-01-01&to=2025-01-31')->assertOk()->json();
        $this->assertEquals(0, $period['totals']['sales_count']);
    }

    public function test_report_counts_prospects_points_and_conversion(): void
    {
        $this->actingAsAdmin();

        $commercial = $this->createCommercial(['commission_type' => 'none']);

        $this->createProspect(['commercial_id' => $commercial['id']]);
        $this->createProspect(['commercial_id' => $commercial['id']]);

        $client = $this->postJson('/api/clients', [
            'first_name' => 'Client',
            'last_name' => 'Converti',
            'email' => 'converti@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertStatus(201)->json();

        $this->createInvoice([
            'commercial_id' => $commercial['id'],
            'client_id' => $client['id'],
            'advance' => 10000,
            'payment_type' => 'cash',
        ]);

        $report = $this->getJson('/api/commercials/report?commercial_id='.$commercial['id'])
            ->assertOk()
            ->json();

        $row = $report['ranking'][0];
        $this->assertEquals(2, $row['prospects_count']);
        $this->assertEquals(1, $row['clients_converted']);
        $this->assertEquals(33.3, $row['conversion_rate']);
    }

    public function test_report_is_exported_as_csv(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/exports/commercial-report')
            ->assertOk()
            ->assertDownload(
                'reporting-commercial-'.now()->startOfMonth()->format('Y-m-d').'-'.now()->format('Y-m-d').'.csv'
            );
    }

    public function test_report_forbidden_for_client(): void
    {
        $client = User::factory()->create([
            'role_id' => Role::where('name', 'client')->value('id'),
        ]);
        Sanctum::actingAs($client);

        $this->getJson('/api/commercials/report')->assertForbidden();
    }
}
