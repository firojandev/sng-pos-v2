<?php

namespace Modules\Product\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Modules\Product\DataTables\ProductsDataTable;
use Modules\Product\Http\Requests\StoreProductRequest;
use Modules\Product\Http\Requests\UpdateProductRequest;
use Modules\Product\Models\Brand;
use Modules\Product\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\SubCategory;
use Modules\Product\Models\Unit;
use Modules\Product\Services\ProductService;
use Modules\Purchase\Models\Purchase;
use Modules\Sales\Models\Sale;
use Modules\Shop\Support\PlanLimits;

class ProductController extends Controller
{
    public function __construct(
        protected ProductService $productService
    ) {}

    public function index(ProductsDataTable $dataTable): mixed
    {
        $categories = Category::parents()->orderBy('name')->get();
        $brands = Brand::orderBy('name')->get();

        return $dataTable->render('product::products.index', compact('categories', 'brands'));
    }

    public function show(Product $product): View
    {
        $product->load(['category', 'units']);

        return view('product::products.show', compact('product'));
    }

    public function create(): View
    {
        return view('product::products.create', [
            'product' => new Product,
            ...$this->formOptions(),
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        $shopId = auth()->user()->shop_id;

        if ($message = PlanLimits::check($shopId, 'max_products', Product::count())) {
            return redirect()->route('products.index')->with('status', $message);
        }

        $this->productService->create(
            $request->safe()->except(['image', 'units']),
            $request->validated('units'),
            $request->file('image'),
        );

        return redirect()->route('products.index')->with('status', 'পণ্য সফলভাবে যোগ করা হয়েছে');
    }

    public function edit(Product $product): View
    {
        $this->ensureCompanyCanEdit($product);

        $product->load('units');

        return view('product::products.edit', [
            'product' => $product,
            ...$this->formOptions($product),
        ]);
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        $this->ensureCompanyCanEdit($product);

        $data = $request->safe()->except(['image', 'units']);
        $data['is_vat'] = $request->boolean('is_vat');
        $data['has_warranty'] = $request->boolean('has_warranty');
        $data['has_expiry'] = $request->boolean('has_expiry');
        $data['is_wholesale'] = $request->boolean('is_wholesale');
        $data['has_discount'] = $request->boolean('has_discount');
        $data['has_barcode'] = $request->boolean('has_barcode');

        if ($request->hasFile('image')) {
            if ($product->image_url) {
                Storage::disk('public')->delete(str_replace('/storage/', '', $product->image_url));
            }

            $data['image_url'] = Storage::disk('public')->url(
                $request->file('image')->store('products', 'public')
            );
        }

        DB::transaction(function () use ($product, $data, $request) {
            $product->update($data);
            $product->units()->sync($this->productService->unitsPivotData($request->validated('units')));
        });

        return redirect()->route('products.index')->with('status', 'পণ্য হালনাগাদ করা হয়েছে');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->ensureCompanyCanEdit($product);

        if ($product->image_url) {
            Storage::disk('public')->delete(str_replace('/storage/', '', $product->image_url));
        }

        $product->delete();

        return redirect()->route('products.index')->with('status', 'পণ্য মুছে ফেলা হয়েছে');
    }

    public function stockHistory(Product $product): View
    {
        $product->loadMissing(['category', 'brand', 'units']);

        $movements = $product->stockMovements()
            ->with(['batch', 'creator'])
            ->latest()
            ->paginate(15);

        $movements->loadMorph('reference', [
            Purchase::class => ['items'],
            Sale::class => ['items'],
        ]);

        $totalStock = (float) $product->batches()->sum('quantity');

        return view('product::products._stock_history_modal', compact('product', 'movements', 'totalStock'));
    }

    /**
     * The edit form always offers the product's current category, even when
     * the shop no longer sells it, so saving doesn't clear it.
     *
     * @return array<string, mixed>
     */
    private function formOptions(?Product $product = null): array
    {
        return [
            'categories' => Category::parents()
                ->when($this->shopCategoryIds(), fn ($query, array $ids) => $query->whereIn('categories.id', array_filter([...$ids, $product?->category_id])))
                ->with('subCategories')
                ->orderBy('name')
                ->get(),
            'brands' => Brand::orderBy('name')->get(),
            'units' => Unit::orderBy('name')->get(),
            'subCategories' => SubCategory::orderBy('name')->get(),
        ];
    }

    /**
     * The categories the current shop sells, when it has chosen (or been
     * given) any: its staff add products only in those.
     *
     * @return list<int>
     */
    private function shopCategoryIds(): array
    {
        return auth()->user()?->shop?->categories()->pluck('categories.id')->all() ?? [];
    }

    /**
     * A shop changes only its own products; shared catalogue products are
     * the Super Admin's (a shop sets its own price for them).
     */
    private function ensureCompanyCanEdit(Product $product): void
    {
        abort_unless(
            $product->isEditableBy(auth()->user()),
            403,
            'শেয়ার্ড ক্যাটালগের পণ্য শুধুমাত্র সুপার এডমিন পরিবর্তন করতে পারেন (Only a Super Admin can change shared catalogue products)।'
        );
    }
}
