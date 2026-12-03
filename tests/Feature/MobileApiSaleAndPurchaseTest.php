<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Product;
use Modules\Purchase\Models\Purchase;
use Modules\Sales\Models\Sale;
use Modules\Supplier\Models\Supplier;
use Tests\Feature\Concerns\BuildsMobileApiShop;
use Tests\TestCase;

class MobileApiSaleAndPurchaseTest extends TestCase
{
    use BuildsMobileApiShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMobileApiShop();
    }

    public function test_a_sale_is_recorded_in_the_default_warehouse_and_takes_stock(): void
    {
        $product = $this->createStockedProduct(stock: 10);

        $response = $this->asApiUser()->postJson(route('api.v1.sales.store'), [
            'items' => [['product_id' => $product->id, 'unit_id' => $this->piece->id, 'quantity' => 3, 'unit_price' => 600]],
            'payments' => [['account_id' => $this->cashAccount->id, 'method' => 'cash', 'amount' => 1800]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.total', 1800)
            ->assertJsonPath('data.paid_amount', 1800)
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.sale_date', now()->toDateString())
            ->assertJsonPath('data.warehouse.id', $this->warehouse->id)
            ->assertJsonPath('data.items.0.product.id', $product->id)
            ->assertJsonPath('data.items.0.quantity', 3)
            ->assertJsonPath('data.payments.0.amount', 1800);

        $sale = Sale::sole();
        $this->assertSame('SL-'.str_pad((string) $sale->id, 4, '0', STR_PAD_LEFT), $response->json('data.invoice_no'));
        $this->assertEqualsWithDelta(7, (float) Batch::where('product_id', $product->id)->sum('quantity'), 0.0001);
    }

    public function test_a_sale_below_the_minimum_price_is_rejected(): void
    {
        $product = $this->createStockedProduct(stock: 10);

        $this->asApiUser()->postJson(route('api.v1.sales.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 500]],
            'payments' => [['account_id' => $this->cashAccount->id, 'method' => 'cash', 'amount' => 500]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.unit_price');

        $this->assertSame(0, Sale::count());
    }

    public function test_a_sale_cannot_exceed_the_stock(): void
    {
        $product = $this->createStockedProduct(stock: 2);

        $this->asApiUser()->postJson(route('api.v1.sales.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 600]],
            'payments' => [['method' => 'cash', 'amount' => 1800]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertSame(0, Sale::count());
    }

    public function test_a_sale_cannot_use_another_shops_warehouse_or_account(): void
    {
        $product = $this->createStockedProduct(stock: 10);
        $otherShop = $this->createShop('Other Shop');
        $otherWarehouse = $this->createWarehouse($otherShop);

        $this->asApiUser()->postJson(route('api.v1.sales.store'), [
            'warehouse_id' => $otherWarehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 600]],
            'payments' => [['method' => 'cash', 'amount' => 600]],
        ])->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');

        $this->assertSame(0, Sale::count());
    }

    public function test_sales_are_listed_and_shown(): void
    {
        $product = $this->createStockedProduct(stock: 10);
        $saleId = $this->asApiUser()->postJson(route('api.v1.sales.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 600]],
            'payments' => [['method' => 'cash', 'amount' => 600]],
        ])->assertCreated()->json('data.id');

        $this->asApiUser()
            ->getJson(route('api.v1.sales.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $saleId)
            ->assertJsonMissingPath('data.0.items');

        $this->asApiUser()
            ->getJson(route('api.v1.sales.show', $saleId))
            ->assertOk()
            ->assertJsonPath('data.items.0.product.name', 'Rice 5kg');
    }

    public function test_a_purchase_adds_stock_and_updates_the_purchase_price(): void
    {
        $product = $this->createStockedProduct(stock: 0);
        $supplier = Supplier::create(['company_id' => $this->shop->company_id, 'shop_id' => $this->shop->id, 'name' => 'Wholesaler', 'status' => 'active']);

        $response = $this->asApiUser()->postJson(route('api.v1.purchases.store'), [
            'supplier_id' => $supplier->id,
            'items' => [[
                'product_id' => $product->id,
                'unit_id' => $this->piece->id,
                'quantity' => 20,
                'purchase_price' => 520,
                'sale_price' => 620,
            ]],
            'payments' => [['account_id' => $this->cashAccount->id, 'method' => 'cash', 'amount' => 4000]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.total', 10400)
            ->assertJsonPath('data.paid_amount', 4000)
            ->assertJsonPath('data.due_amount', 6400)
            ->assertJsonPath('data.payment_status', 'partial')
            ->assertJsonPath('data.supplier.id', $supplier->id)
            ->assertJsonPath('data.items.0.received_quantity', 20);

        $this->assertEqualsWithDelta(20, (float) Batch::where('product_id', $product->id)->sum('quantity'), 0.0001);
        $product = Product::findOrFail($product->id);
        $this->assertSame('520.00', $product->purchase_price);
        $this->assertSame('620.00', $product->sale_price);

        $this->asApiUser()
            ->getJson(route('api.v1.products.show', $product->id))
            ->assertJsonPath('data.current_stock', 20);
    }

    public function test_a_due_purchase_needs_a_supplier(): void
    {
        $product = $this->createStockedProduct(stock: 0);

        $this->asApiUser()->postJson(route('api.v1.purchases.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'purchase_price' => 500, 'sale_price' => 600]],
        ])->assertUnprocessable()->assertJsonValidationErrors('supplier_id');

        $this->assertSame(0, Purchase::count());
    }

    public function test_purchases_are_listed_and_shown(): void
    {
        $product = $this->createStockedProduct(stock: 0);
        $purchaseId = $this->asApiUser()->postJson(route('api.v1.purchases.store'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'purchase_price' => 500, 'sale_price' => 600]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ])->assertCreated()->json('data.id');

        $this->asApiUser()
            ->getJson(route('api.v1.purchases.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $purchaseId);

        $this->asApiUser()
            ->getJson(route('api.v1.purchases.show', $purchaseId))
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity', 2);
    }

    public function test_form_lookups_list_the_shops_choices(): void
    {
        $this->asApiUser()->getJson(route('api.v1.lookups.categories'))->assertOk()->assertJsonPath('data.0.id', $this->category->id);
        $this->asApiUser()->getJson(route('api.v1.lookups.units'))->assertOk()->assertJsonPath('data.0.id', $this->piece->id);
        $this->asApiUser()->getJson(route('api.v1.lookups.warehouses'))->assertOk()->assertJsonPath('data.0.is_default', true);
        $this->asApiUser()->getJson(route('api.v1.lookups.accounts'))->assertOk()->assertJsonPath('data.0.id', $this->cashAccount->id);
        $this->asApiUser()->getJson(route('api.v1.lookups.payment-methods'))->assertOk()->assertJsonPath('data.0.key', 'cash');
    }
}
