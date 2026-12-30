<?php

namespace Modules\Product\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Product\Http\Requests\Api\V1\QuickStoreProductRequest;
use Modules\Product\Http\Requests\Api\V1\StoreProductRequest;
use Modules\Product\Http\Resources\ProductResource;
use Modules\Product\Models\Product;
use Modules\Product\Services\ProductService;
use Modules\Product\Services\StockService;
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

    public function __construct(private ProductService $productService, private StockService $stockService) {}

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

        return $this->createdResponse($product);
    }

    /**
     * The product with exactly the scanned barcode, so the app can tell a
     * known product from a new one.
     */
    public function byBarcode(Request $request): ProductResource|JsonResponse
    {
        $barcode = $request->validate(['barcode' => ['required', 'string', 'max:255']])['barcode'];

        $product = $this->productsQuery()->where('products.barcode', $barcode)->first();

        if (! $product) {
            return response()->json([
                'message' => 'এই বারকোডের কোনো পণ্য নেই। / No product has this barcode.',
                'code' => 'barcode_not_found',
            ], 404);
        }

        return new ProductResource($product);
    }

    /**
     * Add a product from a scanned barcode, with its opening stock if given.
     */
    public function quickStore(QuickStoreProductRequest $request): JsonResponse
    {
        if ($request->addsStock() && ! $this->mayAddStock($request->user())) {
            return response()->json([
                'message' => 'আপনার স্টক যোগ করার অনুমতি নেই। / You are not allowed to add stock.',
                'code' => 'stock_forbidden',
            ], 403);
        }

        if ($message = PlanLimits::check($request->user()->shop_id, 'max_products', Product::count())) {
            return response()->json(['message' => $message, 'code' => 'plan_limit_reached'], 403);
        }

        try {
            $product = DB::transaction(function () use ($request) {
                $product = $this->productService->create(
                    [
                        ...$request->safe()->except(['unit_id', 'stock']),
                        'has_barcode' => true,
                        'status' => 'active',
                        'alert_qty' => Product::DEFAULT_ALERT_QTY,
                    ],
                    [['unit_id' => $request->validated('unit_id'), 'is_base' => true, 'conversion_factor' => 1]],
                );

                if ($request->addsStock()) {
                    $this->stockService->addOpeningStock($product, (float) $request->validated('stock'));
                }

                return $product;
            });
        } catch (UniqueConstraintViolationException) {
            // The same barcode was saved by another request at the same moment.
            throw ValidationException::withMessages(['barcode' => $request->messages()['barcode.unique']]);
        }

        return $this->createdResponse($product);
    }

    private function mayAddStock(User $user): bool
    {
        return $user->shop->hasFeature('stock') && $user->can('stock.adjust');
    }

    private function createdResponse(Product $product): JsonResponse
    {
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
