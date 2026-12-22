<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Country;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\DocumentIdentityResolver;
use Database\Seeders\AccountingCategorySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P10 (retour client du 01/12) : cachet et signature sur les factures, du plus
 * précis au plus général : département → agence → pays (direction) → groupe.
 */
class InvoiceDocumentIdentityTest extends TestCase
{
    use \Tests\Concerns\LineCategory;
    use RefreshDatabase;

    private Country $country;

    private Agency $agency;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, AccountingCategorySeeder::class]);

        $org = Organization::create(['name' => 'PEKEGNO GROUP', 'code' => 'PKG']);
        $this->country = Country::create(['organization_id' => $org->id, 'name' => 'Cameroun', 'code' => 'CMX', 'currency_code' => 'XAF']);
        $this->agency = Agency::factory()->create(['country_id' => $this->country->id]);

        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'caissier')->value('id')]));
        $id = $this->postJson('/api/invoices', [
            'commercial_id' => auth()->id(),
            'agency_id' => $this->agency->id,
            'items' => [['category_id' => $this->lineCategoryId(), 'label' => 'Audit comptable', 'unit_price' => 100000, 'quantity' => 1]],
            'advance' => 100000,
        ])->assertCreated()->json('id');
        $this->invoice = Invoice::findOrFail($id);
    }

    private function identity(): array
    {
        return app(DocumentIdentityResolver::class)->forInvoice($this->invoice->fresh());
    }

    public function test_without_any_image_the_invoice_shows_la_direction(): void
    {
        $this->assertSame(['stamp_url' => null, 'signature_url' => null, 'signatory' => 'La Direction', 'source' => null], $this->identity());
    }

    public function test_falls_back_from_department_to_group(): void
    {
        Setting::set('group_stamp_url', 'https://x/storage/uploads/groupe-cachet.png');
        Setting::set('group_signature_url', 'https://x/storage/uploads/pdg-signature.png');
        $this->assertSame('https://x/storage/uploads/groupe-cachet.png', $this->identity()['stamp_url']);
        $this->assertSame('PEKEGNO Group', $this->identity()['signatory']);

        $this->country->update(['invoice_settings' => ['stamp_url' => 'https://x/storage/uploads/direction-cachet.png']]);
        $this->assertSame('https://x/storage/uploads/direction-cachet.png', $this->identity()['stamp_url']);
        // Pas de signature au niveau du pays : celle du groupe est reprise.
        $this->assertSame('https://x/storage/uploads/pdg-signature.png', $this->identity()['signature_url']);
        $this->assertSame('La Direction', $this->identity()['signatory']);

        $this->agency->update(['stamp_url' => 'https://x/storage/uploads/agence-cachet.png', 'signature_url' => 'https://x/storage/uploads/chef-agence.png']);
        $this->assertSame('https://x/storage/uploads/agence-cachet.png', $this->identity()['stamp_url']);
        $this->assertSame('https://x/storage/uploads/chef-agence.png', $this->identity()['signature_url']);

        // Département de la vente (vente directe sans catalogue : département Agency de l'agence).
        $department = Department::create(['agency_id' => $this->agency->id, 'name' => 'Agency', 'type' => Department::TYPE_AGENCY]);
        $department->update(['stamp_url' => 'https://x/storage/uploads/dept-cachet.png']);
        $identity = $this->identity();
        $this->assertSame('https://x/storage/uploads/dept-cachet.png', $identity['stamp_url']);
        $this->assertSame('https://x/storage/uploads/chef-agence.png', $identity['signature_url']);
        $this->assertSame('Le Département Agency', $identity['signatory']);
    }

    public function test_invoice_detail_exposes_stamp_signature_and_signatory(): void
    {
        $this->agency->update(['stamp_url' => 'https://x/storage/uploads/agence-cachet.png', 'signature_url' => 'https://x/storage/uploads/chef-agence.png']);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));

        $this->getJson('/api/invoices/'.$this->invoice->id)
            ->assertOk()
            ->assertJsonPath('print.issuer.stamp_url', 'https://x/storage/uploads/agence-cachet.png')
            ->assertJsonPath('print.issuer.signature_url', 'https://x/storage/uploads/chef-agence.png')
            ->assertJsonPath('print.issuer.signatory', "L'Agence ".$this->agency->name);
    }

    public function test_agency_and_department_accept_stamp_and_signature(): void
    {
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));
        $department = Department::create(['agency_id' => $this->agency->id, 'name' => 'Academy', 'type' => Department::TYPE_ACADEMY]);

        $this->putJson('/api/agencies/'.$this->agency->id, ['stamp_url' => 'https://x/a.png', 'signature_url' => 'https://x/b.png'])
            ->assertOk()->assertJsonPath('stamp_url', 'https://x/a.png');
        $this->putJson('/api/departments/'.$department->id, ['signature_url' => 'https://x/c.png'])
            ->assertOk();
        $this->assertSame('https://x/c.png', $department->fresh()->signature_url);
    }
}
