<?php

namespace Modules\Core\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Support\PaymentMethods;
use Modules\Customer\Models\Customer;
use Modules\Finance\Models\Account;
use Modules\Product\Models\Category;
use Modules\Product\Models\Unit;
use Modules\Shop\Models\Warehouse;
use Modules\Supplier\Models\Supplier;

/**
 * The choices the mobile app's forms offer: the same lists the web forms
 * show for the current shop.
 */
class LookupController extends Controller
{
    private const SEARCH_LIMIT = 20;

    /**
     * Product categories (with their sub-categories) the shop sells.
     */
    public function categories(Request $request): JsonResponse
    {
        $shopCategoryIds = $request->user()->shop?->categories()->pluck('categories.id')->all() ?? [];

        $categories = Category::parents()
            ->when($shopCategoryIds, fn (Builder $query, array $ids) => $query->whereIn('categories.id', $ids))
            ->with('subCategories')
            ->orderBy('name')
            ->get()
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'sub_categories' => $category->subCategories->map(fn (Category $sub) => ['id' => $sub->id, 'name' => $sub->name])->values(),
            ]);

        return response()->json(['data' => $categories]);
    }

    public function units(): JsonResponse
    {
        $units = Unit::orderBy('name')->get()
            ->map(fn (Unit $unit) => ['id' => $unit->id, 'name' => $unit->name, 'short_code' => $unit->short_code]);

        return response()->json(['data' => $units]);
    }

    /**
     * Active warehouses, the default one first.
     */
    public function warehouses(): JsonResponse
    {
        $warehouses = Warehouse::active()->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn (Warehouse $warehouse) => ['id' => $warehouse->id, 'name' => $warehouse->name, 'is_default' => (bool) $warehouse->is_default]);

        return response()->json(['data' => $warehouses]);
    }

    /**
     * Active cash, bank and mobile banking accounts payments go to, the default one first.
     */
    public function accounts(): JsonResponse
    {
        $accounts = Account::active()->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn (Account $account) => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'account_number' => $account->account_number,
                'is_default' => (bool) $account->is_default,
            ]);

        return response()->json(['data' => $accounts]);
    }

    public function paymentMethods(): JsonResponse
    {
        $methods = collect(PaymentMethods::all())
            ->map(fn (array $label, string $key) => ['key' => $key, 'name' => $label['en'], 'name_bn' => $label['bn']])
            ->values();

        return response()->json(['data' => $methods]);
    }

    /**
     * Active customers matching `search` (name or phone).
     */
    public function customers(Request $request): JsonResponse
    {
        $customers = $this->searchContacts(Customer::query(), (string) $request->query('search', ''))
            ->map(fn (Customer $customer) => $customer->only(['id', 'name', 'phone', 'address']));

        return response()->json(['data' => $customers]);
    }

    /**
     * Active suppliers matching `search` (name or phone).
     */
    public function suppliers(Request $request): JsonResponse
    {
        $suppliers = $this->searchContacts(Supplier::query(), (string) $request->query('search', ''))
            ->map(fn (Supplier $supplier) => $supplier->only(['id', 'name', 'phone', 'address']));

        return response()->json(['data' => $suppliers]);
    }

    /**
     * @template TModel of Customer|Supplier
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function searchContacts(Builder $query, string $search): Collection
    {
        $search = trim($search);

        return $query->where('status', 'active')
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")
            ))
            ->orderBy('name')
            ->limit(self::SEARCH_LIMIT)
            ->get(['id', 'name', 'phone', 'address']);
    }
}
