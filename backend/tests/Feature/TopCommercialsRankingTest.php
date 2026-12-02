<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Commercial;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P17 (retour client du 01/12) : le classement des meilleurs commerciaux se
 * filtre par agence, et le meilleur n'est jamais oublié (tri avant la limite).
 */
class TopCommercialsRankingTest extends TestCase
{
    use RefreshDatabase;

    private Agency $douala;

    private Agency $yaounde;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));
        $this->douala = Agency::factory()->create(['name' => 'Douala']);
        $this->yaounde = Agency::factory()->create(['name' => 'Yaoundé']);
    }

    private function sale(Commercial $commercial, Agency $agency, float $amount): void
    {
        Invoice::create([
            'number' => 'FAC-TOP-'.(++$this->seq),
            'agency_id' => $agency->id,
            'commercial_id' => $commercial->id,
            'invoice_date' => now()->toDateString(),
            'total_amount' => $amount,
            'amount_paid' => $amount,
            'discount' => 0,
            'vat_rate' => 0,
            'status' => 'paid',
            'validation_status' => Invoice::VALIDATION_VALIDATED,
            'validated_at' => now(),
        ]);
    }

    public function test_the_best_seller_is_ranked_first_even_among_many_commercials(): void
    {
        // 17 petits vendeurs créés avant le meilleur : l'ancien calcul n'en gardait que 15.
        for ($i = 1; $i <= 17; $i++) {
            $this->sale(Commercial::factory()->create(['agency_id' => $this->douala->id]), $this->douala, 1000 * $i);
        }
        $best = Commercial::factory()->create(['agency_id' => $this->douala->id, 'first_name' => 'Meilleur']);
        $this->sale($best, $this->douala, 900000);

        $this->getJson('/api/stats/top-commercials?limit=3')
            ->assertOk()
            ->assertJsonPath('0.id', $best->id)
            ->assertJsonPath('0.turnover', 900000);

        $this->getJson("/api/stats/agency/{$this->douala->id}")
            ->assertOk()
            ->assertJsonPath('top_commercials.0.id', $best->id);
    }

    public function test_ranking_is_filtered_by_the_agency_of_the_sale(): void
    {
        $ali = Commercial::factory()->create(['agency_id' => $this->douala->id]);
        $bea = Commercial::factory()->create(['agency_id' => $this->yaounde->id]);
        $this->sale($ali, $this->douala, 50000);
        $this->sale($bea, $this->yaounde, 80000);
        // Ali vend aussi à Yaoundé (vente inter-agences) : compté dans Yaoundé.
        $this->sale($ali, $this->yaounde, 30000);

        $douala = $this->getJson("/api/stats/top-commercials?agency_id={$this->douala->id}")->assertOk()->json();
        $this->assertSame([$ali->id], array_column($douala, 'id'));
        $this->assertEquals(50000, $douala[0]['turnover']);

        $yaounde = $this->getJson("/api/stats/top-commercials?agency_id={$this->yaounde->id}")->assertOk()->json();
        $this->assertSame([$bea->id, $ali->id], array_column($yaounde, 'id'));

        $this->getJson("/api/stats/dashboard?agency_id={$this->yaounde->id}")
            ->assertOk()
            ->assertJsonPath('top_commercials.0.id', $bea->id)
            ->assertJsonCount(2, 'top_commercials');
    }
}
