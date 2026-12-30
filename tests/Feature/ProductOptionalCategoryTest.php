<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Product\Models\Category;
use Modules\Product\Models\Product;
use Tests\Feature\Concerns\BuildsMobileApiShop;
use Tests\TestCase;

class ProductOptionalCategoryTest extends TestCase
{
    use BuildsMobileApiShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMobileApiShop();
    }

    public function test_the_create_and_edit_forms_do_not_require_a_category(): void
    {
        $product = $this->createStockedProduct();

        foreach ([route('products.create'), route('products.edit', $product)] as $url) {
            $html = $this->actingAs($this->user)->get($url)->assertOk()->getContent();

            $this->assertSame(1, preg_match('/<select[^>]*name="category_id"[^>]*>/', $html, $select));
            $this->assertStringNotContainsString('required', $select[0]);
        }
    }

    public function test_a_product_is_added_without_a_category_and_can_be_sold(): void
    {
        $this->actingAs($this->user)
            ->post(route('products.store'), $this->payload(['category_id' => '']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('products.index'));

        $product = Product::where('name', 'Loose Item')->firstOrFail();
        $this->assertNull($product->category_id);
        $this->assertTrue(Product::availableInShop()->whereKey($product->id)->exists());
    }

    public function test_the_category_can_be_removed_when_editing_a_product(): void
    {
        $product = $this->createStockedProduct();

        $this->actingAs($this->user)
            ->put(route('products.update', $product), $this->payload(['category_id' => '']))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('products.index'));

        $this->assertNull($product->fresh()->category_id);
    }

    public function test_a_sub_category_needs_its_category(): void
    {
        $subCategory = Category::create(['shop_id' => $this->shop->id, 'name' => 'Rice', 'parent_id' => $this->category->id]);
        $payload = $this->payload(['category_id' => '', 'sub_category_id' => $subCategory->id]);

        $this->actingAs($this->user)->post(route('products.store'), $payload)->assertSessionHasErrors('category_id');
        $this->actingAs($this->user)->put(route('products.update', $this->createStockedProduct()), $payload)->assertSessionHasErrors('category_id');
    }

    public function test_the_edit_form_keeps_a_category_the_shop_no_longer_sells(): void
    {
        $product = $this->createStockedProduct();
        $otherCategory = Category::create(['shop_id' => $this->shop->id, 'name' => 'Electronics']);
        $this->shop->categories()->sync([$otherCategory->id]);

        $this->actingAs($this->user)
            ->get(route('products.edit', $product))
            ->assertOk()
            ->assertViewHas('categories', fn ($categories) => $categories->contains('id', $product->category_id));
    }

    public function test_deleting_a_category_record_keeps_its_products(): void
    {
        $product = $this->createStockedProduct();

        $this->category->delete();

        $this->assertNull($product->fresh()->category_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Loose Item',
            'purchase_price' => 100,
            'sale_price' => 150,
            'status' => 'active',
            'units' => [['unit_id' => $this->piece->id, 'is_base' => 1, 'conversion_factor' => 1]],
            ...$overrides,
        ];
    }
}
