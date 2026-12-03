<?php

namespace Modules\Purchase\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Employee\Models\Employee;
use Modules\Finance\Models\Account;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Product;
use Modules\Product\Models\StockMovement;
use Modules\Purchase\DataTables\PurchasesDataTable;
use Modules\Purchase\Http\Requests\ReceivePurchaseRemainingRequest;
use Modules\Purchase\Http\Requests\StorePurchaseRequest;
use Modules\Purchase\Http\Requests\UpdatePurchaseRequest;
use Modules\Purchase\Models\Purchase;
use Modules\Purchase\Models\PurchaseItem;
use Modules\Purchase\Services\PurchaseService;
use Modules\Shop\Models\Warehouse;
use Modules\Supplier\Models\Supplier;

class PurchaseController extends Controller
{
    public function __construct(
        protected PurchaseService $purchaseService
    ) {}

    public function index(Request $request): View
    {
        return $this->create($request);
    }

    public function ledger(PurchasesDataTable $dataTable)
    {
        $query = Purchase::query();

        if ($from = request('from')) {
            $query->whereDate('purchase_date', '>=', $from);
        }

        if ($to = request('to')) {
            $query->whereDate('purchase_date', '<=', $to);
        }

        if ($status = request('status')) {
            if (in_array($status, ['paid', 'partial', 'due'], true)) {
                $query->where('payment_status', $status);
            }
        }

        $supplierId = request('supplier_id') ?: request('supplier');
        if ($supplierId && $supplierId !== 'all') {
            $query->where('supplier_id', $supplierId);
        }

        $totals = $query->selectRaw('
                COALESCE(SUM(total), 0) as total_amount,
                COALESCE(SUM(paid_amount), 0) as total_paid,
                COALESCE(SUM(due_amount), 0) as total_due,
                COUNT(id) as total_count
            ')
            ->first();

        $totalAmount = (float) ($totals->total_amount ?? 0);
        $totalPaid = (float) ($totals->total_paid ?? 0);
        $totalDue = (float) ($totals->total_due ?? 0);
        $totalCount = (int) ($totals->total_count ?? 0);

        $suppliers = Supplier::orderBy('name')->get(['id', 'name', 'phone']);

        return $dataTable->render('purchase::purchase.ledger', compact('totalAmount', 'totalPaid', 'totalDue', 'totalCount', 'suppliers'));
    }

    public function printLedger(Request $request): View
    {
        $from = $request->query('from');
        $to = $request->query('to');
        $status = $request->query('status');
        $supplierId = $request->query('supplier_id') ?: $request->query('supplier');
        $search = trim((string) $request->query('q', ''));

        $query = Purchase::with(['supplier', 'items.product', 'warehouse'])
            ->latest('purchase_date');

        if ($from) {
            $query->whereDate('purchase_date', '>=', $from);
        }
        if ($to) {
            $query->whereDate('purchase_date', '<=', $to);
        }
        if ($status && in_array($status, ['paid', 'partial', 'due'], true)) {
            $query->where('payment_status', $status);
        }
        if ($supplierId && $supplierId !== 'all') {
            $query->where('supplier_id', $supplierId);
        }
        if ($search !== '') {
            $searchClean = ltrim($search, '#');
            $query->where(function ($q) use ($search, $searchClean) {
                $q->where('invoice_no', 'like', "%{$searchClean}%")
                    ->orWhere('do_number', 'like', "%{$search}%")
                    ->orWhere('note', 'like', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    })
                    ->orWhereHas('items', function ($iq) use ($search) {
                        $iq->where('batch_no', 'like', "%{$search}%")
                            ->orWhereHas('product', function ($pq) use ($search) {
                                $pq->where('name', 'like', "%{$search}%")
                                    ->orWhere('sku', 'like', "%{$search}%");
                            });
                    });
            });
        }

        $totals = (clone $query)->reorder()->selectRaw('
            COALESCE(SUM(total), 0) as total_amount,
            COALESCE(SUM(paid_amount), 0) as total_paid,
            COALESCE(SUM(due_amount), 0) as total_due,
            COUNT(id) as total_count
        ')->first();

        $purchases = $query->get();
        $shop = Auth::user()?->shop;
        $selectedSupplier = ($supplierId && $supplierId !== 'all') ? Supplier::find($supplierId) : null;

        return view('purchase::purchase.print-ledger', [
            'purchases' => $purchases,
            'totals' => $totals,
            'shop' => $shop,
            'filters' => [
                'from' => $from,
                'to' => $to,
                'status' => $status,
                'supplier_id' => $supplierId,
                'search' => $search,
            ],
            'selectedSupplier' => $selectedSupplier,
        ]);
    }

    public function show(Purchase $purchase): View
    {
        $purchase->load(['supplier', 'warehouse', 'items.product.units', 'items.unit', 'payments', 'receiptItems.receiver', 'receiptItems.product', 'receiptItems.purchaseItem.unit']);

        return view('purchase::purchase.detail-drawer', compact('purchase'));
    }

    public function receiveModal(Purchase $purchase): View
    {
        $purchase->load(['supplier', 'warehouse', 'items.product.units', 'items.unit', 'receiptItems.receiver']);

        return view('purchase::purchase._receive_modal', compact('purchase'));
    }

    public function receiptHistory(Purchase $purchase): View
    {
        $purchase->load([
            'supplier',
            'warehouse',
            'items.product.units',
            'items.unit',
            'receiptItems.product',
            'receiptItems.purchaseItem.unit',
            'receiptItems.receiver',
        ]);

        return view('purchase::purchase._receipt_history_modal', compact('purchase'));
    }

    public function invoiceModal(Purchase $purchase): View
    {
        $purchase->load(['supplier', 'warehouse', 'items.product.units', 'items.unit', 'payments']);

        return view('purchase::purchase._invoice_modal', compact('purchase'));
    }

    public function printInvoice(Purchase $purchase): View
    {
        $purchase->load(['supplier', 'warehouse', 'items.product.units', 'items.unit', 'payments']);

        return view('purchase::purchase.print-invoice', compact('purchase'));
    }

    public function storeReceive(ReceivePurchaseRemainingRequest $request, Purchase $purchase): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        $inputItems = collect($data['items']);

        $hasReceivedQty = $inputItems->contains(fn ($item) => (float) ($item['received_qty'] ?? 0) > 0);
        if (! $hasReceivedQty) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'কমপক্ষে একটি পণ্যের জন্য গ্রহণের পরিমাণ প্রদান করুন। / Please enter received quantity for at least one item.',
                ], 422);
            }

            return back()->withErrors(['items' => 'কমপক্ষে একটি পণ্যের জন্য গ্রহণের পরিমাণ প্রদান করুন।']);
        }

        $purchase->load(['items.product', 'warehouse']);

        DB::transaction(function () use ($data, $inputItems, $purchase) {
            $doNumber = trim((string) $data['do_number']);
            $doDate = $data['do_date'] ?? now()->toDateString();
            $vehicleNumber = $data['vehicle_number'] ?? null;
            $deliveryPersonName = $data['delivery_person_name'] ?? null;
            $note = $data['note'] ?? null;

            foreach ($inputItems as $input) {
                $enteredQty = (float) ($input['received_qty'] ?? 0);
                if ($enteredQty <= 0) {
                    continue;
                }

                /** @var PurchaseItem|null $purchaseItem */
                $purchaseItem = $purchase->items->firstWhere('id', (int) $input['purchase_item_id']);
                if (! $purchaseItem) {
                    continue;
                }

                $pending = $purchaseItem->pendingQuantity();
                if ($enteredQty > $pending) {
                    throw ValidationException::withMessages([
                        'items' => ["{$purchaseItem->product->name}-এর জন্য গ্রহণের পরিমাণ বাকি পরিমাণের চেয়ে বেশি হতে পারবে না (বাকি: {$pending})।"],
                    ]);
                }

                $batchNo = ! empty($input['batch_no'])
                    ? trim((string) $input['batch_no'])
                    : ($purchaseItem->batch_no ?: 'BT-'.now()->format('ymd').'-'.$purchaseItem->product_id.'-'.random_int(100, 999));

                $conversionFactor = $this->purchaseService->unitConversionFactor((int) $purchaseItem->product_id, $purchaseItem->unit_id);
                $baseEnteredQty = $enteredQty * $conversionFactor;

                $batch = Batch::where('product_id', $purchaseItem->product_id)
                    ->where('batch_no', $batchNo)
                    ->where('warehouse_id', $purchase->warehouse_id)
                    ->lockForUpdate()
                    ->first();

                $before = $batch ? (float) $batch->quantity : 0.0;

                $baseUnitCost = $conversionFactor > 0 ? (float) $purchaseItem->purchase_price / $conversionFactor : (float) $purchaseItem->purchase_price;

                if ($batch) {
                    $batch->absorbCost($baseEnteredQty, $baseUnitCost);
                    $batch->quantity += $baseEnteredQty;
                    if (! empty($input['mfg_date'])) {
                        $batch->mfg_date = $input['mfg_date'];
                    }
                    if (! empty($input['expiry_date'])) {
                        $batch->expiry_date = $input['expiry_date'];
                    }
                    $batch->save();
                } else {
                    $batch = Batch::create([
                        'shop_id' => $purchase->shop_id,
                        'product_id' => $purchaseItem->product_id,
                        'warehouse_id' => $purchase->warehouse_id,
                        'batch_no' => $batchNo,
                        'quantity' => $baseEnteredQty,
                        'unit_cost' => $baseUnitCost,
                        'mfg_date' => $input['mfg_date'] ?? null,
                        'expiry_date' => $input['expiry_date'] ?? null,
                    ]);
                }

                $purchaseItem->received_quantity = (float) $purchaseItem->received_quantity + $enteredQty;
                if (! $purchaseItem->batch_id) {
                    $purchaseItem->batch_id = $batch->id;
                    $purchaseItem->batch_no = $batchNo;
                }
                $purchaseItem->save();

                $purchase->receiptItems()->create([
                    'shop_id' => $purchase->shop_id,
                    'purchase_item_id' => $purchaseItem->id,
                    'product_id' => $purchaseItem->product_id,
                    'batch_id' => $batch->id,
                    'received_quantity' => $enteredQty,
                    'do_number' => $doNumber,
                    'do_date' => $doDate,
                    'vehicle_number' => $vehicleNumber,
                    'delivery_person_name' => $deliveryPersonName,
                    'note' => $note,
                    'received_by' => Auth::id(),
                ]);

                StockMovement::create([
                    'shop_id' => $purchase->shop_id,
                    'product_id' => $purchaseItem->product_id,
                    'batch_id' => $batch->id,
                    'type' => 'purchase',
                    'quantity_change' => $baseEnteredQty,
                    'quantity_before' => $before,
                    'quantity_after' => (float) $batch->quantity,
                    'reference_type' => Purchase::class,
                    'reference_id' => $purchase->id,
                    'note' => "Received remaining items (D.O. #{$doNumber}) for Purchase #{$purchase->invoice_no}",
                    'created_by' => Auth::id(),
                ]);
            }

            if (empty($purchase->do_number)) {
                $purchase->update([
                    'do_number' => $doNumber,
                    'do_date' => $doDate,
                    'vehicle_number' => $vehicleNumber,
                    'delivery_person_name' => $deliveryPersonName,
                ]);
            }
        });

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'পণ্য সফলভাবে গ্রহণ করা হয়েছে এবং ইনভেন্টরি স্টক হালনাগাদ করা হয়েছে।',
            ]);
        }

        return redirect()->route('purchase.ledger')->with('status', 'পণ্য সফলভাবে গ্রহণ করা হয়েছে এবং ইনভেন্টরি স্টক হালনাগাদ করা হয়েছে।');
    }

    public function findByDo(Request $request): JsonResponse
    {
        $doNumber = trim((string) $request->query('do_number', ''));
        if ($doNumber === '') {
            return response()->json(['success' => false, 'message' => 'দয়া করে ডিও নম্বর লিখুন। / Please enter a D.O. number.'], 422);
        }

        $clean = ltrim($doNumber, '#');

        $purchase = Purchase::query()
            ->where(function ($q) use ($doNumber, $clean) {
                $q->where('do_number', $doNumber)
                    ->orWhere('do_number', 'like', "%{$doNumber}%")
                    ->orWhere('invoice_no', $clean)
                    ->orWhere('invoice_no', 'like', "%{$clean}%")
                    ->orWhereHas('receiptItems', function ($rq) use ($doNumber) {
                        $rq->where('do_number', $doNumber);
                    });
            })
            ->with(['supplier', 'warehouse', 'items.product'])
            ->latest()
            ->first();

        if (! $purchase) {
            return response()->json([
                'success' => false,
                'message' => 'এই ডিও বা ইনভয়েস নম্বরের কোনো ক্রয় পাওয়া যায়নি। / No purchase found for this D.O. or Invoice number.',
            ], 404);
        }

        if (! $purchase->hasPendingItems()) {
            return response()->json([
                'success' => false,
                'message' => "ইনভয়েস #{$purchase->invoice_no}-এর সকল পণ্য ইতিমধ্যে শতভাগ গ্রহণ করা হয়েছে। / All items for invoice #{$purchase->invoice_no} have already been received.",
                'purchase_id' => $purchase->id,
                'fully_received' => true,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'purchase_id' => $purchase->id,
            'invoice_no' => $purchase->invoice_no,
            'modal_url' => route('purchase.receive.modal', $purchase),
        ]);
    }

    public function create(Request $request): View
    {
        $warehouses = Warehouse::where('status', 'active')->with('branch')->orderBy('name')->get();
        $defaultWarehouse = $warehouses->firstWhere('is_default', true);
        $warehouseId = $request->query('warehouse_id', $defaultWarehouse?->id ?? optional($warehouses->first())->id);

        $suppliers = Supplier::where('status', 'active')
            ->withSum('purchases', 'due_amount')
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'address', 'opening_due']);
        $products = Product::availableInShop(listedOnly: false)->where('status', 'active')
            ->withSum(['batches as batches_sum_quantity' => fn ($q) => $q->where('warehouse_id', $warehouseId)], 'quantity')
            ->with('units')
            ->orderBy('name')->get();
        $employees = Employee::workingAtShop()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'phone']);
        $accounts = Account::active()->orderByDesc('is_default')->orderBy('name')->get();

        $invoicePurchase = null;
        if (session('show_invoice_purchase_id')) {
            $invoicePurchase = Purchase::with(['supplier', 'warehouse', 'items.product.units', 'payments'])->find(session('show_invoice_purchase_id'));
        }

        return view('purchase::purchase.create', [
            'purchase' => new Purchase,
            'suppliers' => $suppliers,
            'products' => $products,
            'warehouses' => $warehouses,
            'warehouseId' => $warehouseId,
            'defaultWarehouse' => $defaultWarehouse,
            'employees' => $employees,
            'accounts' => $accounts,
            'invoicePurchase' => $invoicePurchase,
        ]);
    }

    public function store(StorePurchaseRequest $request): RedirectResponse
    {
        $purchase = $this->purchaseService->create($request->validated());

        return redirect()->route('purchase.index')
            ->with('status', 'ক্রয় সফলভাবে যোগ করা হয়েছে')
            ->with('show_invoice_purchase_id', $purchase->id);
    }

    public function edit(Request $request, Purchase $purchase): View|RedirectResponse
    {
        if ($purchase->hasUsedQuantity()) {
            $reason = $purchase->cannotBeEditedReason();

            return redirect()->route('purchase.ledger')
                ->with('error', $reason.' তাই ক্রয়টি সম্পাদনা করা যাবে না। / Therefore, this purchase cannot be edited.');
        }

        $warehouses = Warehouse::where('status', 'active')->with('branch')->orderBy('name')->get();
        $defaultWarehouse = $warehouses->firstWhere('is_default', true);
        $warehouseId = $request->query('warehouse_id', $purchase->warehouse_id ?? $defaultWarehouse?->id ?? optional($warehouses->first())->id);

        $suppliers = Supplier::where('status', 'active')
            ->withSum(['purchases' => fn ($q) => $q->where('id', '!=', $purchase->id)], 'due_amount')
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'address', 'opening_due']);
        $products = Product::availableInShop(listedOnly: false)->where('status', 'active')
            ->withSum(['batches as batches_sum_quantity' => fn ($q) => $q->where('warehouse_id', $warehouseId)], 'quantity')
            ->with('units')
            ->orderBy('name')->get();
        $employees = Employee::workingAtShop()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'phone']);
        $accounts = Account::active()->orderByDesc('is_default')->orderBy('name')->get();
        $purchase->load('items', 'payments');

        return view('purchase::purchase.edit', compact('purchase', 'suppliers', 'products', 'warehouses', 'employees', 'accounts', 'warehouseId', 'defaultWarehouse'));
    }

    public function update(UpdatePurchaseRequest $request, Purchase $purchase): RedirectResponse|JsonResponse
    {
        if ($purchase->hasUsedQuantity()) {
            $reason = $purchase->cannotBeEditedReason();
            $message = $reason.' তাই ক্রয়টি সম্পাদনা করা যাবে না। / Therefore, this purchase cannot be edited.';

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], 422);
            }

            return redirect()->route('purchase.ledger')->with('error', $message);
        }

        $this->purchaseService->update($purchase, $request->validated());

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'ক্রয় হালনাগাদ করা হয়েছে',
            ]);
        }

        return redirect()->route('purchase.index')->with('status', 'ক্রয় হালনাগাদ করা হয়েছে');
    }

    public function destroy(Purchase $purchase): JsonResponse|RedirectResponse
    {
        $purchase->load(['items.batch', 'items.product', 'payments', 'receiptItems', 'returns']);

        if ($reason = $purchase->cannotBeDeletedReason()) {
            $message = $reason.' তাই ক্রয়টি মুছে ফেলা যাবে না। / Therefore, this purchase cannot be deleted.';

            if (request()->wantsJson() || request()->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], 422);
            }

            return redirect()->route('purchase.ledger')->with('error', $message);
        }

        $this->purchaseService->delete($purchase);

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'ক্রয় বাতিল করা হয়েছে',
            ]);
        }

        return redirect()->route('purchase.ledger')->with('status', 'ক্রয় বাতিল করা হয়েছে');
    }
}
