<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Support\Features;
use Modules\Core\Support\Permissions;
use Modules\Finance\Models\Account;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\Unit;
use Modules\Sales\Models\Sale;
use Modules\Shop\Database\Seeders\SubscriptionifySeeder;
use Modules\Shop\Models\Branch;
use Modules\Shop\Models\Shop;
use Modules\Shop\Models\Warehouse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductMinimumSalePriceTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $user;

    protected Category $category;

    protected Unit $piece;

    protected Warehouse $warehouse;

    protected Account $cashAccount;

    protected function setUp(): void
    {
        parent::setUp();
        (new SubscriptionifySeeder)->run();

        foreach (Permissions::all() as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $adminRole->syncPermissions(Permission::where('guard_name', 'web')->get());

        $this->shop = Shop::create(['name' => 'Min Price Shop', 'slug' => 'min-price-shop', 'status' => 'active']);
        $this->subscribeShopToFeatures($this->shop, Features::keys());

        $this->user = User::create([
            'name' => 'Min Price Admin',
            'email' => 'admin@minprice.test',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'shop_id' => $this->shop->id,
        ]);
        $this->user->syncRoles([$adminRole]);

        $this->category = Category::create(['shop_id' => $this->shop->id, 'name' => 'General', 'status' => 'active']);
        $this->piece = Unit::create(['shop_id' => $this->shop->id, 'name' => 'Piece', 'short_code' => 'pcs']);

        $branch = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Main Branch', 'code' => 'BR-01', 'status' => 'active']);
        $this->warehouse = Warehouse::create([
            'shop_id' => $this->shop->id,
            'branch_id' => $branch->id,
            'name' => 'Main Warehouse',
            'code' => 'WH-01',
            'status' => 'active',
        ]);

        $this->cashAccount = Account::create([
            'shop_id' => $this->shop->id,
            'name' => 'Cash',
            'type' => 'cash',
            'opening_balance' => 0,
            'current_balance' => 0,
            'status' => 'active',
            'is_default' => true,
        ]);
    }

    public function test_product_form_shows_the_minimum_price_field_and_alert_quantity_defaults_to_one(): void
    {
        $response = $this->actingAs($this->user)->get(route('products.create'));

        $response->assertOk();
        $response->assertSee('name="min_sale_price"', false);
        $response->assertSee('Minimum Sales Price (৳)');
        $response->assertSee('id="product_alert_qty"', false);
        $response->assertDontSee('name="alert_qty" id="product_alert_qty" value="5"', false);
    }

    public function test_blank_minimum_price_defaults_to_purchase_price_plus_ten_percent_and_blank_alert_quantity_to_one(): void
    {
        $this->actingAs($this->user)
            ->post(route('products.store'), $this->productPayload(['min_sale_price' => '', 'alert_qty' => '']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('products.index'));

        $product = Product::where('name', 'Rice 5kg')->firstOrFail();
        $this->assertSame('1100.00', $product->min_sale_price);
        $this->assertSame(1, (int) $product->alert_qty);
    }

    public function test_an_entered_minimum_price_is_saved(): void
    {
        $this->actingAs($this->user)
            ->post(route('products.store'), $this->productPayload(['min_sale_price' => 1100, 'alert_qty' => 3]))
            ->assertSessionHasNoErrors();

        $product = Product::where('name', 'Rice 5kg')->firstOrFail();
        $this->assertSame('1100.00', $product->min_sale_price);
        $this->assertSame(3, (int) $product->alert_qty);
    }

    public function test_minimum_price_cannot_exceed_the_sale_price(): void
    {
        $this->actingAs($this->user)
            ->post(route('products.store'), $this->productPayload(['min_sale_price' => 1300]))
            ->assertSessionHasErrors('min_sale_price');

        $this->assertDatabaseMissing('products', ['name' => 'Rice 5kg']);
    }

    public function test_minimum_price_can_be_changed_when_editing_a_product(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);

        $this->actingAs($this->user)
            ->put(route('products.update', $product), $this->productPayload(['min_sale_price' => 1150]))
            ->assertSessionHasNoErrors();

        $this->assertSame('1150.00', $product->fresh()->min_sale_price);
    }

    public function test_a_shop_minimum_price_cannot_exceed_the_shop_sale_price(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);

        $this->actingAs($this->user)
            ->put(route('products.shop-price.update', $product), ['sale_price' => 1100, 'min_sale_price' => 1150])
            ->assertSessionHasErrors('min_sale_price');

        $this->actingAs($this->user)
            ->put(route('products.shop-price.update', $product), ['sale_price' => 1100, 'min_sale_price' => 1080])
            ->assertSessionHasNoErrors();

        $this->assertSame('1080.00', $product->fresh()->min_sale_price);
    }

    public function test_a_sale_below_the_minimum_price_is_rejected(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, unitPrice: 1000))
            ->assertSessionHasErrors('items.0.unit_price');

        $this->assertSame(0, Sale::count());
    }

    public function test_a_sale_at_the_minimum_price_is_allowed(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 2, unitPrice: 1050))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('sales.index'));

        $this->assertSame(1, Sale::count());
    }

    public function test_a_line_discount_that_drops_below_the_minimum_is_rejected(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 2, unitPrice: 1200, discount: 400))
            ->assertSessionHasErrors('items.0.unit_price');

        $this->assertSame(0, Sale::count());
    }

    public function test_the_minimum_is_compared_per_base_unit_for_larger_units(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);
        $box = Unit::create(['shop_id' => $this->shop->id, 'name' => 'Box', 'short_code' => 'box']);
        $product->units()->attach($box->id, ['is_base' => false, 'conversion_factor' => 10, 'is_smaller_unit' => false]);

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, unitPrice: 10000, unitId: $box->id))
            ->assertSessionHasErrors('items.0.unit_price');

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, unitPrice: 10500, unitId: $box->id))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Sale::count());
    }

    public function test_products_without_a_minimum_price_are_not_restricted(): void
    {
        $product = $this->createProduct(minSalePrice: null);

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, unitPrice: 10))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Sale::count());
    }

    public function test_the_shop_minimum_price_override_is_enforced(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);
        $this->actingAs($this->user)
            ->put(route('products.shop-price.update', $product), ['min_sale_price' => 1150])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, unitPrice: 1100))
            ->assertSessionHasErrors('items.0.unit_price');

        $this->assertSame(0, Sale::count());
    }

    public function test_editing_a_sale_below_the_minimum_price_is_rejected(): void
    {
        $product = $this->createProduct(minSalePrice: 1050);
        $this->actingAs($this->user)
            ->post(route('sales.store'), $this->salePayload($product, quantity: 1, unitPrice: 1200))
            ->assertSessionHasNoErrors();
        $sale = Sale::sole();

        $this->actingAs($this->user)
            ->put(route('sales.update', $sale), $this->salePayload($product, quantity: 1, unitPrice: 900))
            ->assertSessionHasErrors('items.0.unit_price');

        $this->assertSame('1200.00', $sale->fresh()->total);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function productPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Rice 5kg',
            'category_id' => $this->category->id,
            'purchase_price' => 1000,
            'sale_price' => 1200,
            'status' => 'active',
            'units' => [
                ['unit_id' => $this->piece->id, 'is_base' => true, 'conversion_factor' => 1],
            ],
        ], $overrides);
    }

    private function createProduct(?float $minSalePrice): Product
    {
        $product = Product::create([
            'shop_id' => $this->shop->id,
            'category_id' => $this->category->id,
            'name' => 'Rice 5kg',
            'purchase_price' => 1000,
            'sale_price' => 1200,
            'min_sale_price' => $minSalePrice,
            'status' => 'active',
        ]);
        $product->units()->attach($this->piece->id, ['is_base' => true, 'conversion_factor' => 1, 'is_smaller_unit' => false]);

        Batch::create([
            'shop_id' => $this->shop->id,
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'batch_no' => 'B-'.$product->id,
            'quantity' => 500,
        ]);

        return $product;
    }

    /**
     * @return array<string, mixed>
     */
    private function salePayload(Product $product, float $quantity, float $unitPrice, float $discount = 0, ?int $unitId = null): array
    {
        $lineTotal = round($quantity * $unitPrice - $discount, 2);

        return [
            'warehouse_id' => $this->warehouse->id,
            'sale_date' => now()->toDateString(),
            'items' => [
                [
                    'product_id' => $product->id,
                    'unit_id' => $unitId ?? $this->piece->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                ],
            ],
            'payments' => [
                ['account_id' => $this->cashAccount->id, 'method' => 'cash', 'amount' => $lineTotal],
            ],
        ];
    }
}
