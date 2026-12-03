<?php

namespace Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Sales\Models\Sale;
use Modules\Sales\Models\SaleItem;
use Modules\Sales\Models\SalePayment;

/**
 * A sale invoice; its lines and payments when loaded.
 *
 * @mixin Sale
 */
class SaleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_no' => $this->invoice_no,
            'sale_date' => $this->sale_date?->toDateString(),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer?->only(['id', 'name', 'phone'])),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse?->only(['id', 'name'])),
            'subtotal' => (float) $this->subtotal,
            'product_discount' => (float) $this->product_discount,
            'discount' => (float) $this->discount,
            'loyalty_discount' => (float) $this->loyalty_discount,
            'tax' => (float) $this->tax,
            'delivery_charge' => (float) $this->delivery_charge,
            'adjustment' => (float) $this->adjustment,
            'total' => (float) $this->total,
            'paid_amount' => (float) $this->paid_amount,
            'due_amount' => (float) $this->due_amount,
            'received_amount' => (float) $this->received_amount,
            'change_amount' => (float) $this->change_amount,
            'payment_status' => $this->payment_status,
            'note' => $this->note,
            'invoice_url' => $this->public_url,
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (SaleItem $item) => [
                'id' => $item->id,
                'product' => $item->product?->only(['id', 'name', 'sku']),
                'unit' => $item->unit?->only(['id', 'name', 'short_code']),
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'total' => (float) $item->total,
            ])->values()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn (SalePayment $payment) => [
                'id' => $payment->id,
                'method' => $payment->method,
                'account' => $payment->account?->only(['id', 'name']),
                'amount' => (float) $payment->amount,
                'payment_date' => $payment->payment_date?->toDateString(),
            ])->values()),
        ];
    }
}
