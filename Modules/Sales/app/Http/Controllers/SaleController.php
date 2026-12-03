<?php

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Kstmostofa\LaravelWhatsApp\Exceptions\SidecarException;
use Kstmostofa\LaravelWhatsApp\Facades\WhatsApp;
use Kstmostofa\LaravelWhatsApp\Models\WaMessage;
use Modules\Customer\Models\Customer;
use Modules\Employee\Models\Employee;
use Modules\Finance\Models\Account;
use Modules\Finance\Models\AccountTransaction;
use Modules\Product\Models\Product;
use Modules\Sales\DataTables\SalesDataTable;
use Modules\Sales\Http\Requests\StoreSaleRequest;
use Modules\Sales\Http\Requests\UpdateSaleRequest;
use Modules\Sales\Mail\SaleInvoiceMail;
use Modules\Sales\Models\Sale;
use Modules\Sales\Models\SalePayment;
use Modules\Sales\Services\SaleService;
use Modules\Shop\Models\Warehouse;

class SaleController extends Controller
{
    public function __construct(
        protected SaleService $saleService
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
        $sale = $this->saleService->create($request->validated());

        return redirect()->route('sales.index')
            ->with('status', 'বিক্রয় সফলভাবে যোগ করা হয়েছে')
            ->with('show_invoice_sale_id', $sale->id);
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
        $this->saleService->update($sale, $request->validated());

        return redirect()->route('sales.index')->with('status', 'বিক্রয় হালনাগাদ করা হয়েছে');
    }

    public function destroy(Sale $sale): RedirectResponse
    {
        $this->saleService->delete($sale);

        return redirect()->route('sales.index')->with('status', 'বিক্রয় বাতিল করা হয়েছে');
    }
}
