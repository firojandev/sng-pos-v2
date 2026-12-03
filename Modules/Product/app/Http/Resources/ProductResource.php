<?php

namespace Modules\Product\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Models\Product;
use Modules\Product\Models\Unit;

/**
 * A product with the current shop's prices and its stock in the shop's
 * warehouses (in the base unit).
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $baseUnit = $this->relationLoaded('units') ? $this->baseUnit() : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'sku' => $this->sku,
            'size' => $this->size,
            'barcode' => $this->barcode,
            'purchase_price' => $this->money($this->purchase_price),
            'min_sale_price' => $this->min_sale_price === null ? null : $this->money($this->min_sale_price),
            'sale_price' => $this->money($this->sale_price),
            'current_stock' => $this->when(array_key_exists('current_stock', $this->resource->getAttributes()), fn () => round((float) $this->current_stock, 6)),
            'status' => $this->status,
            'image_url' => $this->image_url,
            'category' => $this->whenLoaded('category', fn () => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name] : null),
            'unit' => $baseUnit ? $this->unitData($baseUnit) : null,
            'units' => $this->whenLoaded('units', fn () => $this->units->map(fn (Unit $unit) => [
                ...$this->unitData($unit),
                'is_base' => (bool) $unit->pivot->is_base,
                'conversion_factor' => (float) $unit->pivot->conversion_factor,
                'is_smaller_unit' => (bool) $unit->pivot->is_smaller_unit,
            ])->values()),
        ];
    }

    /**
     * @return array{id: int, name: string, short_code: ?string}
     */
    private function unitData(Unit $unit): array
    {
        return ['id' => $unit->id, 'name' => $unit->name, 'short_code' => $unit->short_code];
    }

    private function money(mixed $value): float
    {
        return round((float) $value, 2);
    }
}
