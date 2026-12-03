<?php

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Kstmostofa\LaravelWhatsApp\Exceptions\SidecarException;
use Kstmostofa\LaravelWhatsApp\Facades\WhatsApp;
use Kstmostofa\LaravelWhatsApp\Models\WaMessage;
use Modules\Customer\Models\Customer;
use Modules\Customer\Services\LoyaltyService;
use Modules\Employee\Models\Employee;
use Modules\Finance\Models\Account;
use Modules\Finance\Models\AccountTransaction;
use Modules\Finance\Services\AccountTransactionService;
use Modules\Product\Models\Batch;
use Modules\Product\Models\Product;
use Modules\Product\Models\StockMovement;
use Modules\Product\Services\ProductPricing;
use Modules\Sales\DataTables\SalesDataTable;
use Modules\Sales\Http\Requests\StoreSaleRequest;
use Modules\Sales\Http\Requests\UpdateSaleRequest;
use Modules\Sales\Mail\SaleInvoiceMail;
use Modules\Sales\Models\Sale;
use Modules\Sales\Models\SalePayment;
use Modules\Shop\Models\Warehouse;

class SaleController extends Controller
{
    public function __construct(
        protected AccountTransactionService $accountTransactionService
    ) {}

    public function index(Request $request): View
    {
        return $this->create($request);
    }

    public function ledger(SalesDataTable $dataTable)
    {
        $totals = Sale::query()
            ->selectRaw('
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

        $invoiceSale = null;
        if (session('show_invoice_sale_id')) {
            $invoiceSale = Sale::with(['customer', 'warehouse', 'items.product.units', 'items.unit', 'items.batch', 'payments'])
                ->find(session('show_invoice_sale_id'));
        }

        return $dataTable->render('sales::sales.ledger', compact('totalAmount', 'totalPaid', 'totalDue', 'totalCount', 'invoiceSale'));
    }

    public function show(Sale $sale): View
    {
        $sale->load(['customer', 'warehouse', 'items.product.units', 'items.unit', 'items.batch', 'payments.account', 'returns.items.product']);

        $settledPreviousDue = (float) SalePayment::where('note', 'like', "%(বিক্রয় ইনভয়েস: {$sale->invoice_no} থেকে সমন্বয়কৃত)%")->sum('amount')
            + (float) AccountTransaction::where('source', 'sale')->where('note', 'like', "%(বিক্রয় ইনভয়েস: {$sale->invoice_no} থেকে সমন্বয়কৃত)%")->sum('amount');

        return view('sales::sales.detail-drawer', compact('sale', 'settledPreviousDue'));
    }

    public function printLedger(Request $request): View
    {
        $from = $request->query('from');
        $to = $request->query('to');
        $status = $request->query('status');
        $search = trim((string) $request->query('q', ''));

        $query = Sale::with(['customer', 'warehouse', 'items.product', 'items.batch', 'payments', 'returns'])
            ->latest('sale_date')
            ->latest('id');

        if ($from) {
            $query->whereDate('sale_date', '>=', $from);
        }
        if ($to) {
            $query->whereDate('sale_date', '<=', $to);
        }
        if ($status && in_array($status, ['paid', 'partial', 'due'], true)) {
            $query->where('payment_status', $status);
        }

        if ($search !== '') {
            $searchClean = ltrim($search, '#');
            $query->where(function ($q) use ($search, $searchClean) {
                $q->where('sales.invoice_no', 'like', "%{$searchClean}%")
                    ->orWhere('sales.note', 'like', "%{$search}%")
                    ->orWhere('sales.employee_name', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    })
                    ->orWhereHas('items', function ($iq) use ($search) {
                        $iq->whereHas('batch', function ($bq) use ($search) {
                            $bq->where('batch_no', 'like', "%{$search}%");
                        })->orWhereHas('product', function ($pq) use ($search) {
                            $pq->where('name', 'like', "%{$search}%")
                                ->orWhere('sku', 'like', "%{$search}%");
                        });
                    });
            });
        }

        $sales = $query->get();

        $totalAmount = (float) $sales->sum('total');
        $totalPaid = (float) $sales->sum('paid_amount');
        $totalDue = (float) $sales->sum('due_amount');
        $totalCount = $sales->count();

        $shop = Auth::user()?->shop;

        return view('sales::sales.print-ledger', compact(
            'sales',
            'totalAmount',
            'totalPaid',
            'totalDue',
            'totalCount',
            'from',
            'to',
            'status',
            'search',
            'shop'
        ));
    }

    public function invoiceModal(Sale $sale): View
    {
        $sale->load(['customer', 'warehouse', 'items.product.units', 'items.unit', 'items.batch', 'payments']);

        return view('sales::sales._invoice_modal', compact('sale'));
    }

    public function printInvoice(Sale $sale): View
    {
        $sale->load(['customer', 'warehouse', 'items.product.units', 'items.unit', 'items.batch', 'payments']);

        return view('sales::sales.print-invoice', compact('sale'));
    }

    /**
     * Send sale invoice to customer via email.
     */
    public function sendInvoiceEmail(Request $request, Sale $sale): JsonResponse
    {
        $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $sale->load(['customer', 'shop', 'items.product', 'items.unit']);
        $recipientEmail = trim((string) ($request->input('email') ?: $sale->customer?->email));

        if (empty($recipientEmail) || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'email' => 'গ্রাহকের কোনো সঠিক ইমেইল ঠিকানা পাওয়া যায়নি। অনুগ্রহ করে একটি ইমেইল ঠিকানা প্রদান করুন।',
            ]);
        }

        // If customer exists and has no email, save it for future invoices
        if ($sale->customer && empty($sale->customer->email) && $request->filled('email')) {
            $sale->customer->update(['email' => $recipientEmail]);
        }

        try {
            Mail::to($recipientEmail)->send(new SaleInvoiceMail($sale, $recipientEmail));

            return response()->json([
                'success' => true,
                'message' => "ইনভয়েস সফলভাবে {$recipientEmail} ঠিকানায় পাঠানো হয়েছে।",
                'email' => $recipientEmail,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'ইমেইল পাঠাতে সমস্যা হয়েছে: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send sale invoice link to customer via personal WhatsApp (web sidecar).
     */
    public function sendInvoiceWhatsApp(Request $request, Sale $sale): JsonResponse
    {
        $request->validate([
            'phone' => ['nullable', 'string', 'max:20'],
            'session' => ['nullable', 'string', 'max:50'],
        ]);

        $sale->load(['customer', 'shop']);

        if (! ($sale->shop?->hasFeature('whatsapp-settings') ?? false)) {
            return response()->json([
                'success' => false,
                'message' => 'হোয়াটসঅ্যাপ ফিচারটি আপনার সাবস্ক্রিপশন প্ল্যানে সক্রিয় নেই।',
            ], 403);
        }

        // Resolve recipient phone
        $rawPhone = trim((string) ($request->input('phone') ?: $sale->customer?->phone));
        $rawPhone = preg_replace('/[^0-9]/', '', $rawPhone);

        if (empty($rawPhone)) {
            throw ValidationException::withMessages([
                'phone' => 'গ্রাহকের কোনো ফোন নম্বর পাওয়া যায়নি। অনুগ্রহ করে একটি ফোন নম্বর প্রদান করুন।',
            ]);
        }

        // Normalize to international format with country code (Bangladesh: 88)
        if (! str_starts_with($rawPhone, '88')) {
            $rawPhone = '88'.$rawPhone;
        }

        // Build the invoice message
        $shopName = $sale->shop?->name ?? 'ব্যবসা প্রতিষ্ঠান';
        $publicUrl = $sale->public_url;
        $message = "প্রিয় গ্রাহক,\n\n"
            ."আপনার বিক্রয় ইনভয়েস *#{$sale->invoice_no}* প্রস্তুত হয়েছে।\n\n"
            .'🧾 মোট: ৳'.number_format((float) $sale->total, 2)."\n"
            .'💰 পরিশোধ: ৳'.number_format((float) $sale->paid_amount, 2)."\n";

        if ((float) $sale->due_amount > 0) {
            $message .= '📌 বাকি: ৳'.number_format((float) $sale->due_amount, 2)."\n";
        }

        $message .= "\n📄 অনলাইন ইনভয়েস দেখুন:\n{$publicUrl}\n\n"
            ."ধন্যবাদান্তে,\n*{$shopName}*";

        $defaultSession = $sale->shop_id ? "shop_{$sale->shop_id}" : config('laravel-whatsapp.ui.default_session', 'main');
        $sessionId = $request->input('session', $defaultSession);

        // Check if web sidecar is enabled
        if (! config('laravel-whatsapp.web.enabled')) {
            return response()->json([
                'success' => false,
                'message' => 'হোয়াটসঅ্যাপ ওয়েব সাইডকার সক্রিয় নেই। অনুগ্রহ করে সেটিংসে সক্রিয় করুন।',
                'fallback_url' => 'https://api.whatsapp.com/send?phone='.$rawPhone.'&text='.urlencode($message),
            ], 422);
        }

        try {
            $whatsapp = WhatsApp::web($sessionId);
            $state = $whatsapp->state();

            // If specific shop session isn't ready, fallback to 'main' if available
            if (($state['status'] ?? '') !== 'ready' && $sessionId !== 'main') {
                try {
                    $mainWhatsapp = WhatsApp::web('main');
                    $mainState = $mainWhatsapp->state();
                    if (($mainState['status'] ?? '') === 'ready') {
                        $sessionId = 'main';
                        $whatsapp = $mainWhatsapp;
                        $state = $mainState;
                    }
                } catch (\Throwable) {
                    // Retain original session state
                }
            }

            // Check session state
            if (($state['status'] ?? '') !== 'ready') {
                return response()->json([
                    'success' => false,
                    'message' => 'হোয়াটসঅ্যাপ সেশন প্রস্তুত নেই (স্ট্যাটাস: '.($state['status'] ?? 'unknown').')। অনুগ্রহ করে সেটিংস > হোয়াটসঅ্যাপ সেটিংস থেকে QR কোড স্ক্যান করে পেয়ার করুন।',
                    'session_status' => $state['status'] ?? 'unknown',
                    'settings_url' => route('whatsapp-settings.index'),
                    'fallback_url' => 'https://api.whatsapp.com/send?phone='.$rawPhone.'&text='.urlencode($message),
                ], 422);
            }

            // Send the message via web sidecar
            $result = $whatsapp->messages()->sendText('+'.$rawPhone, $message);

            // Store message in database
            $waMessageId = is_array($result) ? ($result['id'] ?? null) : null;
            WaMessage::create([
                'shop_id' => $sale->shop_id,
                'sale_id' => $sale->id,
                'backend' => 'web',
                'session_id' => $sessionId,
                'wa_message_id' => $waMessageId,
                'direction' => 'outbound',
                'chat_id' => $rawPhone.'@c.us',
                'from_id' => $sessionId,
                'to_id' => '+'.$rawPhone,
                'type' => 'text',
                'body' => $message,
                'payload' => [
                    'sale_id' => $sale->id,
                    'invoice_no' => $sale->invoice_no,
                    'shop_id' => $sale->shop_id,
                    'customer_id' => $sale->customer_id,
                    'customer_phone' => $rawPhone,
                    'result' => $result,
                ],
                'status' => 'sent',
                'ack' => 1,
                'wa_timestamp' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'ইনভয়েস সফলভাবে হোয়াটসঅ্যাপে পাঠানো হয়েছে!',
                'phone' => $rawPhone,
                'wa_message_id' => $waMessageId,
            ]);
        } catch (SidecarException $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'হোয়াটসঅ্যাপে পাঠাতে সমস্যা হয়েছে: '.$e->getMessage(),
                'fallback_url' => 'https://api.whatsapp.com/send?phone='.$rawPhone.'&text='.urlencode($message),
            ], 500);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'হোয়াটসঅ্যাপে পাঠাতে সমস্যা হয়েছে: '.$e->getMessage(),
                'fallback_url' => 'https://api.whatsapp.com/send?phone='.$rawPhone.'&text='.urlencode($message),
            ], 500);
        }
    }

    public function create(Request $request): View
    {
        $customers = Customer::where('status', 'active')
            ->withSum('sales as sales_sum_due_amount', 'due_amount')
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'address', 'opening_due']);
        $warehouses = Warehouse::where('status', 'active')->with('branch')->orderBy('name')->get();
        $defaultWarehouse = $warehouses->firstWhere('is_default', true);
        $warehouseId = $request->query('warehouse_id', $defaultWarehouse?->id ?? optional($warehouses->first())->id);
        $employees = Employee::workingAtShop()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'phone']);
        $products = Product::availableInShop()->where('status', 'active')
            ->withSum(['batches as batches_sum_quantity' => fn ($q) => $q->where('warehouse_id', $warehouseId)], 'quantity')
            ->with('units')
            ->orderBy('name')->get();
        $accounts = Account::active()->orderByDesc('is_default')->orderBy('name')->get();

        $invoiceSale = null;
        if (session('show_invoice_sale_id')) {
            $invoiceSale = Sale::with(['customer', 'warehouse', 'items.product.units', 'items.unit', 'items.batch', 'payments'])
                ->find(session('show_invoice_sale_id'));
        }

        return view('sales::sales.create', [
            'sale' => new Sale,
            'invoiceSale' => $invoiceSale,
            'customers' => $customers,
            'products' => $products,
            'warehouses' => $warehouses,
            'warehouseId' => $warehouseId,
            'defaultWarehouse' => $defaultWarehouse,
            'employees' => $employees,
            'accounts' => $accounts,
        ]);
    }

    public function store(StoreSaleRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $items = $this->normalizeItems($data['items']);
        $this->ensureMinimumSalePrices($items);

        $sale = DB::transaction(function () use ($data, $items) {
            $customerId = $this->resolveCustomerId($data);
            $customer = $customerId
                ? Customer::where('id', $customerId)->lockForUpdate()->first()
                : null;

            [$subtotal, $discount, $tax, $deliveryCharge, $total, $productDiscount, $adjustment] = $this->calculateBaseTotals($items, $data);

            // Points a member redeems are a discount on the bill.
            $loyaltyPoints = (int) ($data['loyalty_points'] ?? 0);
            $loyaltyDiscount = app(LoyaltyService::class)->redemptionDiscount($customer, $loyaltyPoints, $total, Auth::user()->shop);
            $total = round(max($total - $loyaltyDiscount, 0), 2);

            $customerPreviousDue = 0.0;
            if ($customer) {
                $customerPreviousDue = round(
                    (float) $customer->opening_due +
                    (float) $customer->sales()->where('due_amount', '>', 0)->sum('due_amount'),
                    2
                );
            }

            $submittedPayments = $data['payments'] ?? [];
            $totalSubmittedPaid = round(collect($submittedPayments)->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2);
            // Old due is only collected when the cashier ticks "collect previous due".
            $collectPreviousDue = (bool) ($data['collect_previous_due'] ?? true);
            $maxPayable = round($total + ($collectPreviousDue ? $customerPreviousDue : 0), 2);

            if ($customer && round($totalSubmittedPaid - $maxPayable, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ মোট প্রদেয় টাকার চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($maxPayable, 2).') / Payment amount cannot exceed total payable amount.',
                ]);
            }

            if (! $customer && round($totalSubmittedPaid - $total, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ বিক্রয়ের মোট মূল্যের চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($total, 2).') / Payment amount cannot exceed sale total.',
                ]);
            }

            if (! $customer && $total > 0 && round($total - $totalSubmittedPaid, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'ওয়াক-ইন গ্রাহকের ক্ষেত্রে বাকি বিক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা গ্রাহক নির্বাচন করুন। / Walk-in customers cannot have due sales. Full payment is required or select a customer.',
                ]);
            }

            $salePaid = min($totalSubmittedPaid, $total);
            $saleDue = round(max($total - $salePaid, 0), 2);
            $saleStatus = $saleDue <= 0 ? 'paid' : ($salePaid <= 0 ? 'due' : 'partial');
            [$receivedAmount, $changeAmount] = $this->resolveReceivedAndChange($submittedPayments, $totalSubmittedPaid, $data['received_amount'] ?? null);

            $sale = Sale::create([
                'customer_id' => $customerId,
                'warehouse_id' => $data['warehouse_id'],
                'sale_date' => $data['sale_date'],
                'subtotal' => $subtotal,
                'discount' => $discount,
                'loyalty_points_redeemed' => $loyaltyPoints,
                'loyalty_discount' => $loyaltyDiscount,
                'product_discount' => $productDiscount,
                'tax' => $tax,
                'delivery_charge' => $deliveryCharge,
                'adjustment' => $adjustment,
                'total' => $total,
                'paid_amount' => $salePaid,
                'due_amount' => $saleDue,
                'received_amount' => $receivedAmount,
                'change_amount' => $changeAmount,
                'profit' => 0,
                'payment_status' => $saleStatus,
                'note' => $data['note'] ?? null,
                'employee_name' => $data['employee_name'] ?? null,
                'employee_phone' => $data['employee_phone'] ?? null,
            ]);

            $sale->update([
                'invoice_no' => $data['invoice_no'] ?? 'SL-'.str_pad((string) $sale->id, 4, '0', STR_PAD_LEFT),
            ]);

            $this->applyItems($sale, $items);
            $sale->update(['profit' => $this->calculateProfit($sale, $discount + $loyaltyDiscount)]);
            app(LoyaltyService::class)->syncSale($sale);
            $this->applyPaymentsAndPreviousDue($sale, $customer, $submittedPayments, $total, $salePaid);

            return $sale;
        });

        return redirect()->route('sales.index')
            ->with('status', 'বিক্রয় সফলভাবে যোগ করা হয়েছে')
            ->with('show_invoice_sale_id', $sale?->id);
    }

    public function edit(Sale $sale): View
    {
        $customers = Customer::where('status', 'active')
            ->withSum(['sales as sales_sum_due_amount' => fn ($q) => $q->where('id', '!=', $sale->id)], 'due_amount')
            ->orderBy('name')
            ->get(['id', 'name', 'phone', 'address', 'opening_due']);
        $employees = Employee::workingAtShop()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'phone']);
        $products = Product::availableInShop()->where('status', 'active')
            ->withSum(['batches as batches_sum_quantity' => fn ($q) => $q->where('warehouse_id', $sale->warehouse_id)], 'quantity')
            ->with('units')
            ->orderBy('name')->get();
        $accounts = Account::active()->orderByDesc('is_default')->orderBy('name')->get();
        $sale->load(['items.product.units', 'items.unit', 'items.batch', 'warehouse', 'payments']);

        return view('sales::sales.edit', compact('sale', 'customers', 'products', 'employees', 'accounts'));
    }

    public function update(UpdateSaleRequest $request, Sale $sale): RedirectResponse
    {
        $data = $request->validated();
        $items = $this->normalizeItems($data['items']);
        $this->ensureMinimumSalePrices($items);

        DB::transaction(function () use ($data, $items, $sale) {
            $this->revertItems($sale);

            $customerId = $this->resolveCustomerId($data);
            $customer = $customerId
                ? Customer::where('id', $customerId)->lockForUpdate()->first()
                : null;

            [$subtotal, $discount, $tax, $deliveryCharge, $total, $productDiscount, $adjustment] = $this->calculateBaseTotals($items, $data);

            // Points a member redeems are a discount on the bill.
            $loyaltyPoints = (int) ($data['loyalty_points'] ?? 0);
            $loyaltyDiscount = app(LoyaltyService::class)->redemptionDiscount($customer, $loyaltyPoints, $total, Auth::user()->shop, $sale);
            $total = round(max($total - $loyaltyDiscount, 0), 2);

            $customerPreviousDue = 0.0;
            if ($customer) {
                $customerPreviousDue = round(
                    (float) $customer->opening_due +
                    (float) $customer->sales()->where('id', '!=', $sale->id)->where('due_amount', '>', 0)->sum('due_amount'),
                    2
                );
            }

            $submittedPayments = $data['payments'] ?? [];
            $totalSubmittedPaid = round(collect($submittedPayments)->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2);
            // Old due is only collected when the cashier ticks "collect previous due".
            $collectPreviousDue = (bool) ($data['collect_previous_due'] ?? true);
            $maxPayable = round($total + ($collectPreviousDue ? $customerPreviousDue : 0), 2);

            if ($customer && round($totalSubmittedPaid - $maxPayable, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ মোট প্রদেয় টাকার চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($maxPayable, 2).') / Payment amount cannot exceed total payable amount.',
                ]);
            }

            if (! $customer && round($totalSubmittedPaid - $total, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'পরিশোধের পরিমাণ বিক্রয়ের মোট মূল্যের চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳'.number_format($total, 2).') / Payment amount cannot exceed sale total.',
                ]);
            }

            if (! $customer && $total > 0 && round($total - $totalSubmittedPaid, 2) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => 'ওয়াক-ইন গ্রাহকের ক্ষেত্রে বাকি বিক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা গ্রাহক নির্বাচন করুন। / Walk-in customers cannot have due sales. Full payment is required or select a customer.',
                ]);
            }

            $salePaid = min($totalSubmittedPaid, $total);
            $saleDue = round(max($total - $salePaid, 0), 2);
            $saleStatus = $saleDue <= 0 ? 'paid' : ($salePaid <= 0 ? 'due' : 'partial');
            [$receivedAmount, $changeAmount] = $this->resolveReceivedAndChange($submittedPayments, $totalSubmittedPaid, $data['received_amount'] ?? null);

            $sale->update([
                'customer_id' => $customerId,
                'sale_date' => $data['sale_date'],
                'invoice_no' => $data['invoice_no'] ?? $sale->invoice_no,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'loyalty_points_redeemed' => $loyaltyPoints,
                'loyalty_discount' => $loyaltyDiscount,
                'product_discount' => $productDiscount,
                'tax' => $tax,
                'delivery_charge' => $deliveryCharge,
                'adjustment' => $adjustment,
                'total' => $total,
                'paid_amount' => $salePaid,
                'due_amount' => $saleDue,
                'received_amount' => $receivedAmount,
                'change_amount' => $changeAmount,
                'profit' => 0,
                'payment_status' => $saleStatus,
                'note' => $data['note'] ?? null,
                'employee_name' => $data['employee_name'] ?? null,
                'employee_phone' => $data['employee_phone'] ?? null,
            ]);

            $this->applyItems($sale, $items);
            $sale->update(['profit' => $this->calculateProfit($sale, $discount + $loyaltyDiscount)]);
            app(LoyaltyService::class)->syncSale($sale);

            $this->revertExcessPreviousDuePayments($sale);

            foreach ($sale->payments()->get() as $payment) {
                $payment->delete();
            }
            $this->applyPaymentsAndPreviousDue($sale, $customer, $submittedPayments, $total, $salePaid);
        });

        return redirect()->route('sales.index')->with('status', 'বিক্রয় হালনাগাদ করা হয়েছে');
    }

    public function destroy(Sale $sale): RedirectResponse
    {
        DB::transaction(function () use ($sale) {
            $this->revertItems($sale);

            $this->revertExcessPreviousDuePayments($sale);

            foreach ($sale->payments()->get() as $payment) {
                $payment->delete();
            }

            $sale->delete();
            app(LoyaltyService::class)->syncSale($sale);
        });

        return redirect()->route('sales.index')->with('status', 'বিক্রয় বাতিল করা হয়েছে');
    }

    /**
     * Work out the cash the customer handed over and the change returned.
     * Change only comes back from a cash payment, never a bank or mobile transfer.
     *
     * @param  array<int, array{method?: string, amount?: mixed}>  $payments
     * @return array{0: float, 1: float}
     */
    private function resolveReceivedAndChange(array $payments, float $totalPaid, mixed $receivedAmount): array
    {
        $hasCashPayment = collect($payments)->contains(
            fn (array $payment): bool => ($payment['method'] ?? null) === 'cash' && (float) ($payment['amount'] ?? 0) > 0
        );

        $received = round((float) ($receivedAmount ?? $totalPaid), 2);
        if (! $hasCashPayment || $received < $totalPaid) {
            $received = $totalPaid;
        }

        return [$received, round($received - $totalPaid, 2)];
    }

    /**
     * Revert any payments on earlier sales or customer opening due reductions
     * that were settled from this sale's payment drawer.
     */
    private function revertExcessPreviousDuePayments(Sale $sale): void
    {
        $linkedPayments = SalePayment::where('note', 'like', "%(বিক্রয় ইনভয়েস: {$sale->invoice_no} থেকে সমন্বয়কৃত)%")->get();
        foreach ($linkedPayments as $lp) {
            $prevSale = $lp->sale;
            if ($prevSale) {
                $newPaid = round(max((float) $prevSale->paid_amount - (float) $lp->amount, 0), 2);
                $newDue = round(min((float) $prevSale->due_amount + (float) $lp->amount, (float) $prevSale->total), 2);
                $prevSale->update([
                    'paid_amount' => $newPaid,
                    'due_amount' => $newDue,
                    'payment_status' => $newDue <= 0 ? 'paid' : ($newPaid <= 0 ? 'due' : 'partial'),
                ]);
            }
            $lp->delete();
        }

        $linkedOpeningTxs = AccountTransaction::where('source', 'sale')
            ->where('note', 'like', "%(বিক্রয় ইনভয়েস: {$sale->invoice_no} থেকে সমন্বয়কৃত)%")
            ->get();
        foreach ($linkedOpeningTxs as $tx) {
            if ($tx->sourceable instanceof Customer) {
                $tx->sourceable->increment('opening_due', (float) $tx->amount);
            }
            $tx->delete();
        }
    }

    /**
     * Resolve both entry modes into the existing selected-unit sale values.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizeItems(array $items): array
    {
        foreach ($items as $index => &$item) {
            $item['unit_price'] = round((float) $item['unit_price'], 6);
            if (($item['entry_mode'] ?? 'quantity') === 'amount') {
                if ($item['unit_price'] <= 0) {
                    throw ValidationException::withMessages(["items.$index.unit_price" => 'Amount entry requires a positive selling price.']);
                }
                $amount = round((float) $item['amount'], 2);
                $item['quantity'] = round($amount / $item['unit_price'], 6);
                if ($item['quantity'] > 0 && round($item['quantity'] * $item['unit_price'], 2) !== $amount) {
                    throw ValidationException::withMessages(["items.$index.amount" => 'This amount cannot be represented at the supported quantity precision.']);
                }
            } else {
                $item['quantity'] = round((float) $item['quantity'], 6);
            }

            if ($item['quantity'] <= 0) {
                throw ValidationException::withMessages(["items.$index.quantity" => 'Quantity is below the supported precision.']);
            }
        }
        unset($item);

        return $items;
    }

    /**
     * Reject lines sold below the product's minimum sale price. The minimum is
     * per base unit, so each line's net price (after its line discount) is
     * converted to the base unit before comparing.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function ensureMinimumSalePrices(array $items): void
    {
        $products = Product::with('units')
            ->whereIn('id', collect($items)->pluck('product_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $messages = [];

        foreach ($items as $index => $item) {
            $product = $products->get((int) $item['product_id']);
            $minSalePrice = $product?->min_sale_price;

            if ($product === null || $minSalePrice === null || (float) $minSalePrice <= 0) {
                continue;
            }

            $baseQuantity = (float) $item['quantity'] * $product->unitConversionFactor(isset($item['unit_id']) ? (int) $item['unit_id'] : null);

            if ($baseQuantity <= 0) {
                continue;
            }

            $netPricePerBaseUnit = $this->lineAmount($item) / $baseQuantity;

            if (round($netPricePerBaseUnit, 2) < round((float) $minSalePrice, 2)) {
                $messages["items.$index.unit_price"] = sprintf(
                    '"%s" সর্বনিম্ন বিক্রয় মূল্য ৳%s-এর কমে বিক্রি করা যাবে না (বর্তমান: ৳%s)। / "%s" cannot be sold below its minimum sales price of ৳%s (current: ৳%s).',
                    $product->name,
                    number_format((float) $minSalePrice, 2),
                    number_format($netPricePerBaseUnit, 2),
                    $product->name,
                    number_format((float) $minSalePrice, 2),
                    number_format($netPricePerBaseUnit, 2),
                );
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}
     */
    private function calculateBaseTotals(array $items, array $data): array
    {
        $subtotal = round((float) collect($items)->sum(fn ($item) => $this->lineAmount($item)), 2);
        $discount = round((float) ($data['discount'] ?? 0), 2);

        $productDiscount = round((float) collect($items)->sum(fn ($item) => (float) ($item['discount'] ?? 0)), 2);

        $productVatMap = Product::whereIn('id', collect($items)->pluck('product_id'))
            ->get(['id', 'is_vat', 'vat_percentage'])
            ->keyBy('id');

        $tax = round((float) collect($items)->sum(function ($item) use ($productVatMap) {
            $p = $productVatMap->get($item['product_id']);
            if ($p && $p->is_vat && (float) $p->vat_percentage > 0) {
                $lineNet = max(0, $this->lineAmount($item));

                return $lineNet * ((float) $p->vat_percentage / 100);
            }

            return 0;
        }), 2);

        $deliveryCharge = round((float) ($data['delivery_charge'] ?? 0), 2);
        $adjustment = round((float) ($data['adjustment'] ?? 0), 2);
        $total = round(max($subtotal - $discount + $tax + $deliveryCharge + $adjustment, 0), 2);

        return [$subtotal, $discount, $tax, $deliveryCharge, $total, $productDiscount, $adjustment];
    }

    /**
     * A cart line's amount after its own per-item discount (qty x unit price,
     * both expressed in whichever unit -- pcs, carton, box -- the item was sold
     * in, minus the flat discount amount for that line).
     */
    private function lineAmount(array $item): float
    {
        return ($item['quantity'] * $item['unit_price']) - (float) ($item['discount'] ?? 0);
    }

    /**
     * Gross profit for the sale: the lines' amounts (already net of their own
     * discounts) minus what the sold stock actually cost -- each line records
     * the cost of the batch it was taken from -- less the invoice-level
     * discount. Delivery charge is a pass-through cost, so it isn't margin.
     */
    private function calculateProfit(Sale $sale, string|float $discount): float
    {
        $lines = $sale->items()->get(['total', 'cost_total']);

        $grossProfit = $lines->sum(fn ($line) => (float) $line->total - (float) $line->cost_total);

        return round($grossProfit - (float) $discount, 2);
    }

    /**
     * How many base units one unit of the item's chosen unit converts to (e.g. a
     * "Box" unit with conversion_factor 4 means 1 Box = 4 base Pieces). Falls
     * back to 1 (i.e. treat the entered quantity/price as already in the base
     * unit) when no unit was chosen or it isn't actually linked to the product.
     */
    private function unitConversionFactor(int $productId, ?int $unitId): float
    {
        if (! $unitId) {
            return 1.0;
        }

        return Product::with('units')->find($productId)?->unitConversionFactor($unitId) ?? 1.0;
    }

    /**
     * Resolve the customer for this sale: use the picked customer_id if present,
     * otherwise look up (or quick-create) a customer from the free-text name/phone
     * entered in the confirm-payment drawer. Returns null for a walk-in customer.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data): ?int
    {
        if (! empty($data['customer_id'])) {
            return (int) $data['customer_id'];
        }

        $phone = trim((string) ($data['customer_phone'] ?? ''));
        $name = trim((string) ($data['customer_name'] ?? ''));

        if ($phone === '' && $name === '') {
            return null;
        }

        $attributes = $phone !== '' ? ['phone' => $phone] : ['name' => $name, 'phone' => null];

        $customer = Customer::firstOrCreate($attributes, [
            'name' => $name !== '' ? $name : $phone,
            'address' => $data['customer_address'] ?? null,
            'status' => 'active',
        ]);

        return $customer->id;
    }

    /**
     * @param  array<int, array{account_id?: ?int, method: string, amount: float}>  $submittedPayments
     */
    private function applyPaymentsAndPreviousDue(
        Sale $sale,
        ?Customer $customer,
        array $submittedPayments,
        float $saleTotal,
        float $salePaid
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

        // 1. Allocate up to $salePaid to this sale
        $neededForSale = $salePaid;
        foreach ($pools as &$pool) {
            if ($neededForSale <= 0) {
                break;
            }
            if ($pool['remaining'] <= 0) {
                continue;
            }

            $take = min($neededForSale, $pool['remaining']);
            $pool['remaining'] = round($pool['remaining'] - $take, 2);
            $neededForSale = round($neededForSale - $take, 2);

            $sale->payments()->create([
                'account_id' => $pool['account_id'],
                'method' => $pool['method'],
                'amount' => $take,
                'payment_date' => $sale->sale_date ?? now()->toDateString(),
            ]);
        }
        unset($pool);

        // 2. If there is excess payment and a customer exists, allocate FIFO across opening_due and previous sales
        $totalSubmitted = round(collect($submittedPayments)->sum(fn ($p) => (float) ($p['amount'] ?? 0)), 2);
        $excessForPreviousDue = round(max($totalSubmitted - $saleTotal, 0), 2);

        if ($excessForPreviousDue > 0 && $customer) {
            $allocations = [];
            $remainingToAllocate = $excessForPreviousDue;

            // (a) First, opening due
            if ((float) $customer->opening_due > 0 && $remainingToAllocate > 0) {
                $deductOpening = min($remainingToAllocate, (float) $customer->opening_due);
                $allocations[] = [
                    'type' => 'opening',
                    'needed' => $deductOpening,
                ];
                $remainingToAllocate = round($remainingToAllocate - $deductOpening, 2);
            }

            // (b) Second, earlier sales with remaining due
            if ($remainingToAllocate > 0) {
                $previousSales = $customer->sales()
                    ->where('sales.id', '!=', $sale->id)
                    ->where('due_amount', '>', 0)
                    ->orderBy('sale_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                foreach ($previousSales as $prevSale) {
                    if ($remainingToAllocate <= 0) {
                        break;
                    }

                    $pay = min($remainingToAllocate, (float) $prevSale->due_amount);
                    $allocations[] = [
                        'type' => 'sale',
                        'model' => $prevSale,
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
                        : $this->accountTransactionService->getDefaultAccount($sale->shop_id);

                    if ($item['type'] === 'opening') {
                        $customer->opening_due = round(max((float) $customer->opening_due - $payPortion, 0), 2);
                        $customer->save();

                        if ($account) {
                            $this->accountTransactionService->recordTransaction(
                                account: $account,
                                type: 'in',
                                amount: $payPortion,
                                source: 'sale',
                                sourceable: $customer,
                                note: 'গ্রাহক প্রারম্ভিক বাকি পরিশোধ: '.$customer->name.' (বিক্রয় ইনভয়েস: '.$sale->invoice_no.' থেকে সমন্বয়কৃত)',
                                occurredAt: $sale->sale_date ? $sale->sale_date->format('Y-m-d').' '.now()->format('H:i:s') : now(),
                                userId: Auth::id()
                            );
                        }
                    } elseif ($item['type'] === 'sale') {
                        /** @var Sale $prevSale */
                        $prevSale = $item['model'];
                        $prevSale->payments()->create([
                            'account_id' => $pool['account_id'],
                            'method' => $pool['method'],
                            'amount' => $payPortion,
                            'payment_date' => $sale->sale_date ?? now()->toDateString(),
                            'note' => 'বাকি পরিশোধ - বিল: '.$prevSale->invoice_no.' (বিক্রয় ইনভয়েস: '.$sale->invoice_no.' থেকে সমন্বয়কৃত)',
                        ]);

                        $newPaid = round((float) $prevSale->paid_amount + $payPortion, 2);
                        $newDue = round(max((float) $prevSale->due_amount - $payPortion, 0), 2);
                        $prevSale->update([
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
     * Consume stock FEFO (first-expiring-first-out) across a product's batches in
     * this sale's warehouse. A single cart line can end up split across multiple
     * batches (and so multiple sale_items rows) if one batch can't cover the qty.
     */
    private function applyItems(Sale $sale, array $items): void
    {
        foreach ($items as $item) {
            if (! empty($item['barcode'])) {
                $this->applyBarcode((int) $item['product_id'], $item['barcode']);
            }

            $unitId = $item['unit_id'] ?? null;
            $conversionFactor = $this->unitConversionFactor((int) $item['product_id'], $unitId);
            $enteredQuantity = (float) $item['quantity'];
            $enteredUnitPrice = (float) $item['unit_price'];
            $baseQuantity = $enteredQuantity * $conversionFactor;
            if (round($baseQuantity, 6) <= 0) {
                throw ValidationException::withMessages(['items' => 'Quantity is below the supported stock precision.']);
            }
            $baseUnitPrice = $conversionFactor > 0 ? $enteredUnitPrice / $conversionFactor : $enteredUnitPrice;
            $lineDiscount = (float) ($item['discount'] ?? 0);

            $remaining = $baseQuantity;
            $remainingTotal = round($this->lineAmount($item), 2);
            $remainingDiscount = round($lineDiscount, 2);

            $batches = Batch::where('product_id', $item['product_id'])
                ->where('warehouse_id', $sale->warehouse_id)
                ->where('quantity', '>', 0)
                ->orderByRaw('expiry_date IS NULL, expiry_date ASC')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($batches->sum('quantity') < $remaining) {
                throw ValidationException::withMessages(['items' => 'নির্বাচিত পণ্যের পর্যাপ্ত স্টক নেই']);
            }

            foreach ($batches as $batch) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (float) $batch->quantity);
                $before = (float) $batch->quantity;
                $batch->decrement('quantity', $take);

                // A single cart line can split across multiple batches; prorate its
                // discount by each split's share of the line's total base quantity
                // so the split rows' totals still sum to the intended line amount.
                $isLastBatch = $take >= $remaining;
                $discountShare = $isLastBatch ? $remainingDiscount : round($lineDiscount * ($take / $baseQuantity), 2);
                $itemQuantity = $conversionFactor > 0 ? ($take / $conversionFactor) : $take;

                $splitTotal = $isLastBatch ? $remainingTotal : round(($itemQuantity * $enteredUnitPrice) - $discountShare, 2);

                $sale->items()->create([
                    'product_id' => $item['product_id'],
                    'batch_id' => $batch->id,
                    'unit_id' => $unitId,
                    'quantity' => round($itemQuantity, 6),
                    'unit_price' => round($enteredUnitPrice, 6),
                    'discount' => round($discountShare, 2),
                    'total' => $splitTotal,
                    'cost_total' => round($take * (float) $batch->unit_cost, 2),
                    'warranty_expires_at' => $item['warranty_expires_at'] ?? null,
                ]);

                StockMovement::create([
                    'product_id' => $item['product_id'],
                    'batch_id' => $batch->id,
                    'type' => 'sale',
                    'quantity_change' => -$take,
                    'quantity_before' => $before,
                    'quantity_after' => (float) $batch->fresh()->quantity,
                    'reference_type' => Sale::class,
                    'reference_id' => $sale->id,
                    'created_by' => Auth::id(),
                ]);

                $remaining = round($remaining - $take, 9);
                $remainingTotal = round($remainingTotal - $splitTotal, 2);
                $remainingDiscount = round($remainingDiscount - $discountShare, 2);
            }
        }
    }

    private function applyBarcode(int $productId, string $barcode): void
    {
        app(ProductPricing::class)->assignBarcode($productId, $barcode);
    }

    private function revertItems(Sale $sale): void
    {
        foreach ($sale->items as $item) {
            if ($item->batch_id) {
                $batch = Batch::where('id', $item->batch_id)->lockForUpdate()->first();
                if ($batch) {
                    $before = (float) $batch->quantity;
                    $baseQuantity = $item->baseQuantity();
                    $batch->increment('quantity', $baseQuantity);

                    StockMovement::create([
                        'product_id' => $item->product_id,
                        'batch_id' => $batch->id,
                        'type' => 'sale_reversal',
                        'quantity_change' => $baseQuantity,
                        'quantity_before' => $before,
                        'quantity_after' => (float) $batch->fresh()->quantity,
                        'reference_type' => Sale::class,
                        'reference_id' => $sale->id,
                        'created_by' => Auth::id(),
                    ]);
                }
            }
        }

        $sale->items()->delete();
    }
}
