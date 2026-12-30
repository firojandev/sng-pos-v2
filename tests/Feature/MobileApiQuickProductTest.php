<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Product;
use Modules\Product\Models\StockAdjustment;
use Modules\Product\Models\StockMovement;
use Modules\Product\Models\Unit;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\BuildsMobileApiShop;
use Tests\TestCase;

class MobileApiQuickProductTest extends TestCase
{
    use BuildsMobileApiShop, RefreshDatabase;

    private const BARCODE = '8941100500123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMobileApiShop();
    }

    public function test_a_product_is_added_with_only_a_barcode_and_a_unit(): void
    {
        $this->quickAdd()
            ->assertCreated()
            ->assertJsonPath('data.name', self::BARCODE)
            ->assertJsonPath('data.barcode', self::BARCODE)
            ->assertJsonPath('data.purchase_price', 0)
            ->assertJsonPath('data.sale_price', 0)
            ->assertJsonPath('data.min_sale_price', null)
            ->assertJsonPath('data.current_stock', 0)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.category', null)
            ->assertJsonPath('data.unit.id', $this->piece->id);

        $this->assertDatabaseCount('batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_opening_stock_is_kept_in_a_batch_of_the_default_warehouse_and_recorded(): void
    {
        $this->quickAdd(['name' => 'Lux Soap', 'purchase_price' => 50, 'sale_price' => 65, 'min_sale_price' => 60, 'stock' => 24.5])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Lux Soap')
            ->assertJsonPath('data.min_sale_price', 60)
            ->assertJsonPath('data.current_stock', 24.5);

        $batch = Batch::sole();
        $this->assertSame($this->warehouse->id, $batch->warehouse_id);
        $this->assertSame($this->shop->id, $batch->shop_id);
        $this->assertEquals(24.5, $batch->quantity);
        $this->assertEquals(50, $batch->unit_cost);

        $adjustment = StockAdjustment::sole();
        $this->assertSame('increase', $adjustment->type);
        $this->assertSame($this->user->id, $adjustment->created_by);

        $movement = StockMovement::sole();
        $this->assertSame('adjustment_increase', $movement->type);
        $this->assertSame($batch->id, $movement->batch_id);
        $this->assertSame($adjustment->id, $movement->reference_id);
        $this->assertEquals(24.5, $movement->quantity_change);
    }

    public function test_a_blank_minimum_price_is_cost_plus_the_markup_but_not_above_the_sale_price(): void
    {
        $this->quickAdd(['purchase_price' => 100, 'sale_price' => 150])->assertCreated()->assertJsonPath('data.min_sale_price', 110);
        $this->quickAdd(['barcode' => 'B-2', 'purchase_price' => 100, 'sale_price' => 105])->assertCreated()->assertJsonPath('data.min_sale_price', 105);
        $this->quickAdd(['barcode' => 'B-3', 'purchase_price' => 100])->assertCreated()->assertJsonPath('data.min_sale_price', null);
    }

    public function test_stock_needs_a_purchase_price(): void
    {
        $this->quickAdd(['stock' => 5])->assertUnprocessable()->assertJsonValidationErrors('purchase_price');
        $this->quickAdd(['stock' => 5, 'purchase_price' => 0])->assertUnprocessable()->assertJsonValidationErrors('purchase_price');

        $this->assertDatabaseCount('products', 0);
    }

    public function test_stock_needs_the_stock_adjust_permission(): void
    {
        $staff = $this->createStaff(['products.create']);

        $this->quickAdd(['stock' => 5, 'purchase_price' => 10], $staff)
            ->assertForbidden()
            ->assertJsonPath('code', 'stock_forbidden');
        $this->assertDatabaseCount('products', 0);

        $this->quickAdd(['stock' => 0], $staff)->assertCreated();
        $this->asApiUser($staff)->getJson(route('api.v1.auth.me'))->assertJsonPath('data.abilities.stock.adjust', false);
        $this->asApiUser()->getJson(route('api.v1.auth.me'))->assertJsonPath('data.abilities.stock.adjust', true);
    }

    public function test_adding_a_product_needs_the_create_permission(): void
    {
        $this->quickAdd([], $this->createStaff(['products.view']))->assertForbidden();
    }

    public function test_a_failed_stock_entry_leaves_no_product_behind(): void
    {
        $this->warehouse->update(['status' => 'inactive']);

        $this->quickAdd(['purchase_price' => 10, 'stock' => 5])->assertUnprocessable()->assertJsonValidationErrors('stock');

        $this->assertDatabaseCount('products', 0);
    }

    public function test_the_input_is_validated(): void
    {
        $otherShop = $this->createShop('Other Shop');
        $foreignUnit = Unit::create(['shop_id' => $otherShop->id, 'company_id' => $otherShop->company_id, 'name' => 'Box', 'short_code' => 'box']);

        $this->quickAdd(['barcode' => '', 'unit_id' => null])->assertUnprocessable()->assertJsonValidationErrors(['barcode', 'unit_id']);
        $this->quickAdd(['unit_id' => $foreignUnit->id])->assertUnprocessable()->assertJsonValidationErrors('unit_id');
        $this->quickAdd(['stock' => -1])->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->quickAdd(['stock' => 1.234, 'purchase_price' => 5])->assertUnprocessable()->assertJsonValidationErrors('stock');
        $this->quickAdd(['sale_price' => 50, 'min_sale_price' => 60])->assertUnprocessable()->assertJsonValidationErrors('min_sale_price');
    }

    public function test_saving_the_same_barcode_twice_does_not_add_stock_again(): void
    {
        $data = ['purchase_price' => 10, 'stock' => 5];

        $this->quickAdd($data)->assertCreated();
        $this->quickAdd($data)->assertUnprocessable()->assertJsonValidationErrors('barcode');

        $this->assertEquals(5, Batch::sum('quantity'));
    }

    public function test_a_product_is_found_by_its_exact_barcode_only(): void
    {
        $qrText = 'https://example.com/p?id=1&x=a b';
        $product = $this->createStockedProduct(['barcode' => $qrText]);

        $this->lookUp($qrText)->assertOk()->assertJsonPath('data.id', $product->id)->assertJsonPath('data.current_stock', 50);
        $this->lookUp('https://example.com')->assertNotFound()->assertJsonPath('code', 'barcode_not_found');
        $this->lookUp('')->assertUnprocessable()->assertJsonValidationErrors('barcode');
    }

    public function test_another_shops_barcode_is_not_found_and_can_be_used(): void
    {
        $otherShop = $this->createShop('Other Shop');
        Product::create(['shop_id' => $otherShop->id, 'name' => 'Foreign', 'barcode' => self::BARCODE, 'purchase_price' => 1, 'sale_price' => 2]);

        $this->lookUp(self::BARCODE)->assertNotFound();
        $this->quickAdd()->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function quickAdd(array $data = [], ?User $user = null): TestResponse
    {
        return $this->asApiUser($user)->postJson(route('api.v1.products.quick-store'), [
            'barcode' => self::BARCODE,
            'unit_id' => $this->piece->id,
            ...$data,
        ]);
    }

    private function lookUp(string $barcode): TestResponse
    {
        return $this->asApiUser()->getJson(route('api.v1.products.by-barcode', ['barcode' => $barcode]));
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
