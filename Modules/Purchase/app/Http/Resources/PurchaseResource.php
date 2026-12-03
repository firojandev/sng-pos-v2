<?php

namespace Modules\Purchase\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Purchase\Models\Purchase;
use Modules\Purchase\Models\PurchaseItem;
use Modules\Purchase\Models\PurchasePayment;

/**
 * A purchase invoice; its lines and payments when loaded.
 *
 * @mixin Purchase
 */
class PurchaseResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_no' => $this->invoice_no,
            'purchase_date' => $this->purchase_date?->toDateString(),
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier?->only(['id', 'name', 'phone'])),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse?->only(['id', 'name'])),
            'subtotal' => (float) $this->subtotal,
            'discount' => (float) $this->discount,
            'delivery_charge' => (float) $this->delivery_charge,
            'transportation_cost' => (float) $this->transportation_cost,
            'adjustment_cost' => (float) $this->adjustment_cost,
            'total' => (float) $this->total,
            'paid_amount' => (float) $this->paid_amount,
            'due_amount' => (float) $this->due_amount,
            'payment_status' => $this->payment_status,
            'note' => $this->note,
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (PurchaseItem $item) => [
                'id' => $item->id,
                'product' => $item->product?->only(['id', 'name', 'sku']),
                'unit' => $item->unit?->only(['id', 'name', 'short_code']),
                'batch_no' => $item->batch_no,
                'quantity' => (float) $item->quantity,
                'received_quantity' => (float) $item->received_quantity,
                'purchase_price' => (float) $item->purchase_price,
                'total' => (float) $item->total,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn (PurchasePayment $payment) => [
                'id' => $payment->id,
                'method' => $payment->method,
                'account' => $payment->account?->only(['id', 'name']),
                'amount' => (float) $payment->amount,
                'payment_date' => $payment->payment_date?->toDateString(),
            ])->values()),
        ];
    }
}
