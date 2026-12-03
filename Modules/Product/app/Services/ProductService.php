<?php

namespace Modules\Product\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Product\Models\Product;

/**
 * Adds products to the current shop's catalogue. Shared by the web screens
 * and the mobile API.
 */
class ProductService
{
    /**
     * Yes/no product options; a missing option means "no".
     *
     * @var list<string>
     */
    private const FLAGS = ['is_vat', 'has_warranty', 'has_expiry', 'is_wholesale', 'has_discount', 'has_barcode'];

    /**
     * Create a product from validated product data (see StoreProductRequest).
     *
     * @param  array<string, mixed>  $data  product fields, without `image` and `units`
     * @param  list<array{unit_id: int|string, is_base?: mixed, conversion_factor: int|float|string, is_smaller_unit?: mixed}>  $units
     */
    public function create(array $data, array $units, ?UploadedFile $image = null): Product
    {
        foreach (self::FLAGS as $flag) {
            $data[$flag] = filter_var($data[$flag] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        if ($image) {
            $data['image_url'] = Storage::disk('public')->url($image->store('products', 'public'));
        }

        return DB::transaction(function () use ($data, $units) {
            $product = Product::create($data);
            $product->units()->sync($this->unitsPivotData($units));

            return $product;
        });
    }

    /**
     * @param  list<array{unit_id: int|string, is_base?: mixed, conversion_factor: int|float|string, is_smaller_unit?: mixed}>  $units
     * @return array<int|string, array{is_base: bool, conversion_factor: int|float|string, is_smaller_unit: bool}>
     */
    public function unitsPivotData(array $units): array
    {
        return collect($units)->mapWithKeys(fn (array $row) => [
            $row['unit_id'] => [
                'is_base' => (bool) ($row['is_base'] ?? false),
                'conversion_factor' => $row['conversion_factor'],
                'is_smaller_unit' => (bool) ($row['is_smaller_unit'] ?? false),
            ],
        ])->toArray();
    }
}
