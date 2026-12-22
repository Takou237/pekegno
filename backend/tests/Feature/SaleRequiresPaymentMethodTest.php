<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P9 (retour client du 01/12) : une vente ne s'enregistre plus sans mode de
 * paiement (avant : « espèces » par défaut, sans que personne ne l'ait choisi).
 */
class SaleRequiresPaymentMethodTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\LineCategory;

    private User $client;

    private Agency $agency;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);

        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));
        $this->client = User::factory()->create(['role_id' => Role::where('name', 'client')->value('id')]);
        $this->agency = Agency::factory()->create();
    }

    private function sale(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/invoices', array_merge([
            'commercial_id' => auth()->id(),
            'agency_id' => $this->agency->id,
            'client_id' => $this->client->id,
            'advance' => 5000,
            'items' => [
                ['category_id' => $this->lineCategoryId(), 'label' => 'Prestation', 'unit_price' => 20000, 'quantity' => 1],
            ],
        ], $extra));
    }

    public function test_a_sale_without_payment_method_is_refused(): void
    {
        $this->sale(['payment_type' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_type');

        $this->assertSame(0, Invoice::count());
    }

    public function test_a_sale_with_a_payment_method_is_recorded_with_it(): void
    {
        $this->sale(['payment_type' => 'om', 'payer_phone' => '+237 690000000'])->assertCreated();

        $this->assertSame('om', Invoice::firstOrFail()->payment_type);
    }
}
