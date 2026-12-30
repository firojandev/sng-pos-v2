<?php

namespace Modules\Auth\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Shop\Models\Shop;

/**
 * The signed-in user, their active shop, the shops they can switch to and
 * what they may do in the active shop (so the app can hide what they can't).
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Abilities the app checks, by area and action: [feature, permission].
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    private const ABILITIES = [
        'products' => ['view' => ['products', 'products.view'], 'create' => ['products', 'products.create']],
        'stock' => ['adjust' => ['stock', 'stock.adjust']],
        'sales' => ['view' => ['sales', 'sales.view'], 'create' => ['sales', 'sales.create']],
        'purchase' => ['view' => ['purchase', 'purchase.view'], 'create' => ['purchase', 'purchase.create']],
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $shop = $this->shop?->status === 'active' ? $this->shop : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_url' => $this->avatar_url,
            'shop' => $shop ? $this->shopData($shop) : null,
            'shops' => $this->activeShops()->orderBy('shops.name')->get()->map(fn (Shop $activeShop) => $this->shopData($activeShop))->values(),
            'abilities' => $this->abilities($shop),
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    private function shopData(Shop $shop): array
    {
        return ['id' => $shop->id, 'name' => $shop->name];
    }

    /**
     * What the user may do in the shop, e.g. `sales.create`; nothing without a shop.
     *
     * @return array<string, array<string, bool>>
     */
    private function abilities(?Shop $shop): array
    {
        if ($shop) {
            setPermissionsTeamId($shop->id);
            $this->resource->unsetRelation('roles')->unsetRelation('permissions');
        }

        $abilities = [];
        foreach (self::ABILITIES as $area => $actions) {
            foreach ($actions as $action => [$feature, $permission]) {
                $abilities[$area][$action] = $shop !== null && $shop->hasFeature($feature) && $this->resource->can($permission);
            }
        }

        $abilities['dashboard']['sales'] = $shop !== null
            && ($this->resource->isShopAdmin($shop) || $this->resource->can('dashboard.stat-sales'));

        return $abilities;
    }
}
