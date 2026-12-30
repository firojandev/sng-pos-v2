<?php

namespace Modules\Product\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Product;
use Modules\Product\Models\StockAdjustment;
use Modules\Product\Models\StockMovement;
use Modules\Shop\Models\Warehouse;

/**
 * Adds stock to the current shop without a purchase.
 */
class StockService
{
    private const OPENING_STOCK_NOTE = 'Opening stock';

    /**
     * Put a product's opening stock (in its base unit) in a new batch of the
     * shop's default warehouse, recorded as a stock increase.
     */
    public function addOpeningStock(Product $product, float $quantity): Batch
    {
        $warehouse = Warehouse::active()->orderByDesc('is_default')->orderBy('id')->first();

        if (! $warehouse) {
            throw ValidationException::withMessages(['stock' => 'স্টক রাখার জন্য কোনো সক্রিয় গুদাম নেই। / There is no active warehouse to keep the stock in.']);
        }

        return DB::transaction(function () use ($product, $quantity, $warehouse) {
            $batch = Batch::create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'batch_no' => 'BT-'.now()->format('ymd').'-'.$product->id.'-'.random_int(100, 999),
                'quantity' => $quantity,
                'unit_cost' => $product->purchase_price,
            ]);

            $adjustment = StockAdjustment::create([
                'product_id' => $product->id,
                'batch_id' => $batch->id,
                'type' => 'increase',
                'quantity' => $quantity,
                'quantity_before' => 0,
                'quantity_after' => $quantity,
                'reason' => self::OPENING_STOCK_NOTE,
                'created_by' => Auth::id(),
            ]);

            StockMovement::create([
                'product_id' => $product->id,
                'batch_id' => $batch->id,
                'type' => 'adjustment_increase',
                'quantity_change' => $quantity,
                'quantity_before' => 0,
                'quantity_after' => $quantity,
                'reference_type' => StockAdjustment::class,
                'reference_id' => $adjustment->id,
                'note' => self::OPENING_STOCK_NOTE,
                'created_by' => Auth::id(),
            ]);

            return $batch;
        });
    }
}
