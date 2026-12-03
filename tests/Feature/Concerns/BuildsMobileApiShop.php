<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use Modules\Auth\Services\ApiTokenManager;
use Modules\Core\Support\Features;
use Modules\Core\Support\Permissions;
use Modules\Finance\Models\Account;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\Unit;
use Modules\Shop\Database\Seeders\SubscriptionifySeeder;
use Modules\Shop\Models\Branch;
use Modules\Shop\Models\Shop;
use Modules\Shop\Models\Warehouse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * A shop with an admin user, a category, a unit, a default warehouse and a
 * cash account, for the mobile API tests.
 */
trait BuildsMobileApiShop
{
    protected Shop $shop;

    protected User $user;

    protected Role $adminRole;

    protected Category $category;

    protected Unit $piece;

    protected Warehouse $warehouse;

    protected Account $cashAccount;

    protected function buildMobileApiShop(): void
    {
        (new SubscriptionifySeeder)->run();

        foreach (Permissions::all() as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $this->adminRole->syncPermissions(Permission::where('guard_name', 'web')->get());

        $this->shop = $this->createShop('Mobile Shop');

        $this->user = User::create([
            'name' => 'Mobile Admin',
            'username' => 'mobileadmin',
            'email' => 'admin@mobile.test',
            'phone' => '01711000000',
            'email_verified_at' => now(),
            'password' => 'secret-password',
            'pin' => '1234',
            'shop_id' => $this->shop->id,
        ]);
        $this->user->syncRoles([$this->adminRole]);

        $this->category = Category::create(['shop_id' => $this->shop->id, 'name' => 'Grocery', 'status' => 'active']);
        $this->piece = Unit::create(['shop_id' => $this->shop->id, 'name' => 'Piece', 'short_code' => 'pcs']);
        $this->warehouse = $this->createWarehouse($this->shop);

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

    protected function createShop(string $name): Shop
    {
        $shop = Shop::create(['name' => $name, 'slug' => str($name)->slug()->toString(), 'status' => 'active']);
        $this->subscribeShopToFeatures($shop, Features::keys());

        return $shop;
    }

    protected function createWarehouse(Shop $shop): Warehouse
    {
        $branch = Branch::create(['shop_id' => $shop->id, 'name' => 'Main Branch', 'code' => 'BR-'.$shop->id, 'status' => 'active']);

        return Warehouse::create([
            'shop_id' => $shop->id,
            'branch_id' => $branch->id,
            'name' => 'Main Warehouse',
            'code' => 'WH-'.$shop->id,
            'status' => 'active',
            'is_default' => true,
        ]);
    }

    /**
     * A product of the test shop with stock in its warehouse.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createStockedProduct(array $attributes = [], float $stock = 50): Product
    {
        $product = Product::create([
            'shop_id' => $this->shop->id,
            'category_id' => $this->category->id,
            'name' => 'Rice 5kg',
            'sku' => 'RICE-5',
            'purchase_price' => 500,
            'sale_price' => 600,
            'min_sale_price' => 550,
            'status' => 'active',
            ...$attributes,
        ]);
        $product->units()->attach($this->piece->id, ['is_base' => true, 'conversion_factor' => 1, 'is_smaller_unit' => false]);

        if ($stock > 0) {
            Batch::create([
                'shop_id' => $product->shop_id,
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouse->id,
                'batch_no' => 'B-'.$product->id,
                'quantity' => $stock,
                'unit_cost' => $product->purchase_price,
            ]);
        }

        return $product;
    }

    protected function tokenFor(User $user): string
    {
        return app(ApiTokenManager::class)->issue($user)['token'];
    }

    /**
     * Send the next request with a fresh bearer token. The request guard keeps
     * the user it resolved, so it is forgotten between requests.
     *
     * @return $this
     */
    protected function asApiUser(?User $user = null, ?string $token = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token ?? $this->tokenFor($user ?? $this->user));
    }
}
