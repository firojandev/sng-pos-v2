<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Product\Models\Category;
use Modules\Product\Models\Product;
use Modules\Sales\Models\Sale;
use Modules\Shop\Models\Shop;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\BuildsMobileApiShop;
use Tests\TestCase;

class MobileApiDashboardAndProductTest extends TestCase
{
    use BuildsMobileApiShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMobileApiShop();
    }

    public function test_the_dashboard_totals_sales_by_period_and_custom_range(): void
    {
        // Thursday 3 December 2026: the week starts on Monday 30 November.
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(12, 0));

        $this->createSale($this->shop, '2026-12-03', total: 100, paid: 100);
        $this->createSale($this->shop, '2026-12-02', total: 50, paid: 20);
        $this->createSale($this->shop, '2026-11-15', total: 30, paid: 30);
        $this->createSale($this->shop, '2025-06-01', total: 200, paid: 200);
        $this->createSale($this->createShop('Other Shop'), '2026-12-03', total: 999, paid: 999);

        $this->asApiUser()
            ->getJson(route('api.v1.dashboard.sales', ['from' => '2025-01-01', 'to' => '2025-12-31']))
            ->assertOk()
            ->assertJsonPath('data.today.total', 100)
            ->assertJsonPath('data.today.invoices', 1)
            ->assertJsonPath('data.yesterday.total', 50)
            ->assertJsonPath('data.yesterday.due', 30)
            ->assertJsonPath('data.this_week.from', '2026-11-30')
            ->assertJsonPath('data.this_week.total', 150)
            ->assertJsonPath('data.this_month.total', 150)
            ->assertJsonPath('data.this_year.total', 180)
            ->assertJsonPath('data.custom.total', 200)
            ->assertJsonPath('data.custom.invoices', 1);
    }

    public function test_the_custom_range_must_have_both_dates_in_order(): void
    {
        $this->asApiUser()
            ->getJson(route('api.v1.dashboard.sales', ['from' => '2026-12-10', 'to' => '2026-12-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->asApiUser()
            ->getJson(route('api.v1.dashboard.sales', ['from' => '2026-12-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_staff_without_the_sales_figure_permission_cannot_see_the_dashboard(): void
    {
        $cashier = $this->createStaff(['sales.view', 'sales.create']);

        $this->asApiUser($cashier)
            ->getJson(route('api.v1.dashboard.sales'))
            ->assertForbidden();
    }

    public function test_the_product_list_shows_prices_and_stock_of_the_shops_products_only(): void
    {
        $rice = $this->createStockedProduct(stock: 40);
        $this->createStockedProduct(['name' => 'Sugar 1kg', 'sku' => 'SUG-1'], stock: 5);
        $otherShop = $this->createShop('Other Shop');
        $this->createForeignProduct($otherShop);

        $this->asApiUser()
            ->getJson(route('api.v1.products.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $rice->id)
            ->assertJsonPath('data.0.name', 'Rice 5kg')
            ->assertJsonPath('data.0.sku', 'RICE-5')
            ->assertJsonPath('data.0.purchase_price', 500)
            ->assertJsonPath('data.0.min_sale_price', 550)
            ->assertJsonPath('data.0.sale_price', 600)
            ->assertJsonPath('data.0.current_stock', 40)
            ->assertJsonPath('data.0.unit.short_code', 'pcs')
            ->assertJsonPath('meta.total', 2);
    }

    public function test_products_can_be_searched_by_name_or_code_and_sorted_by_stock(): void
    {
        $this->createStockedProduct(stock: 40);
        $sugar = $this->createStockedProduct(['name' => 'Sugar 1kg', 'sku' => 'SUG-1'], stock: 5);

        $this->asApiUser()
            ->getJson(route('api.v1.products.index', ['search' => 'sug']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sugar->id);

        $this->asApiUser()
            ->getJson(route('api.v1.products.index', ['search' => 'SUG-1']))
            ->assertJsonCount(1, 'data');

        $this->asApiUser()
            ->getJson(route('api.v1.products.index', ['sort' => 'stock']))
            ->assertJsonPath('data.0.id', $sugar->id);
    }

    public function test_a_product_is_added_with_the_short_mobile_form(): void
    {
        $response = $this->asApiUser()->postJson(route('api.v1.products.store'), [
            'name' => 'Soybean Oil',
            'sku' => 'OIL-5L',
            'size' => '5 Litre',
            'purchase_price' => 800,
            'sale_price' => 950,
            'min_sale_price' => 900,
            'unit_id' => $this->piece->id,
            'category_id' => $this->category->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Soybean Oil')
            ->assertJsonPath('data.size', '5 Litre')
            ->assertJsonPath('data.min_sale_price', 900)
            ->assertJsonPath('data.current_stock', 0)
            ->assertJsonPath('data.unit.id', $this->piece->id)
            ->assertJsonPath('data.category.id', $this->category->id);

        $product = Product::findOrFail($response->json('data.id'));
        $this->assertSame($this->shop->id, $product->shop_id);
        $this->assertSame('active', $product->status);
        $this->assertTrue((bool) $product->units->sole()->pivot->is_base);
    }

    public function test_a_blank_minimum_price_defaults_to_cost_plus_the_markup(): void
    {
        $this->asApiUser()->postJson(route('api.v1.products.store'), [
            'name' => 'Lentil',
            'purchase_price' => 100,
            'sale_price' => 130,
            'unit_id' => $this->piece->id,
            'category_id' => $this->category->id,
        ])->assertCreated()->assertJsonPath('data.min_sale_price', 110);
    }

    public function test_adding_a_product_is_validated(): void
    {
        $this->asApiUser()->postJson(route('api.v1.products.store'), [
            'name' => 'Lentil',
            'purchase_price' => 100,
            'sale_price' => 130,
            'min_sale_price' => 150,
            'category_id' => $this->category->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['min_sale_price', 'units']);

        $this->assertDatabaseMissing('products', ['name' => 'Lentil']);
    }

    public function test_another_shops_product_cannot_be_viewed(): void
    {
        $otherShop = $this->createShop('Other Shop');
        $foreign = $this->createForeignProduct($otherShop);

        $this->asApiUser()->getJson(route('api.v1.products.show', $foreign->id))->assertNotFound();
    }

    public function test_staff_without_product_permissions_cannot_list_or_add_products(): void
    {
        $cashier = $this->createStaff(['sales.view', 'sales.create']);

        $this->asApiUser($cashier)->getJson(route('api.v1.products.index'))->assertForbidden();
        $this->asApiUser($cashier)->postJson(route('api.v1.products.store'), [])->assertForbidden();
    }

    private function createForeignProduct(Shop $shop): Product
    {
        $category = Category::create(['shop_id' => $shop->id, 'name' => 'Foreign', 'status' => 'active']);

        return Product::create([
            'shop_id' => $shop->id,
            'category_id' => $category->id,
            'name' => 'Foreign Rice',
            'purchase_price' => 1,
            'sale_price' => 2,
            'status' => 'active',
        ]);
    }

    private function createSale(Shop $shop, string $date, float $total, float $paid): Sale
    {
        return Sale::create([
            'shop_id' => $shop->id,
            'sale_date' => $date,
            'subtotal' => $total,
            'total' => $total,
            'paid_amount' => $paid,
            'due_amount' => $total - $paid,
            'payment_status' => $paid >= $total ? 'paid' : 'partial',
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function createStaff(array $permissions): User
    {
        $role = Role::create(['name' => 'Cashier', 'guard_name' => 'web', 'shop_id' => $this->shop->id]);
        $role->syncPermissions($permissions);

        $staff = User::create([
            'name' => 'Cashier',
            'email' => 'cashier@mobile.test',
            'email_verified_at' => now(),
            'password' => 'secret-password',
            'shop_id' => $this->shop->id,
        ]);
        $staff->syncRoles([$role]);

        return $staff;
    }
}
