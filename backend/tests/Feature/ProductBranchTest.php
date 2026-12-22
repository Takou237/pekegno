<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\CatalogRevenueService;
use App\Support\SaleBranch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * B24 — la branche d'un article est stockée sur l'article et sert de source
 * unique au Store, au suivi des ventes et à la comptabilité par élément.
 */
class ProductBranchTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_is_persisted_from_article_or_category(): void
    {
        $academy = Category::factory()->create(['name' => 'academy']);
        $books = Category::factory()->create(['name' => 'Livre']);

        $academyProduct = Product::factory()->create(['category_id' => $academy->id]);
        $bookProduct = Product::factory()->create(['category_id' => $books->id]);
        $studioService = Service::factory()->create([
            'category_id' => $academy->id,
            'branch' => 'studio',
        ]);
        $bookService = Service::factory()->create(['category_id' => $books->id]);

        $this->assertSame('academy', $academyProduct->fresh()->branch);
        $this->assertSame(Product::DEFAULT_BRANCH, $bookProduct->fresh()->branch);
        $this->assertSame('studio', $studioService->fresh()->branch);
        $this->assertSame(Service::DEFAULT_BRANCH, $bookService->fresh()->branch);
    }

    public function test_catalog_revenue_exposes_branch_per_item_and_in_totals(): void
    {
        $academy = Category::factory()->create(['name' => 'academy']);
        $books = Category::factory()->create(['name' => 'Livre']);

        $academyProduct = Product::factory()->create(['category_id' => $academy->id, 'name' => 'Cours']);
        $bookProduct = Product::factory()->create(['category_id' => $books->id, 'name' => 'Livre']);
        $studioService = Service::factory()->create([
            'category_id' => $books->id,
            'branch' => 'studio',
            'name' => 'Coaching',
        ]);

        $report = app(CatalogRevenueService::class)
            ->report(now()->startOfMonth(), now()->endOfMonth(), null);

        $rows = collect($report['rows'])->keyBy('key');

        $this->assertSame('academy', $rows["product:{$academyProduct->id}"]['branch']);
        $this->assertSame('store', $rows["product:{$bookProduct->id}"]['branch']);
        $this->assertSame('studio', $rows["service:{$studioService->id}"]['branch']);

        foreach (['academy', 'store', 'studio'] as $branch) {
            $this->assertArrayHasKey($branch, $report['totals']['by_branch']);
        }
    }

    public function test_sale_branch_sql_reads_service_and_product_branch_instead_of_forcing_store(): void
    {
        $agency = Agency::factory()->create();
        $seller = User::factory()->create();
        $studioService = Service::factory()->create(['branch' => 'studio']);
        $academyProduct = Product::factory()->create(['branch' => 'academy']);
        $storeProduct = Product::factory()->create(['branch' => 'store']);

        $invoice = Invoice::create([
            'number' => 'FAC-BR-1',
            'agency_id' => $agency->id,
            'client_name' => 'Client',
            'seller_user_id' => $seller->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'total_amount' => 3000,
            'amount_paid' => 0,
            'discount' => 0,
            'vat_rate' => 0,
            'status' => 'unpaid',
            'validation_status' => Invoice::VALIDATION_VALIDATED,
        ]);

        $studioItem = $invoice->items()->create([
            'service_id' => $studioService->id,
            'label' => 'Shoot',
            'unit_price' => 1000,
            'quantity' => 1,
            'line_total' => 1000,
        ]);
        $academyItem = $invoice->items()->create([
            'product_id' => $academyProduct->id,
            'label' => 'Support',
            'unit_price' => 1000,
            'quantity' => 1,
            'line_total' => 1000,
        ]);
        $storeItem = $invoice->items()->create([
            'product_id' => $storeProduct->id,
            'label' => 'Livre',
            'unit_price' => 1000,
            'quantity' => 1,
            'line_total' => 1000,
        ]);

        $branches = SaleBranch::joinCatalog(DB::table('invoice_items'))
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.id', $invoice->id)
            ->selectRaw('invoice_items.id, '.SaleBranch::branchSql().' as branch')
            ->pluck('branch', 'id');

        $this->assertSame('studio', $branches[$studioItem->id]);
        $this->assertSame('academy', $branches[$academyItem->id]);
        $this->assertSame('store', $branches[$storeItem->id]);
    }
}
