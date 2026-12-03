<?php

namespace Modules\Product\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Product\Http\Requests\Api\V1\StoreProductRequest;
use Modules\Product\Http\Resources\ProductResource;
use Modules\Product\Models\Product;
use Modules\Product\Services\ProductService;
use Modules\Shop\Support\PlanLimits;

class ProductController extends Controller
{
    private const MAX_PER_PAGE = 100;

    /**
     * Sort keys the list accepts (a leading "-" sorts descending).
     *
     * @var array<string, string>
     */
    private const SORTS = [
        'name' => 'products.name',
        'sku' => 'products.sku',
        'stock' => 'current_stock',
        'latest' => 'products.id',
    ];

    public function __construct(private ProductService $productService) {}

    /**
     * The shop's products with prices and current stock. `search` matches the
     * name, SKU code or barcode; `sort` is name, sku, stock or latest
     * (prefix "-" for descending).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $search = trim((string) $request->query('search', ''));
        $sort = (string) $request->query('sort', 'name');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $sortColumn = self::SORTS[ltrim($sort, '-')] ?? self::SORTS['name'];

        $products = $this->productsQuery()
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('products.barcode', 'like', "%{$search}%")
            ))
            ->when($request->integer('category_id'), fn (Builder $query, int $categoryId) => $query->where('products.category_id', $categoryId))
            ->when(in_array($request->query('status'), ['active', 'inactive'], true), fn (Builder $query) => $query->where('products.status', $request->query('status')))
            ->orderBy($sortColumn, $direction)
            ->orderBy('products.id')
            ->paginate(min(max($request->integer('per_page', 20), 1), self::MAX_PER_PAGE))
            ->withQueryString();

        return ProductResource::collection($products);
    }

    public function show(int $product): ProductResource
    {
        return new ProductResource($this->productsQuery()->findOrFail($product));
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        if ($message = PlanLimits::check($request->user()->shop_id, 'max_products', Product::count())) {
            return response()->json(['message' => $message, 'code' => 'plan_limit_reached'], 403);
        }

        $product = $this->productService->create(
            $request->safe()->except(['image', 'units', 'unit_id']),
            $request->validated('units'),
            $request->file('image'),
        );

        return (new ProductResource($this->productsQuery()->findOrFail($product->id)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * @return Builder<Product>
     */
    private function productsQuery(): Builder
    {
        return Product::listedInShop()
            ->with(['category', 'units'])
            ->withSum('batches as current_stock', 'quantity');
    }
}
