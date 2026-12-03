<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Finance\Models\Account;
use Modules\Finance\Models\AccountTransaction;
use Modules\Finance\Services\AccountTransactionService;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Product;
use Modules\Product\Models\StockMovement;
use Modules\Product\Services\ProductPricing;
use Modules\Purchase\Models\Purchase;
use Modules\Purchase\Models\PurchaseItem;
use Modules\Purchase\Models\PurchasePayment;
use Modules\Supplier\Models\Supplier;

/**
 * Records, changes and cancels purchases: received stock goes into batches
 * of the purchase's warehouse, payments are allocated to the purchase and
 * any excess settles the supplier's earlier due. Shared by the web screens
 * and the mobile API.
 */
class PurchaseService
{
    public function __construct(
        protected AccountTransactionService $accountTransactionService
    ) {}

    /**
     * Record a purchase from validated purchase data (see StorePurchaseRequest).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Purchase
    {
        $items = $data['items'];

        $purchase = null;
        DB::transaction(function () use ($data, $items, &$purchase) {
            $supplierId = $this->resolveSupplierId($data);
            $supplier = $supplierId
                ? Supplier::where('id', $supplierId)->lockForUpdate()->first()
                : null;

            [$subtotal, $discount, $deliveryCharge, $total] = $this->calculateBaseTotals($items, $data);

            $supplierPreviousDue = 0.0;
            if ($supplier) {
                $supplierPreviousDue = round(
                    (float) $supplier->opening_due +
                    (float) $supplier->purchases()->where('due_amount', '>', 0)->sum('due_amount'),
                    2
                );
            }

            $submittedPayments = $data['payments'] ?? [];
            $totalSubmittedPaid = round(collect($submittedPayments)->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2);
            $maxPayable = round($total + $supplierPreviousDue, 2);

            if ($supplier && round($totalSubmittedPaid - $maxPayable, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ মোট প্রদেয় টাকার চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($maxPayable, 2).') / Payment amount cannot exceed total payable amount.',
                ]);
            }

            if (! $supplier && round($totalSubmittedPaid - $total, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ ক্রয়ের মোট মূল্যের চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($total, 2).') / Payment amount cannot exceed purchase total.',
                ]);
            }

            if (! $supplier && $total > 0 && round($total - $totalSubmittedPaid, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'সরবরাহকারী নির্বাচন ছাড়া বাকি ক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা সরবরাহকারী নির্বাচন করুন। / Purchases with due cannot be created without a supplier. Full payment is required or select a supplier.',
                    'payments' => 'সরবরাহকারী নির্বাচন ছাড়া বাকি ক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা সরবরাহকারী নির্বাচন করুন। / Purchases with due cannot be created without a supplier. Full payment is required or select a supplier.',
                ]);
            }

            $purchasePaid = min($totalSubmittedPaid, $total);
            $purchaseDue = round(max($total - $purchasePaid, 0), 2);
            $purchaseStatus = $purchaseDue <= 0 ? 'paid' : ($purchasePaid <= 0 ? 'due' : 'partial');

            $purchase = Purchase::create([
                'supplier_id' => $supplierId,
                'warehouse_id' => $data['warehouse_id'],
                'purchase_date' => $data['purchase_date'],
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $deliveryCharge,
                'transportation_cost' => (float) ($data['transportation_cost'] ?? 0),
                'adjustment_cost' => (float) ($data['adjustment_cost'] ?? 0),
                'total' => $total,
                'paid_amount' => $purchasePaid,
                'due_amount' => $purchaseDue,
                'payment_status' => $purchaseStatus,
                'note' => $data['note'] ?? null,
                'employee_name' => $data['employee_name'] ?? null,
                'employee_phone' => $data['employee_phone'] ?? null,
                'do_number' => $data['do_number'] ?? null,
                'do_date' => $data['do_date'] ?? null,
                'vehicle_number' => $data['vehicle_number'] ?? null,
                'delivery_person_name' => $data['delivery_person_name'] ?? null,
            ]);

            $purchase->update([
                'invoice_no' => $data['invoice_no'] ?? 'PU-'.str_pad((string) $purchase->id, 4, '0', STR_PAD_LEFT),
            ]);

            $this->applyItems($purchase, $items);
            $this->applyPaymentsAndPreviousDue($purchase, $supplier, $submittedPayments, $total, $purchasePaid);
        });

        return $purchase;
    }

    /**
     * Replace a purchase's lines, totals and payments from validated purchase data (see UpdatePurchaseRequest).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Purchase $purchase, array $data): void
    {
        $items = $data['items'];

        DB::transaction(function () use ($data, $items, $purchase) {
            // 1. Rollback old stock & receipt items & old items
            $this->revertItems($purchase);

            // 2. Rollback old payments (triggers PurchasePaymentAccountObserver to refund account balances)
            foreach ($purchase->payments()->get() as $payment) {
                $payment->delete();
            }

            $supplierId = $this->resolveSupplierId($data);
            $supplier = $supplierId
                ? Supplier::where('id', $supplierId)->lockForUpdate()->first()
                : null;

            [$subtotal, $discount, $deliveryCharge, $total] = $this->calculateBaseTotals($items, $data);

            $supplierPreviousDue = 0.0;
            if ($supplier) {
                $supplierPreviousDue = round(
                    (float) $supplier->opening_due +
                    (float) $supplier->purchases()->where('id', '!=', $purchase->id)->where('due_amount', '>', 0)->sum('due_amount'),
                    2
                );
            }

            $submittedPayments = $data['payments'] ?? [];
            $totalSubmittedPaid = round(collect($submittedPayments)->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2);
            $maxPayable = round($total + $supplierPreviousDue, 2);

            if ($supplier && round($totalSubmittedPaid - $maxPayable, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ মোট প্রদেয় টাকার চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($maxPayable, 2).') / Payment amount cannot exceed total payable amount.',
                ]);
            }

            if (! $supplier && round($totalSubmittedPaid - $total, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ ক্রয়ের মোট মূল্যের চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($total, 2).') / Payment amount cannot exceed purchase total.',
                ]);
            }

            if (! $supplier && $total > 0 && round($total - $totalSubmittedPaid, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'সরবরাহকারী নির্বাচন ছাড়া বাকি ক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা সরবরাহকারী নির্বাচন করুন। / Purchases with due cannot be created without a supplier. Full payment is required or select a supplier.',
                    'payments' => 'সরবরাহকারী নির্বাচন ছাড়া বাকি ক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা সরবরাহকারী নির্বাচন করুন। / Purchases with due cannot be created without a supplier. Full payment is required or select a supplier.',
                ]);
            }

            $purchasePaid = min($totalSubmittedPaid, $total);
            $purchaseDue = round(max($total - $purchasePaid, 0), 2);
            $purchaseStatus = $purchaseDue <= 0 ? 'paid' : ($purchasePaid <= 0 ? 'due' : 'partial');

            // 4. Update purchase record (PurchaseCashObserver::saved updates CashTransaction and supplier due adjusts dynamically)
            $purchase->update([
                'supplier_id' => $supplierId,
                'warehouse_id' => $data['warehouse_id'],
                'purchase_date' => $data['purchase_date'],
                'invoice_no' => $data['invoice_no'] ?? $purchase->invoice_no,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $deliveryCharge,
                'transportation_cost' => (float) ($data['transportation_cost'] ?? 0),
                'adjustment_cost' => (float) ($data['adjustment_cost'] ?? 0),
                'total' => $total,
                'paid_amount' => $purchasePaid,
                'due_amount' => $purchaseDue,
                'payment_status' => $purchaseStatus,
                'note' => $data['note'] ?? null,
                'employee_name' => $data['employee_name'] ?? null,
                'employee_phone' => $data['employee_phone'] ?? null,
                'do_number' => $data['do_number'] ?? null,
                'do_date' => $data['do_date'] ?? null,
                'vehicle_number' => $data['vehicle_number'] ?? null,
                'delivery_person_name' => $data['delivery_person_name'] ?? null,
            ]);

            // 5. Apply new items (adds new stock, creates receipt items, logs stock movements)
            $this->applyItems($purchase, $items);

            $this->revertExcessPreviousDuePayments($purchase);

            // 6. Apply new payments and allocate any excess to supplier's previous due
            $this->applyPaymentsAndPreviousDue($purchase, $supplier, $submittedPayments, $total, $purchasePaid);
        });
    }

    /**
     * Cancel a purchase: its received stock and payments are rolled back.
     */
    public function delete(Purchase $purchase): void
    {
        DB::transaction(function () use ($purchase) {
            $this->revertItems($purchase);

            $this->revertExcessPreviousDuePayments($purchase);

            foreach ($purchase->payments as $payment) {
                $payment->delete();
            }

            if ($purchase->deliveryReceipt) {
                $purchase->deliveryReceipt()->update(['purchase_id' => null]);
            }

            $purchase->delete();
        });
    }

    /**
     * Revert any payments on earlier purchases or supplier opening due reductions
     * that were settled from this purchase's payment drawer.
     */
    private function revertExcessPreviousDuePayments(Purchase $purchase): void
    {
        $linkedPayments = PurchasePayment::where('note', 'like', "%(ক্রয় ইনভয়েস: {$purchase->invoice_no} থেকে সমন্বয়কৃত)%")->get();
        foreach ($linkedPayments as $lp) {
            $prevPurchase = $lp->purchase;
            if ($prevPurchase) {
                $newPaid = round(max((float) $prevPurchase->paid_amount - (float) $lp->amount, 0), 2);
                $newDue = round(min((float) $prevPurchase->due_amount + (float) $lp->amount, (float) $prevPurchase->total), 2);
                $prevPurchase->update([
                    'paid_amount' => $newPaid,
                    'due_amount' => $newDue,
                    'payment_status' => $newDue <= 0 ? 'paid' : ($newPaid <= 0 ? 'due' : 'partial'),
                ]);
            }
            $lp->delete();
        }

        $linkedOpeningTxs = AccountTransaction::where('source', 'purchase')
            ->where('note', 'like', "%(ক্রয় ইনভয়েস: {$purchase->invoice_no} থেকে সমন্বয়কৃত)%")
            ->get();
        foreach ($linkedOpeningTxs as $tx) {
            if ($tx->sourceable instanceof Supplier) {
                $tx->sourceable->increment('opening_due', (float) $tx->amount);
            }
            $tx->delete();
        }
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function calculateBaseTotals(array $items, array $data): array
    {
        $subtotal = round((float) collect($items)->sum(fn ($item) => (float) $item['quantity'] * (float) $item['purchase_price']), 2);
        $discount = round((float) ($data['discount'] ?? 0), 2);
        $deliveryCharge = round((float) ($data['delivery_charge'] ?? 0), 2);
        $transportationCost = round((float) ($data['transportation_cost'] ?? 0), 2);
        $adjustmentCost = round((float) ($data['adjustment_cost'] ?? 0), 2);
        $total = round(max($subtotal - $discount + $deliveryCharge + $transportationCost + $adjustmentCost, 0), 2);

        return [$subtotal, $discount, $deliveryCharge, $total];
    }

    /**
     * @param  array<int, array{account_id?: ?int, method: string, amount: float}>  $submittedPayments
     */
    private function applyPaymentsAndPreviousDue(
        Purchase $purchase,
        ?Supplier $supplier,
        array $submittedPayments,
        float $purchaseTotal,
        float $purchasePaid
    ): void {
        $pools = [];
        foreach ($submittedPayments as $payment) {
            $amt = round((float) ($payment['amount'] ?? 0), 2);
            if ($amt <= 0) {
                continue;
            }
            $pools[] = [
                'account_id' => ! empty($payment['account_id']) ? (int) $payment['account_id'] : null,
                'method' => $payment['method'] ?? 'cash',
                'amount' => $amt,
                'remaining' => $amt,
            ];
        }

        // 1. Allocate up to $purchasePaid to this purchase
        $neededForPurchase = $purchasePaid;
        foreach ($pools as &$pool) {
            if ($neededForPurchase <= 0) {
                break;
            }
            if ($pool['remaining'] <= 0) {
                continue;
            }

            $take = min($neededForPurchase, $pool['remaining']);
            $pool['remaining'] = round($pool['remaining'] - $take, 2);
            $neededForPurchase = round($neededForPurchase - $take, 2);

            $purchase->payments()->create([
                'account_id' => $pool['account_id'],
                'method' => $pool['method'],
                'amount' => $take,
                'payment_date' => $purchase->purchase_date ?? now()->toDateString(),
            ]);
        }
        unset($pool);

        // 2. If there is excess payment and a supplier exists, allocate FIFO across opening_due and previous purchases
        $totalSubmitted = round(collect($submittedPayments)->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2);
        $excessForPreviousDue = round(max($totalSubmitted - $purchaseTotal, 0), 2);

        if ($excessForPreviousDue > 0 && $supplier) {
            $allocations = [];
            $remainingToAllocate = $excessForPreviousDue;

            // (a) First, opening due
            if ((float) $supplier->opening_due > 0 && $remainingToAllocate > 0) {
                $deductOpening = min($remainingToAllocate, (float) $supplier->opening_due);
                $allocations[] = [
                    'type' => 'opening',
                    'needed' => $deductOpening,
                ];
                $remainingToAllocate = round($remainingToAllocate - $deductOpening, 2);
            }

            // (b) Second, earlier purchases with remaining due
            if ($remainingToAllocate > 0) {
                $previousPurchases = $supplier->purchases()
                    ->where('purchases.id', '!=', $purchase->id)
                    ->where('due_amount', '>', 0)
                    ->orderBy('purchase_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                foreach ($previousPurchases as $prevPurchase) {
                    if ($remainingToAllocate <= 0) {
                        break;
                    }

                    $pay = min($remainingToAllocate, (float) $prevPurchase->due_amount);
                    $allocations[] = [
                        'type' => 'purchase',
                        'model' => $prevPurchase,
                        'needed' => $pay,
                    ];
                    $remainingToAllocate = round($remainingToAllocate - $pay, 2);
                }
            }

            // (c) Apply allocations from the remaining amounts in $pools
            foreach ($allocations as $item) {
                $needed = $item['needed'];

                foreach ($pools as &$pool) {
                    if ($needed <= 0) {
                        break;
                    }
                    if ($pool['remaining'] <= 0) {
                        continue;
                    }

                    $payPortion = min($needed, $pool['remaining']);
                    $pool['remaining'] = round($pool['remaining'] - $payPortion, 2);
                    $needed = round($needed - $payPortion, 2);

                    $account = $pool['account_id']
                        ? Account::withoutGlobalScopes()->find($pool['account_id'])
                        : $this->accountTransactionService->getDefaultAccount($purchase->shop_id);

                    if ($item['type'] === 'opening') {
                        $supplier->opening_due = round(max((float) $supplier->opening_due - $payPortion, 0), 2);
                        $supplier->save();

                        if ($account) {
                            $this->accountTransactionService->recordTransaction(
                                account: $account,
                                type: 'out',
                                amount: $payPortion,
                                source: 'purchase',
                                sourceable: $supplier,
                                note: 'সরবরাহকারী প্রারম্ভিক বাকি পরিশোধ: '.$supplier->name.' (ক্রয় ইনভয়েস: '.$purchase->invoice_no.' থেকে সমন্বয়কৃত)',
                                occurredAt: $purchase->purchase_date ? $purchase->purchase_date->format('Y-m-d').' '.now()->format('H:i:s') : now(),
                                userId: Auth::id()
                            );
                        }
                    } elseif ($item['type'] === 'purchase') {
                        /** @var Purchase $prevPurchase */
                        $prevPurchase = $item['model'];
                        $prevPurchase->payments()->create([
                            'account_id' => $pool['account_id'],
                            'method' => $pool['method'],
                            'amount' => $payPortion,
                            'payment_date' => $purchase->purchase_date ?? now()->toDateString(),
                            'note' => 'বাকি পরিশোধ - বিল: '.$prevPurchase->invoice_no.' (ক্রয় ইনভয়েস: '.$purchase->invoice_no.' থেকে সমন্বয়কৃত)',
                        ]);

                        $newPaid = round((float) $prevPurchase->paid_amount + $payPortion, 2);
                        $newDue = round(max((float) $prevPurchase->due_amount - $payPortion, 0), 2);
                        $prevPurchase->update([
                            'paid_amount' => $newPaid,
                            'due_amount' => $newDue,
                            'payment_status' => $newDue <= 0 ? 'paid' : 'partial',
                        ]);
                    }
                }
                unset($pool);
            }
        }
    }

    /**
     * Resolve the supplier for this purchase: use the picked supplier_id if present,
     * otherwise look up (or quick-create) a supplier from the free-text name/phone
     * entered in the confirm-payment drawer.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveSupplierId(array $data): ?int
    {
        if (! empty($data['supplier_id'])) {
            return (int) $data['supplier_id'];
        }

        $phone = trim((string) ($data['supplier_phone'] ?? ''));
        $name = trim((string) ($data['supplier_name'] ?? ''));

        if ($phone === '' && $name === '') {
            return null;
        }

        $attributes = $phone !== '' ? ['phone' => $phone] : ['name' => $name, 'phone' => null];

        $supplier = Supplier::firstOrCreate($attributes, [
            'name' => $name !== '' ? $name : $phone,
            'address' => $data['supplier_address'] ?? null,
            'status' => 'active',
        ]);

        return $supplier->id;
    }

    /**
     * @param  array<int, array{account_id?: ?int, method: string, amount: float}>  $payments
     */
    private function applyPayments(Purchase $purchase, array $payments): void
    {
        foreach ($payments as $payment) {
            $purchase->payments()->create([
                'account_id' => $payment['account_id'] ?? null,
                'method' => $payment['method'] ?? 'cash',
                'amount' => $payment['amount'],
            ]);
        }
    }

    private function applyItems(Purchase $purchase, array $items): void
    {
        foreach ($items as $item) {
            $batchNo = trim((string) ($item['batch_no'] ?? ''));
            if ($batchNo === '') {
                $batchNo = 'BT-'.now()->format('ymd').'-'.$item['product_id'].'-'.random_int(100, 999);
            }

            if (! empty($item['barcode'])) {
                app(ProductPricing::class)->assignBarcode((int) $item['product_id'], $item['barcode']);
            }

            // Buying a product at a shop means the shop sells it.
            Product::find($item['product_id'])?->listInShop($purchase->shop_id);

            $conversionFactor = $this->unitConversionFactor((int) $item['product_id'], $item['unit_id'] ?? null);
            $qty = (float) $item['quantity'];
            $receivedQtyInput = isset($item['received_qty']) ? (float) $item['received_qty'] : $qty;
            $purchasePrice = (float) $item['purchase_price'];
            $itemTotal = (float) ($item['total'] ?? ($qty * $purchasePrice));

            $baseQuantity = $qty * $conversionFactor;
            $baseReceivedQuantity = $receivedQtyInput * $conversionFactor;
            $basePurchasePrice = $conversionFactor > 0 ? $purchasePrice / $conversionFactor : $purchasePrice;
            $baseSalePrice = ! empty($item['sale_price'])
                ? ($conversionFactor > 0 ? (float) $item['sale_price'] / $conversionFactor : (float) $item['sale_price'])
                : null;

            $productUpdate = ['purchase_price' => $basePurchasePrice];
            if ($baseSalePrice !== null) {
                $productUpdate['sale_price'] = $baseSalePrice;
            }
            app(ProductPricing::class)->setCompanyValues((int) $item['product_id'], $productUpdate);

            $batch = Batch::where('product_id', $item['product_id'])
                ->where('batch_no', $batchNo)
                ->where('warehouse_id', $purchase->warehouse_id)
                ->lockForUpdate()
                ->first();

            $before = $batch ? (float) $batch->quantity : 0.0;

            if ($batch) {
                $batch->absorbCost($baseReceivedQuantity, $basePurchasePrice);
                $batch->quantity += $baseReceivedQuantity;
                if (! empty($item['mfg_date'])) {
                    $batch->mfg_date = $item['mfg_date'];
                }
                if (! empty($item['expiry_date'])) {
                    $batch->expiry_date = $item['expiry_date'];
                }
                $batch->save();
            } else {
                $batch = Batch::create([
                    'shop_id' => $purchase->shop_id,
                    'product_id' => $item['product_id'],
                    'warehouse_id' => $purchase->warehouse_id,
                    'batch_no' => $batchNo,
                    'quantity' => $baseReceivedQuantity,
                    'unit_cost' => $basePurchasePrice,
                    'mfg_date' => $item['mfg_date'] ?? null,
                    'expiry_date' => $item['expiry_date'] ?? null,
                ]);
            }

            $purchaseItem = $purchase->items()->create([
                'product_id' => $item['product_id'],
                'unit_id' => $item['unit_id'] ?? null,
                'batch_id' => $batch->id,
                'batch_no' => $batchNo,
                'mfg_date' => $item['mfg_date'] ?? null,
                'expiry_date' => $item['expiry_date'] ?? null,
                'quantity' => $qty,
                'received_quantity' => $receivedQtyInput,
                'purchase_price' => $purchasePrice,
                'total' => $itemTotal,
            ]);

            $purchase->receiptItems()->create([
                'shop_id' => $purchase->shop_id,
                'purchase_item_id' => $purchaseItem->id,
                'product_id' => $item['product_id'],
                'batch_id' => $batch->id,
                'received_quantity' => $receivedQtyInput,
                'do_number' => $purchase->do_number,
                'do_date' => $purchase->do_date,
                'vehicle_number' => $purchase->vehicle_number,
                'delivery_person_name' => $purchase->delivery_person_name,
                'received_by' => Auth::id(),
            ]);

            if ($baseReceivedQuantity > 0) {
                StockMovement::create([
                    'shop_id' => $purchase->shop_id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $batch->id,
                    'type' => 'purchase',
                    'quantity_change' => $baseReceivedQuantity,
                    'quantity_before' => $before,
                    'quantity_after' => (float) $batch->quantity,
                    'reference_type' => Purchase::class,
                    'reference_id' => $purchase->id,
                    'created_by' => Auth::id(),
                ]);
            }
        }
    }

    /**
     * How many base units one unit of the item's chosen unit converts to (e.g. a
     * "Carton" unit with conversion_factor 12 means 1 Carton = 12 base Pieces).
     * Falls back to 1 (i.e. treat the entered quantity/prices as already in the
     * base unit) when no unit was chosen or it isn't actually linked to the product.
     */
    public function unitConversionFactor(int $productId, ?int $unitId): float
    {
        if (! $unitId) {
            return 1.0;
        }

        $product = Product::with('units')->find($productId);
        $unit = $product?->units->firstWhere('id', $unitId);
        $factor = $unit ? (float) $unit->pivot->conversion_factor : 0.0;

        if ($factor <= 0) {
            return 1.0;
        }

        // is_smaller_unit means the stored factor is "X of this unit = 1 base
        // unit" (e.g. Litre when the base unit is a Drum: 1 Drum = 204 Litres),
        // the inverse of the default "1 of this unit = X base units" (e.g. a
        // Carton holding 12 base Pieces).
        return $unit->pivot->is_smaller_unit ? 1 / $factor : $factor;
    }

    private function revertItems(Purchase $purchase): void
    {
        foreach ($purchase->items as $item) {
            $receivedQty = (float) ($item->received_quantity ?? $item->quantity);
            $conversionFactor = $item->unitConversionFactor();
            $baseReceivedQty = $receivedQty * $conversionFactor;

            if ($item->batch_id && $baseReceivedQty > 0) {
                $batch = Batch::where('id', $item->batch_id)->lockForUpdate()->first();
                if ($batch) {
                    $before = (float) $batch->quantity;
                    $reverted = min($baseReceivedQty, $before);
                    $batch->quantity = max($batch->quantity - $reverted, 0);
                    $batch->save();

                    StockMovement::create([
                        'shop_id' => $purchase->shop_id,
                        'product_id' => $item->product_id,
                        'batch_id' => $batch->id,
                        'type' => 'purchase_reversal',
                        'quantity_change' => -$reverted,
                        'quantity_before' => $before,
                        'quantity_after' => (float) $batch->quantity,
                        'reference_type' => Purchase::class,
                        'reference_id' => $purchase->id,
                        'note' => "Purchase #{$purchase->invoice_no} deleted (Stock rolled back)",
                        'created_by' => Auth::id(),
                    ]);
                }
            }

            $previousItem = PurchaseItem::where('product_id', $item->product_id)
                ->where('purchase_id', '!=', $purchase->id)
                ->whereHas('purchase', fn ($q) => $q->whereNull('deleted_at'))
                ->latest('id')
                ->first();

            if ($previousItem) {
                $prevFactor = $previousItem->unitConversionFactor();
                $prevBasePrice = $prevFactor > 0 ? (float) $previousItem->purchase_price / $prevFactor : (float) $previousItem->purchase_price;
                app(ProductPricing::class)->setCompanyValues((int) $item->product_id, [
                    'purchase_price' => $prevBasePrice,
                ]);
            }
        }

        $purchase->receiptItems()->delete();
        $purchase->items()->delete();
    }
}
