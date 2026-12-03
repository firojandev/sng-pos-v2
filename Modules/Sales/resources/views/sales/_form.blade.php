@php
    $productData = [];
    foreach ($products as $product) {
        $baseUnit = $product->units->firstWhere('pivot.is_base', true) ?? $product->units->first();

        $productData[$product->id] = [
            'name' => $product->name,
            'sku' => $product->sku,
            'price' => (float) $product->sale_price,
            'minPrice' => $product->min_sale_price !== null ? (float) $product->min_sale_price : null,
            'stock' => (float) ($product->batches_sum_quantity ?? 0),
            'barcode' => $product->barcode,
            'hasBarcode' => (bool) $product->has_barcode,
            'hasWarranty' => (bool) $product->has_warranty,
            'warrantyDuration' => $product->warranty_duration,
            'warrantyType' => $product->warranty_type,
            'baseUnitId' => $baseUnit?->id,
            'isVat' => (bool) $product->is_vat,
            'vatPercentage' => (float) ($product->vat_percentage ?? 0),
            'isWholesale' => (bool) $product->is_wholesale,
            'wholesalePrice' => (float) ($product->wholesale_price ?? 0),
            'wholesaleMinQty' => (float) ($product->wholesale_min_qty ?? 1),
            'hasDiscount' => (bool) $product->has_discount,
            'discountType' => $product->discount_type ?? 'flat',
            'discountValue' => (float) ($product->discount_value ?? 0),
            'units' => $product->units->map(function ($u) {
                $raw = (float) $u->pivot->conversion_factor;

                return [
                    'id' => $u->id,
                    'label' => $u->name.($u->short_code ? ' ('.$u->short_code.')' : ''),
                    'isBase' => (bool) $u->pivot->is_base,
                    // Effective factor: base units per 1 of this unit. Flipped for
                    // is_smaller_unit units (e.g. Litre when base is a Drum), where
                    // the stored value instead means "this many of this unit = 1 base".
                    'factor' => $u->pivot->is_smaller_unit && $raw > 0 ? 1 / $raw : $raw,
                ];
            })->values(),
        ];
    }

    $customerData = $customers->map(function ($c) {
        $due = round((float) ($c->opening_due ?? 0) + (float) ($c->sales_sum_due_amount ?? 0), 2);
        return [
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'address' => $c->address,
            'due' => $due,
        ];
    })->values();

    $employeeData = $employees->map(fn ($e) => ['name' => $e->name, 'phone' => $e->phone])->values();

    $initialItems = old('items', $sale->exists
        ? $sale->grouped_items->map(fn ($item) => [
            'product_id' => (int) $item->product_id,
            'qty' => rtrim(rtrim(number_format($item->quantity, 6, '.', ''), '0'), '.'),
            'unitId' => $item->unit_id,
            'price' => rtrim(rtrim(number_format($item->unit_price, 6, '.', ''), '0'), '.'),
            'discount' => rtrim(rtrim(number_format($item->discount, 2, '.', ''), '0'), '.'),
            'barcode' => $item->product->barcode ?? '',
            'warrantyExpiresAt' => optional($item->warranty_expires_at)->format('Y-m-d') ?? '',
            'isWholesale' => (bool) ($item->product?->is_wholesale && (float) $item->unit_price == (float) $item->product?->wholesale_price),
        ])->values()->toArray()
        : []
    );

    $initialDiscount = old('discount', ($sale->exists && (float) $sale->discount > 0) ? $sale->discount : null);
    $initialTax = old('tax', $sale->tax ?? 0);
    $initialDeliveryCharge = old('delivery_charge', $sale->delivery_charge ?? 0);
    $initialAdjustment = old('adjustment', $sale->adjustment ?? 0);
    $initialNote = old('note', $sale->note);
    $initialInvoiceNo = old('invoice_no', $sale->exists ? $sale->invoice_no : '');
    $initialCustomerId = old('customer_id', $sale->customer_id ?? request('customer_id'));
    $loyaltyActive = auth()->user()?->shop?->hasFeature('loyalty')
        && app(\Modules\Customer\Services\LoyaltyService::class)->isActiveAt(auth()->user()->shop);
    $customerFromReq = request('customer_id') ? $customers->firstWhere('id', request('customer_id')) : null;
    $initialCustomerName = old('customer_name', $sale->customer->name ?? $customerFromReq?->name ?? '');
    $initialCustomerPhone = old('customer_phone', $sale->customer->phone ?? $customerFromReq?->phone ?? '');
    $initialCustomerAddress = old('customer_address', $sale->customer->address ?? $customerFromReq?->address ?? '');
    $initialEmployeeName = old('employee_name', $sale->employee_name);
    $initialEmployeePhone = old('employee_phone', $sale->employee_phone);
    $initialAmount = $sale->exists ? $sale->paid_amount : 0;
    $defaultAccount = $accounts->firstWhere('is_default', true) ?? $accounts->first();
    $bankAccounts = $accounts->whereIn('type', ['bank', 'mfs'])->values();
    $cashAccounts = $accounts->where('type', 'cash')->values();
    $defaultCashAccount = $cashAccounts->firstWhere('is_default', true) ?? $cashAccounts->first() ?? $defaultAccount;
    $defaultBankAccount = $bankAccounts->firstWhere('is_default', true) ?? $bankAccounts->first();

    $existingPayments = $sale->exists ? $sale->payments : collect();
    $hasCashPayment = $existingPayments->contains(fn ($p) => $p->method === 'cash');
    $hasBankPayment = $existingPayments->contains(fn ($p) => in_array($p->method, ['bank', 'mobile_banking', 'card', 'other']));

    $initialPaymentType = 'cash';
    $initialCashAmount = 0;
    $initialBankAmount = 0;
    $initialBankAccountId = $defaultBankAccount?->id;

    if ($existingPayments->count() > 1 || ($hasCashPayment && $hasBankPayment)) {
        $initialPaymentType = 'both';
        $initialCashAmount = $existingPayments->firstWhere('method', 'cash')?->amount ?? 0;
        $bankPayment = $existingPayments->first(fn ($p) => in_array($p->method, ['bank', 'mobile_banking', 'card', 'other']));
        $initialBankAmount = $bankPayment?->amount ?? 0;
        if ($bankPayment?->account_id) {
            $initialBankAccountId = $bankPayment->account_id;
        }
    } elseif ($hasBankPayment) {
        $initialPaymentType = 'bank';
        $bankPayment = $existingPayments->first();
        $initialBankAmount = $bankPayment?->amount ?? 0;
        if ($bankPayment?->account_id) {
            $initialBankAccountId = $bankPayment->account_id;
        }
    } elseif ($hasCashPayment) {
        $initialPaymentType = 'cash';
        $cashPayment = $existingPayments->first();
        $initialCashAmount = $cashPayment?->amount ?? 0;
    }
@endphp

<script id="sale-products-data" type="application/json">{!! json_encode($productData) !!}</script>
<script id="sale-customers-data" type="application/json">{!! json_encode($customerData) !!}</script>
<script id="sale-initial-items" type="application/json">{!! json_encode($initialItems) !!}</script>
<script id="sale-default-cash-account-id" type="application/json">{{ $defaultCashAccount?->id ?? 'null' }}</script>

@if ($errors->any())
    <div class="sale-form-errors" style="margin:12px 16px 0; padding:10px 14px; border-radius:10px; background:var(--red-100); color:var(--red-600); font-size:13px; font-weight:600;">
        @foreach ($errors->all() as $errorMessage)
            <div>{{ $errorMessage }}</div>
        @endforeach
    </div>
@endif

<datalist id="employees-datalist">
    @foreach ($employeeData as $e)
        <option value="{{ $e['name'] }}">
    @endforeach
</datalist>

<div class="pos-header">
{{--    <div>--}}
{{--        <div class="ttl bn">{{ $sale->exists ? 'বিক্রয় সম্পাদনা' : 'নতুন বিক্রয়' }}</div>--}}
{{--        <div class="ttl en" style="display:none;">{{ $sale->exists ? 'Edit Sale' : 'New Sale' }}</div>--}}
{{--        <div class="meta">--}}
{{--            <span class="bn">ইনভয়েস: </span><span class="en" style="display:none;">Invoice: </span>{{ $sale->invoice_no ?? 'স্বয়ংক্রিয়ভাবে তৈরি হবে' }}--}}
{{--        </div>--}}
{{--    </div>--}}

    @if ($sale->exists)
        <div class="fld">
            <label class="bn">গুদাম</label><label class="en" style="display:none;">Warehouse</label>
            <input type="text" value="{{ $sale->warehouse->name ?? '—' }}" disabled style="background:var(--paper);">
        </div>
        <input type="hidden" name="warehouse_id" value="{{ $sale->warehouse_id }}">
    @else
        <div class="fld">
            <label class="bn">গুদাম</label><label class="en" style="display:none;">Warehouse</label>
            <select onchange="window.location.href = '{{ route('sales.create') }}?warehouse_id=' + this.value;">
                @foreach ($warehouses as $warehouse)
                    <option
                        value="{{ $warehouse->id }}" {{ (string) $warehouseId === (string) $warehouse->id ? 'selected' : '' }}
                        data-text-bn="{{ $warehouse->name }}@if($warehouse->is_default) [ডিফল্ট]@endif @if($warehouse->branch) ({{ $warehouse->branch->name }})@endif"
                        data-text-en="{{ $warehouse->name }}@if($warehouse->is_default) [Default]@endif @if($warehouse->branch) ({{ $warehouse->branch->name }})@endif">
                        {{ $warehouse->name }} @if($warehouse->is_default) [ডিফল্ট] @endif @if($warehouse->branch) ({{ $warehouse->branch->name }}) @endif
                    </option>
                @endforeach
            </select>
        </div>
        <input type="hidden" name="warehouse_id" value="{{ $warehouseId }}">
    @endif

    <div class="fld">
        <label class="bn">তারিখ</label><label class="en" style="display:none;">Date</label>
        <input type="date" name="sale_date" id="sale-date-input" value="{{ old('sale_date', optional($sale->sale_date)->format('Y-m-d') ?? now()->format('Y-m-d')) }}" required>
    </div>

    <a href="{{ route('sales.ledger') }}" class="pos-close" title="Back">&times;</a>
</div>

@error('items') <div class="field-error" style="margin:10px 22px 0;">{{ $message }}</div> @enderror

<div class="pos-body pos-cart-body">
    <div class="pos-catalog">
        <h3><span class="bn">বিক্রি করার জন্য পণ্য নির্বাচন করুন</span><span class="en" style="display:none;">Select products to sell</span></h3>
        <div class="cat-search-row">
            <div class="search-inline">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="#8B978F" stroke-width="2"/><path d="M21 21l-4.3-4.3" stroke="#8B978F" stroke-width="2" stroke-linecap="round"/></svg>
                <input type="text" id="catalog-search" placeholder="Search...">
            </div>
            <div class="search-inline" style="max-width:150px;">
                <input type="text" id="catalog-barcode" placeholder="Barcode" class="bn-ph">
            </div>
            <a href="{{ route('products.create') }}" target="_blank" class="cat-icbtn" title="নতুন পণ্য">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            </a>
            <button type="button" class="cat-icbtn" id="catalog-refresh" title="Refresh">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M4 12a8 8 0 0 1 13.7-5.7L20 8.5M20 4v4.5h-4.5M20 12a8 8 0 0 1-13.7 5.7L4 15.5M4 20v-4.5h4.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
        </div>
        <div id="catalog-list" class="catalog-list"></div>
    </div>

    <div class="pos-cart">
        <div class="cart-head">
            <div class="ct"><span class="bn">পণ্য নির্বাচন করেছেন: (</span><span class="en" style="display:none;">Products selected: (</span><span id="cart-count">0</span>)</div>
            <x-core::button type="button" variant="soft" color="danger" size="sm" icon="trash-2" id="clear-cart-btn">
                <span class="bn">কার্ট খালি করুন</span><span class="en">Clear cart</span>
            </x-core::button>
        </div>
        <div id="cart-list" class="cart-list">
            <div class="cart-empty">
                <div class="cart-empty-icon">
                    <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>
                    <span class="cart-empty-badge">0</span>
                </div>
                <div class="cart-empty-title">
                    <span class="bn">কার্ট খালি রয়েছে</span>
                    <span class="en" style="display:none;">Your cart is empty</span>
                </div>
                <div class="cart-empty-desc">
                    <span class="bn">বিক্রয় তালিকায় যোগ করতে ক্যাটালগ থেকে পণ্য নির্বাচন করুন</span>
                    <span class="en" style="display:none;">Select items from the catalog to add to invoice</span>
                </div>
                <div class="cart-empty-hint">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
                    <span class="bn">ক্যাটালগ থেকে পণ্য যোগ করুন</span>
                    <span class="en" style="display:none;">Choose items from catalog</span>
                </div>
            </div>
        </div>

        <div class="cart-totals" style="display: flex; flex-direction: column; align-items: flex-end;">
            <div id="cart-subtotal-row" style="display: none; justify-content: flex-end; align-items: baseline; gap: 8px; width: 100%; padding: 2px 0 4px;">
                <span class="sum-label bn" style="color:var(--ink-600); font-weight:600; font-size:13px;">সাবটোটাল</span>
                <span class="sum-label en" style="display:none; color:var(--ink-600); font-weight:600; font-size:13px;">Subtotal</span>
                <b id="subtotal-display" style="font-family:'Plus Jakarta Sans','Manrope',sans-serif; font-weight:700; font-size:14px; color:var(--ink-900);">০.০০</b>
            </div>
            <div id="cart-discount-row" style="display: none; justify-content: flex-end; align-items: baseline; gap: 8px; width: 100%; padding: 2px 0 4px;">
                <span class="sum-label bn" style="color:var(--ink-600); font-weight:600; font-size:13px;">পণ্য ছাড়</span>
                <span class="sum-label en" style="display:none; color:var(--ink-600); font-weight:600; font-size:13px;">Product Discount</span>
                <b id="product-discount-display" style="font-family:'Plus Jakarta Sans','Manrope',sans-serif; font-weight:700; font-size:14px; color:var(--red-600);">-৳০.০০</b>
            </div>
            <div id="cart-tax-row" style="display: none; justify-content: flex-end; align-items: baseline; gap: 8px; width: 100%; padding: 2px 0 4px;">
                <span class="sum-label bn" style="color:var(--ink-600); font-weight:600; font-size:13px;">মোট ভ্যাট</span>
                <span class="sum-label en" style="display:none; color:var(--ink-600); font-weight:600; font-size:13px;">Total VAT</span>
                <b id="tax-display" style="font-family:'Plus Jakarta Sans','Manrope',sans-serif; font-weight:700; font-size:14px; color:var(--blue-ink);">৳০.০০</b>
            </div>
            <div class="sum-row total" style="display: flex; justify-content: flex-end; align-items: baseline; gap: 8px; width: 100%; border-bottom: none; padding: 4px 0 10px;">
                <span class="sum-label bn" style="color:var(--ink-900); font-weight:700; font-size:15px;">সর্বমোট</span>
                <span class="sum-label en" style="display:none; color:var(--ink-900); font-weight:700; font-size:15px;">Total Amount</span>
                <b id="total-display" style="font-family:'Plus Jakarta Sans','Manrope',sans-serif; font-weight:800; font-size:20px; color:var(--teal-800);">0.00</b>
            </div>

            <div class="cart-cta" style="display: flex; justify-content: flex-end; width: 100%; margin-top: 6px;">
                <x-core::button
                    type="button"
                    color="primary"
                    size="sm"
                    id="make-sale-btn"
                    icon-after="arrow-right"
                    style="flex: 0 0 auto; height: 38px; font-weight: 700; font-size: 13.5px; padding: 0 22px; justify-content: center;"
                >
                    <span class="bn">পরবর্তী</span><span class="en" style="display:none;">Next</span>
                </x-core::button>
            </div>
        </div>
    </div>
</div>

<div id="hidden-fields-container"></div>
<input type="hidden" name="discount" id="discount-hidden" value="0">
<input type="hidden" name="tax" id="tax-hidden" value="{{ $initialTax }}">
<input type="hidden" name="adjustment" id="adjustment-hidden" value="{{ $initialAdjustment }}">
<div id="hidden-payments-container"></div>

<style>
    #sale-date-wrapper .form-group, #drawer-payment-type-group .form-group {
        margin-top: 0 !important;
    }

    #drawer-amount-input,
    #drawer-cash-amount-input,
    #drawer-bank-amount-input {
        -moz-appearance: textfield;
        appearance: textfield;
    }
    #drawer-amount-input::-webkit-inner-spin-button,
    #drawer-amount-input::-webkit-outer-spin-button,
    #drawer-cash-amount-input::-webkit-inner-spin-button,
    #drawer-cash-amount-input::-webkit-outer-spin-button,
    #drawer-bank-amount-input::-webkit-inner-spin-button,
    #drawer-bank-amount-input::-webkit-outer-spin-button {
        -webkit-appearance: none;
        margin: 0;
    }
</style>

<div class="drawer-backdrop" id="confirmPaymentDrawer">
    <div class="drawer">
        <div class="drawer-head">
            <div class="drawer-title" id="drawer-title-bn">Confirm Payment</div>
            <x-core::button
                type="button"
                variant="ghost"
                size="sm"
                id="drawer-close-btn"
                class="drawer-x"
                icon="x"
                title="বন্ধ করুন"
                style="width: 32px; height: 32px; padding: 0; display: flex; align-items: center; justify-content: center;"
            />
        </div>

        <div class="tx-section" id="drawer-total-banner"
             style="display:none; text-align:center; font-weight:700; margin-bottom:14px;">
            <span class="bn">মোট প্রদেয় </span><span class="en" style="display:none;">Total Payable </span><span
                id="drawer-total-payable">0.00</span>
        </div>
        <div style="display: flex; gap: 10px;">
            <div style="flex: 1; min-width: 0;margin-bottom:6px;" id="sale-date-wrapper">
                <x-core::input
                    type="text"
                    id="drawer-date-display"
                    label="বিক্রির তারিখ"
                    label-en="Sale Date"
                    size="sm"
                    style="margin-top: 0 !important"

                />
            </div>

            <div style="flex: 1; min-width: 0;margin-bottom:6px;" id="drawer-payment-type-group">
                <x-core::select
                    id="drawer-payment-type-select"
                    label="পেমেন্টের মাধ্যম"
                    label-en="Payment Method"
                    size="sm"
                >
                    <option value="cash" {{ $initialPaymentType === 'cash' ? 'selected' : '' }}>নগদ (Cash)</option>
                    <option value="bank" {{ $initialPaymentType === 'bank' ? 'selected' : '' }}>ব্যাংক / MFS (Bank)</option>
                    <option value="both" {{ $initialPaymentType === 'both' ? 'selected' : '' }}>উভয় (ক্যাশ + ব্যাংক)</option>
                </x-core::select>
            </div>
        </div>

        <div style="margin-bottom:14px; display:{{ $initialPaymentType === 'cash' ? 'none' : 'block' }};"
             id="drawer-account-group">
            <x-core::select
                id="drawer-account-select"
                label="পেমেন্ট অ্যাকাউন্ট"
                label-en="Payment Account"
                size="sm"
            >
                @forelse ($bankAccounts as $acc)
                    @php
                        $accNum = $acc->account_number ? ' (' . $acc->account_number . ')' : ($acc->bank_name ? ' (' . $acc->bank_name . ')' : '');
                        $defBadge = $acc->is_default ? ' [ডিফল্ট]' : '';
                        $accTitle = \Illuminate\Support\Str::limit($acc->name . $accNum . $defBadge, 45);
                    @endphp
                    <option value="{{ $acc->id }}"
                            data-type="{{ $acc->type }}"
                            title="{{ $acc->display_name }}"
                            {{ (int) $initialBankAccountId === $acc->id ? 'selected' : '' }}>
                        {{ $accTitle }}
                    </option>
                @empty
                    <option value="">কোনো ব্যাংক বা MFS অ্যাকাউন্ট পাওয়া যায়নি</option>
                @endforelse
            </x-core::select>
        </div>

        <div style="margin-bottom:14px;">
            <x-core::input
                type="text"
                name="note"
                id="drawer-note-input"
                label="মন্তব্য লিখুন"
                label-en="Note"
                size="sm"
                placeholder="ঐচ্ছিক নোট"
                placeholder-en="Optional note"
                :value="$initialNote"
            />
        </div>

        <div style="margin-bottom:14px;">
            <div style="display: flex; align-items: flex-end; gap: 6px;">
                <div style="flex: 1; min-width: 0;">
                    <x-core::select
                        name="customer_id"
                        id="customer-id-select"
                        label="কাস্টমার"
                        label-en="Customer"
                        size="sm"
                        :no-margin="true"
                    >
                        <option value="">-- ওয়াক-ইন গ্রাহক (Walk-in Customer) --</option>
                        <option value="__create_new__" style="font-weight:700; color:var(--teal-800);">+ নতুন গ্রাহক যোগ করুন</option>
                        @foreach ($customers as $customer)
                            @php
                                $cDue = round((float) ($customer->opening_due ?? 0) + (float) ($customer->sales_sum_due_amount ?? 0), 2);
                            @endphp
                            <option value="{{ $customer->id }}"
                                    data-phone="{{ $customer->phone ?? '' }}"
                                    data-address="{{ $customer->address ?? '' }}"
                                    data-due="{{ $cDue }}"
                                    {{ (string) $initialCustomerId === (string) $customer->id ? 'selected' : '' }}>
                                {{ $customer->name }} @if($customer->phone) ({{ $customer->phone }}) @endif
                            </option>
                        @endforeach
                    </x-core::select>
                </div>
                <x-core::button
                    type="button"
                    variant="soft"
                    color="primary"
                    size="sm"
                    icon="plus"
                    class="btn-open-quick-customer"
                    title="নতুন গ্রাহক যোগ করুন"
                    style="height: 32px; width: 32px; padding: 0; display: flex; align-items: center; justify-content: center; flex-shrink: 0;"
                />
            </div>
            @if ($loyaltyActive)
                {{-- A loyalty member's points, shown as soon as they are chosen. --}}
                <div id="loyalty-member-badge" style="display:none; margin-top:8px; padding:8px 10px; border-radius:8px; background:var(--gold-100); border:1px solid var(--border); font-size:12.5px; color:var(--gold-ink);">
                    <div style="display:flex; align-items:center; gap:6px; font-weight:700;">
                        <x-core::icon name="sparkles" size="sm" />
                        <span class="bn">লয়্যালটি সদস্য</span><span class="en" style="display:none;">Loyalty member</span>
                        <span style="margin-left:auto;"><span id="loyalty-badge-points">0</span> <span class="bn">পয়েন্ট</span><span class="en" style="display:none;">pts</span> ≈ ৳<span id="loyalty-badge-value">0.00</span></span>
                    </div>
                    <div id="loyalty-badge-rule" style="font-size:11.5px; color:var(--ink-600); margin-top:2px;"></div>
                </div>
            @endif
        </div>

        <input type="hidden" name="customer_name" id="customer-name-input" value="{{ $initialCustomerName }}">

        <div style="display: flex; gap: 10px; margin-bottom:14px;">
            <div style="flex: 1; min-width: 0;">
                <x-core::input
                    type="text"
                    name="customer_phone"
                    id="customer-phone-input"
                    label="কাস্টমার মোবাইল নম্বর"
                    label-en="Customer Mobile Number"
                    size="sm"
                    placeholder="+88 XXXXXXXXXX"
                    value="{{ $initialCustomerPhone }}"
                />
            </div>
            <div style="flex: 1; min-width: 0;">
                <x-core::input
                    type="text"
                    name="customer_address"
                    id="customer-address-input"
                    label="ঠিকানা"
                    label-en="Address"
                    size="sm"
                    placeholder="ঠিকানা"
                    placeholder-en="Address"
                    value="{{ $initialCustomerAddress }}"
                />
            </div>
        </div>

        <div style="margin-top:16px; margin-bottom:10px;">
            <x-core::toggle
                id="custom-invoice-toggle"
                label="কাস্টম ইনভয়েস নম্বর"
                label-en="Custom Invoice Number"
                size="sm"
                color="primary"
                :checked="(bool) ($initialInvoiceNo && $sale->exists)"
            />
        </div>
        <div style="margin-bottom:14px; display:{{ $initialInvoiceNo && $sale->exists ? 'block' : 'none' }};"
             id="custom-invoice-field">
            <x-core::input
                type="text"
                name="invoice_no"
                id="invoice-no-input"
                label="ইনভয়েস নম্বর"
                label-en="Invoice Number"
                size="sm"
                placeholder="INV-0001"
                value="{{ $initialInvoiceNo }}"
            />
        </div>

        <div style="margin-top:16px; margin-bottom:10px;">
            <x-core::toggle
                id="employee-toggle"
                label="কর্মচারীর তথ্য"
                label-en="Employee Info"
                size="sm"
                color="primary"
                :checked="(bool) $initialEmployeeName"
            />
        </div>
        <div id="employee-fields" style="display:{{ $initialEmployeeName ? 'block' : 'none' }};">
            <div style="display: flex; gap: 10px;">
                <div style="margin-bottom:14px; flex: 1; min-width: 0;">
                    <x-core::input
                        type="text"
                        name="employee_name"
                        id="employee-name-input"
                        label="কর্মচারীর নাম"
                        label-en="Employee Name"
                        size="sm"
                        placeholder="কর্মচারীর নাম"
                        placeholder-en="Employee Name"
                        value="{{ $initialEmployeeName }}"
                        list="employees-datalist"
                    />
                </div>
                <div style="margin-bottom:14px; flex: 1; min-width: 0;">
                    <x-core::input
                        type="text"
                        name="employee_phone"
                        id="employee-phone-input"
                        label="কর্মচারীর মোবাইল নম্বর"
                        label-en="Employee Mobile Number"
                        size="sm"
                        placeholder="+88 XXXXXXXXXX"
                        value="{{ $initialEmployeePhone }}"
                    />
                </div>
            </div>
        </div>

        <!-- Financial Calculation Summary Card -->
        <div
            style="background:var(--paper); border:1px solid var(--border); border-radius:8px; padding:14px; margin-bottom:14px; margin-top:14px;">
            <div
                style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--ink-700);">সাবটোটাল</span>
                <span class="en" style="color:var(--ink-700); display:none;">Subtotal</span>
                <b style="color:var(--ink-900);">৳<span id="drawer-calc-subtotal">0.00</span></b>
            </div>
            <div id="drawer-product-discount-row"
                style="display:none; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--ink-700);">পণ্য ছাড়</span>
                <span class="en" style="color:var(--ink-700); display:none;">Product Discount</span>
                <b style="color:var(--red-600);">-৳<span id="drawer-calc-product-discount">0.00</span></b>
            </div>
            <div
                style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--ink-700);">ডিস্কাউন্ট</span>
                <span class="en" style="color:var(--ink-700); display:none;">Discount</span>
                <div class="disc-row" style="display:inline-flex; align-items:center; border:1px solid var(--border); border-radius:6px; background:var(--card); overflow:hidden;">
                    <input type="number" step="0.01" min="0" id="discount-raw-input" value="{{ (is_numeric($initialDiscount) && (float) $initialDiscount > 0) ? rtrim(rtrim(number_format($initialDiscount, 2, '.', ''), '0'), '.') : '' }}"
                           style="width:75px; text-align:right; border:none; background:transparent; color:var(--ink-900); padding:4px 8px; font-size:13px; font-family:'Noto Sans Bengali','SolaimanLipi',sans-serif; outline:none;">
                    <select id="discount-type-select" style="border:none; border-left:1px solid var(--border); background:var(--paper); color:var(--ink-700); padding:4px 8px; font-size:12px; outline:none; cursor:pointer;">
                        <option value="flat">৳</option>
                        <option value="percent">%</option>
                    </select>
                </div>
            </div>
            <div id="drawer-tax-row"
                style="display:none; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--ink-700);">ভ্যাট (ট্যাক্স)</span>
                <span class="en" style="color:var(--ink-700); display:none;">Tax / VAT</span>
                <b style="color:var(--blue-ink);">৳<span id="drawer-calc-tax">0.00</span></b>
            </div>
            <div
                style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--ink-700);">ডেলিভারী চার্জ</span>
                <span class="en" style="color:var(--ink-700); display:none;">Delivery Charge</span>
                <input type="number" step="0.01" min="0" name="delivery_charge" id="delivery-charge-input" value="{{ rtrim(rtrim(number_format($initialDeliveryCharge, 2, '.', ''), '0'), '.') }}"
                       style="width:90px; text-align:right; border:1px solid var(--border); background:var(--card); color:var(--ink-900); border-radius:6px; padding:4px 8px; font-size:13px; font-family:'Noto Sans Bengali','SolaimanLipi',sans-serif; outline:none;">
            </div>
            <div
                style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--ink-700);">সমন্বয়</span>
                <span class="en" style="color:var(--ink-700); display:none;">Adjustment</span>
                <input type="number" step="0.01" name="adjustment" id="adjustment-input" value="{{ rtrim(rtrim(number_format($initialAdjustment, 2, '.', ''), '0'), '.') }}"
                       style="width:90px; text-align:right; border:1px solid var(--border); background:var(--card); color:var(--ink-900); border-radius:6px; padding:4px 8px; font-size:13px; font-family:'Noto Sans Bengali','SolaimanLipi',sans-serif; outline:none;">
            </div>
            @if ($loyaltyActive)
                <div id="loyalty-redeem-row"
                     style="display:none; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                    <span style="color:var(--ink-700);">
                        <span class="bn">পয়েন্ট রিডিম</span>
                        <span class="en" style="display:none;">Redeem Points</span>
                        <small id="loyalty-balance-note" style="display:block; font-size:11px; color:var(--ink-500);"></small>
                    </span>
                    <input type="number" step="1" min="0" name="loyalty_points" id="loyalty-points-input" value="{{ (int) old('loyalty_points', $sale->loyalty_points_redeemed ?? 0) }}"
                           style="width:90px; text-align:right; border:1px solid var(--border); background:var(--card); color:var(--ink-900); border-radius:6px; padding:4px 8px; font-size:13px; font-family:'Noto Sans Bengali','SolaimanLipi',sans-serif; outline:none;">
                </div>
                <div id="loyalty-discount-row"
                     style="display:none; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                    <span class="bn" style="color:var(--green-600, #16a34a);">পয়েন্ট ছাড়</span>
                    <span class="en" style="color:var(--green-600, #16a34a); display:none;">Points Discount</span>
                    <b style="color:var(--green-600, #16a34a);">-৳<span id="loyalty-discount-display">0.00</span></b>
                </div>
            @endif
            <div id="customer-due-alert"
                 style="display:none; justify-content:space-between; align-items:center; margin-bottom:8px; font-size:13px;">
                <span class="bn" style="color:var(--red-600); font-weight:600;">পূর্ববর্তী মোট বকেয়া</span>
                <span class="en" style="color:var(--red-600); font-weight:600; display:none;">Previous Total Due</span>
                <b style="color:var(--red-600);">৳<span id="total_previous_due_display">0.00</span></b>
                <input type="hidden" id="total_previous_due" value="0">
            </div>
            <div id="collect-previous-due-row" style="display:none; margin-bottom:8px;">
                <x-core::checkbox
                    id="collect-previous-due-toggle"
                    size="sm"
                    label="পূর্বের বকেয়াও এই বিলের সাথে পরিশোধ নিন"
                    label-en="Collect previous due with this bill"
                />
            </div>
            <div
                style="border-top:2px dashed var(--border); margin-top:8px; padding-top:10px; display:flex; justify-content:space-between; align-items:center; font-size:16px; font-weight:700; color:var(--ink-900);">
                <span class="bn">সর্বমোট</span>
                <span class="en" style="display:none;">Grand Total</span>
                <span style="color:#10b981;">৳<span id="grand_total_cost_display">0.00</span></span>
                <input type="hidden" name="grand_total_cost" id="grand_total_cost" value="0">
            </div>
        </div>

        <div style="margin-bottom:14px; display:{{ $initialPaymentType === 'both' ? 'none' : 'block' }};"
             id="drawer-amount-group">
            <x-core::input
                type="number"
                step="0.01"
                min="0"
                id="drawer-amount-input"
                label="গৃহীত অর্থ"
                label-en="Received Amount"
                size="sm"
                style="text-align: right;"
                value="{{ $initialPaymentType === 'bank' ? $initialBankAmount : ($initialPaymentType === 'cash' ? $initialCashAmount : $initialAmount) }}"
                :stepper="false"
            />
            <div id="drawer-single-summary"
                style="display: flex; justify-content: space-between; align-items: center; font-size: 11.5px; margin-top: 6px; padding: 6px 10px; background: var(--paper); border: 1px dashed var(--border); border-radius: 6px;">
                <span style="color: var(--ink-700);">
                    <span class="bn">মোট প্রদান: </span><span class="en" style="display:none;">Total Paid: </span>
                    <strong style="color: var(--teal-800);">৳<span id="drawer-single-total-paid">0.00</span></strong>
                </span>
                <span style="color: var(--ink-700);">
                    <span class="bn">বাকি: </span><span class="en" style="display:none;">Remaining Due: </span>
                    <strong style="color: var(--red-600);">৳<span id="drawer-single-remaining-due">0.00</span></strong>
                </span>
            </div>
        </div>

        <div style="margin-bottom:14px; display:{{ $initialPaymentType === 'both' ? 'block' : 'none' }};"
             id="drawer-both-amount-group">
            <div style="display: flex; gap: 10px;">
                <div style="flex: 1; min-width: 0;">
                    <x-core::input
                        type="number"
                        step="0.01"
                        min="0"
                        id="drawer-cash-amount-input"
                        label="ক্যাশ প্রদান"
                        label-en="Cash Paid"
                        size="sm"
                        style="text-align: right;"
                        value="{{ $initialCashAmount }}"
                        :stepper="false"
                    />
                </div>
                <div style="flex: 1; min-width: 0;">
                    <x-core::input
                        type="number"
                        step="0.01"
                        min="0"
                        id="drawer-bank-amount-input"
                        label="ব্যাংক প্রদান"
                        label-en="Bank Paid"
                        size="sm"
                        style="text-align: right;"
                        value="{{ $initialBankAmount }}"
                        :stepper="false"
                    />
                </div>
            </div>
            <div
                style="display: flex; justify-content: space-between; align-items: center; font-size: 11.5px; margin-top: 6px; padding: 6px 10px; background: var(--paper); border: 1px dashed var(--border); border-radius: 6px;">
                <span style="color: var(--ink-700);">
                    <span class="bn">মোট প্রদান: </span><span class="en" style="display:none;">Total Paid: </span>
                    <strong style="color: var(--teal-800);">৳<span id="drawer-both-total-paid">0.00</span></strong>
                </span>
                <span style="color: var(--ink-700);">
                    <span class="bn">বাকি: </span><span class="en" style="display:none;">Remaining Due: </span>
                    <strong style="color: var(--red-600);">৳<span id="drawer-both-remaining-due">0.00</span></strong>
                </span>
            </div>
        </div>

        <div id="drawer-change-box"
             style="display:none; justify-content:space-between; align-items:center; margin-bottom:14px; padding:10px 12px; background:var(--green-100); border:1px solid var(--green-ic-bg); border-radius:8px; color:var(--green-ink);">
            <span style="font-size:13px; font-weight:600;">
                <span class="bn">গ্রাহককে ফেরত দিন</span><span class="en" style="display:none;">Change to Return</span>
            </span>
            <b style="font-size:18px;">৳<span id="drawer-change-amount">0.00</span></b>
        </div>

        <div style="margin-top:20px;">
            <div id="walkin-due-warning" style="display:none; align-items:center; gap:8px; padding:8px 12px; margin-top:14px; background:var(--red-100); border:1px solid var(--red-200, #fecaca); border-radius:8px; color:var(--red-600); font-size:12px; font-weight:600; margin-bottom: 20px;">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span>
                    <span class="bn">ওয়াক-ইন গ্রাহকের ক্ষেত্রে বাকি বিক্রয় সম্ভব নয়। সম্পূর্ণ মূল্য পরিশোধ করতে হবে অথবা গ্রাহক নির্বাচন করুন।</span>
                    <span class="en" style="display:none;">Walk-in customers cannot have due sales. Full payment is required or select a customer.</span>
                </span>
            </div>
            <div id="drawer-overpayment-warning" style="display:none; align-items:center; gap:8px; padding:8px 12px; margin-top:14px; background:var(--red-100); border:1px solid var(--red-200, #fecaca); border-radius:8px; color:var(--red-600); font-size:12px; font-weight:600; margin-bottom: 14px;">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span>
                    <span class="bn">প্রদেয় টাকার পরিমাণ মোট প্রদেয় (সর্বমোট) এর চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳<span id="overpayment-max-display">0.00</span>)।</span>
                    <span class="en" style="display:none;">Payment amount cannot be greater than the grand total (Maximum: ৳<span id="overpayment-max-display-en">0.00</span>).</span>
                </span>
            </div>

            <x-core::button
                type="button"
                color="primary"
                size="sm"
                id="drawer-save-btn"
                style="width:100%; justify-content:center; height:38px; font-size:13.5px;"
            >
                <span class="bn">দেখে নিন</span><span class="en" style="display:none;">Preview</span>
            </x-core::button>
        </div>
    </div>
</div>

@include('sales::sales._invoice_preview_modal')

<template id="sale-amount-control">
    <x-core::input size="sm" type="number" class="ci-total" label="মোট" label-en="Amount" step="0.01" min="0.01" :no-margin="true" />
    <small class="ci-price-error" style="color:var(--red-600);" hidden>সঠিক বিক্রয় মূল্য ও ছাড় দিন / Enter a positive selling price and valid discount</small>
</template>
<template id="sale-quantity-control">
    <x-core::input size="sm" type="number" class="ci-qty" label="পরিমাণ" label-en="Qty" step="0.000001" min="0.000001" :no-margin="true" />
</template>
<template id="sale-price-control">
    <x-core::input size="sm" type="number" class="ci-price" label="বিক্রয় মূল্য" label-en="Selling Price" step="0.000001" min="0" :no-margin="true" />
</template>

<script>
(function () {
    const productData = JSON.parse(document.getElementById('sale-products-data').textContent);
    let customerData = JSON.parse(document.getElementById('sale-customers-data').textContent);
    const initialItems = JSON.parse(document.getElementById('sale-initial-items').textContent);

    const warrantyUnitLabels = { day: 'দিন', month: 'মাস', year: 'বছর' };
    const warrantyPresets = [
        { n: 7, u: 'day' }, { n: 30, u: 'day' }, { n: 365, u: 'day' },
        { n: 6, u: 'month' }, { n: 1, u: 'year' }, { n: 2, u: 'year' }, { n: 5, u: 'year' }, { n: 10, u: 'year' },
    ];

    let cart = initialItems.map((row) => ({
        productId: row.product_id,
        entryMode: row.entry_mode || 'quantity',
        amount: parseFloat(row.amount) || 0,
        qty: parseFloat(row.qty || row.quantity) || 1,
        unitId: row.unitId || row.unit_id || (productData[row.product_id]?.baseUnitId ?? ''),
        price: parseFloat(row.price || row.unit_price) || 0,
        discountRaw: parseFloat(row.discount) || 0,
        discountType: 'flat',
        barcode: row.barcode || '',
        warrantyExpiresAt: row.warrantyExpiresAt || row.warranty_expires_at || '',
        isWholesale: !!(row.isWholesale || row.is_wholesale),
        manuallyDiscounted: true,
    }));

    function escapeHtml(str) {
        return String(str).replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }

    function fmt(n) {
        return (Math.round(n * 100) / 100).toFixed(2);
    }

    /**
     * Conversion factor of a product's unit (how many base units 1 of this unit is
     * worth), used to rescale the reference/selling price whenever the cart
     * line's unit changes -- e.g. switching "pcs" to a "Box" of 4 should default
     * the price to 4x, not silently keep the pcs price against a box quantity.
     */
    function unitFactor(p, unitId) {
        const u = (p.units || []).find((x) => String(x.id) === String(unitId));
        return u ? (u.factor || 1) : 1;
    }

    function syncEntry(item) {
        item.entryMode = item.entryMode || 'quantity';
        if (item.entryMode === 'amount') {
            item.qty = Number.isFinite(item.price) && item.price > 0
                ? Number((Math.max(0, item.amount || 0) / item.price).toFixed(6)) : 0;
        } else {
            item.amount = Number((item.qty * item.price).toFixed(2));
        }
        const p = productData[item.productId];
        if (p?.hasDiscount && p.discountType === 'flat' && !item.manuallyDiscounted) {
            item.discountRaw = Math.round(p.discountValue * unitFactor(p, item.unitId) * item.qty * 100) / 100;
        }
    }

    function setLineAmount(item, amount) {
        const p = productData[item.productId];
        const isPercent = item.discountType === 'percent' || item.discountType === 'percentage';
        let effectivePrice = item.price;
        let flatDiscount = 0;
        if (isPercent) {
            effectivePrice *= 1 - Math.min(Math.max(item.discountRaw, 0), 100) / 100;
        } else if (p?.hasDiscount && p.discountType === 'flat' && !item.manuallyDiscounted) {
            effectivePrice -= p.discountValue * unitFactor(p, item.unitId);
        } else {
            flatDiscount = Math.max(0, item.discountRaw);
        }
        item.entryMode = 'amount';
        item.amount = effectivePrice > 0
            ? Number(((Math.max(0, amount) + flatDiscount) / effectivePrice * item.price).toFixed(2)) : 0;
        syncEntry(item);
        return Number.isFinite(effectivePrice) && effectivePrice > 0;
    }

    function lineDiscountAmount(item) {
        const gross = item.qty * item.price;
        const isPercent = item.discountType === 'percent' || item.discountType === 'percentage';
        const amount = isPercent ? gross * (item.discountRaw / 100) : item.discountRaw;
        return Math.min(Math.max(amount, 0), gross);
    }

    function lineAmount(item) {
        return (item.qty * item.price) - lineDiscountAmount(item);
    }

    function lineTaxAmount(item) {
        const p = productData[item.productId];
        if (!p || !p.isVat || !(p.vatPercentage > 0)) return 0;
        const net = Math.max(0, lineAmount(item));
        return net * (p.vatPercentage / 100);
    }

    function totalTax() {
        return cart.reduce((sum, item) => sum + lineTaxAmount(item), 0);
    }

    function addDuration(dateStr, amount, unit) {
        const base = dateStr ? new Date(dateStr + 'T00:00:00') : new Date();
        if (unit === 'day') base.setDate(base.getDate() + amount);
        if (unit === 'month') base.setMonth(base.getMonth() + amount);
        if (unit === 'year') base.setFullYear(base.getFullYear() + amount);
        return base.toISOString().slice(0, 10);
    }

    function formatDisplayDate(dateStr) {
        if (!dateStr) return '';
        const d = new Date(dateStr + 'T00:00:00');
        const months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
        const day = d.getDate();
        const suffix = (day % 10 === 1 && day !== 11) ? 'st' : (day % 10 === 2 && day !== 12) ? 'nd' : (day % 10 === 3 && day !== 13) ? 'rd' : 'th';
        return months[d.getMonth()] + ' ' + day + suffix + ', ' + d.getFullYear();
    }

    /* ---------------- Catalog (left pane) ---------------- */
    const catalogList = document.getElementById('catalog-list');
    const catalogSearch = document.getElementById('catalog-search');
    const catalogBarcode = document.getElementById('catalog-barcode');

    function cartQtyFor(productId) {
        return cart.filter((c) => c.productId === productId).reduce((sum, c) => sum + c.qty, 0);
    }

    function renderCatalog() {
        const term = catalogSearch.value.trim().toLowerCase();
        const ids = Object.keys(productData).filter((pid) => {
            if (term === '') return true;
            const p = productData[pid];
            return p.name.toLowerCase().includes(term) || (p.sku || '').toLowerCase().includes(term);
        });

        if (ids.length === 0) {
            catalogList.innerHTML = '<div class="catalog-empty">কোনো পণ্য পাওয়া যায়নি</div>';
            return;
        }

        catalogList.innerHTML = ids.map((pid) => {
            const p = productData[pid];
            const count = cartQtyFor(pid);
            const hasDiscountOffer = p.hasDiscount && p.discountValue > 0;
            const discountBadge = hasDiscountOffer
                ? ' <span style="color:var(--red-600); font-weight:700; font-size:11.5px;">(-' + ((p.discountType === 'percentage' || p.discountType === 'percent') ? p.discountValue + '%' : '৳' + fmt(p.discountValue)) + ')</span>'
                : '';
            return '<div class="catalog-item" data-id="' + pid + '">' +
                '<div class="thumb"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="8" height="8" rx="1.6" stroke="currentColor" stroke-width="1.6"/><rect x="13" y="4" width="8" height="8" rx="1.6" stroke="currentColor" stroke-width="1.6"/><rect x="3" y="14" width="8" height="6" rx="1.6" stroke="currentColor" stroke-width="1.6"/><rect x="13" y="14" width="8" height="6" rx="1.6" stroke="currentColor" stroke-width="1.6"/></svg></div>' +
                '<div class="info"><div class="nm">' + escapeHtml(p.name) + '</div><div class="meta">৳' + fmt(p.price) + discountBadge + ' | স্টক: ' + fmt(p.stock).replace(/\.00$/, '') + '</div></div>' +
                '<div class="add-btn">' +
                    '<button type="button" class="decrease-from-cart-btn" data-id="' + pid + '" title="পরিমাণ হ্রাস করুন"' + (count > 0 ? '' : ' disabled') + '><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/></svg></button>' +
                    (count ? '<span class="count">' + fmt(count).replace(/\.00$/, '') + '</span>' : '') +
                    '<button type="button" class="add-to-cart-btn" data-id="' + pid + '" title="পরিমাণ বৃদ্ধি করুন"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg></button>' +
                '</div>' +
            '</div>';
        }).join('');
    }

    function addToCart(productId) {
        const p = productData[productId];
        if (!p) return;
        const existing = cart.find((c) => String(c.productId) === String(productId));
        if (existing) {
            existing.qty += 1;
            existing.amount = Number((existing.qty * existing.price).toFixed(2));
            if (p.hasDiscount && (p.discountType === 'flat') && !existing.manuallyDiscounted) {
                const factor = unitFactor(p, existing.unitId);
                existing.discountRaw = Math.round(p.discountValue * factor * existing.qty * 100) / 100;
            }
        } else {
            let warrantyExpiresAt = '';
            if (p.hasWarranty && p.warrantyDuration && p.warrantyType) {
                warrantyExpiresAt = addDuration(document.getElementById('sale-date-input').value, p.warrantyDuration, p.warrantyType);
            }
            const isPercent = p.hasDiscount && (p.discountType === 'percentage' || p.discountType === 'percent');
            const initialDiscountType = isPercent ? 'percent' : 'flat';
            const factor = unitFactor(p, p.baseUnitId || '');
            const initialDiscountRaw = p.hasDiscount ? (isPercent ? p.discountValue : Math.round(p.discountValue * factor * 100) / 100) : 0;

            cart.push({
                productId: productId,
                qty: 1,
                unitId: p.baseUnitId || '',
                price: p.price,
                discountRaw: initialDiscountRaw,
                discountType: initialDiscountType,
                barcode: p.barcode || '',
                warrantyExpiresAt: warrantyExpiresAt,
                isWholesale: false,
                manuallyDiscounted: false,
            });
        }
        renderAll();
    }

    function decreaseFromCart(productId) {
        const index = cart.findIndex((c) => String(c.productId) === String(productId));
        if (index === -1) return;

        if (cart[index].qty > 1) {
            cart[index].qty -= 1;
            cart[index].amount = Number((cart[index].qty * cart[index].price).toFixed(2));
            const p = productData[productId];
            if (p && p.hasDiscount && (p.discountType === 'flat') && !cart[index].manuallyDiscounted) {
                const factor = unitFactor(p, cart[index].unitId);
                cart[index].discountRaw = Math.round(p.discountValue * factor * cart[index].qty * 100) / 100;
            }
        } else {
            cart.splice(index, 1);
        }
        renderAll();
    }

    catalogList.addEventListener('click', (e) => {
        const incBtn = e.target.closest('.add-to-cart-btn');
        if (incBtn) {
            addToCart(incBtn.dataset.id);
            return;
        }
        const decBtn = e.target.closest('.decrease-from-cart-btn');
        if (decBtn && !decBtn.disabled) {
            decreaseFromCart(decBtn.dataset.id);
            return;
        }
    });

    catalogSearch.addEventListener('input', renderCatalog);

    catalogBarcode.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const code = catalogBarcode.value.trim();
        if (code === '') return;
        const match = Object.keys(productData).find((pid) => productData[pid].barcode === code);
        if (match) {
            addToCart(match);
            catalogBarcode.value = '';
        } else {
            toast('এই বারকোডে কোনো পণ্য পাওয়া যায়নি', 'No product found for this barcode');
        }
    });

    document.getElementById('catalog-refresh').addEventListener('click', () => {
        catalogSearch.value = '';
        catalogBarcode.value = '';
        renderCatalog();
    });

    /* ---------------- Cart (right pane) ---------------- */
    const cartList = document.getElementById('cart-list');
    const cartCount = document.getElementById('cart-count');

    function renderCart() {
        cartCount.textContent = cart.length;

        if (cart.length === 0) {
            cartList.innerHTML = '<div class="cart-empty">' +
                '<div class="cart-empty-icon">' +
                    '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg>' +
                    '<span class="cart-empty-badge">0</span>' +
                '</div>' +
                '<div class="cart-empty-title">' +
                    '<span class="bn">কার্ট খালি রয়েছে</span>' +
                    '<span class="en" style="display:none;">Your cart is empty</span>' +
                '</div>' +
                '<div class="cart-empty-desc">' +
                    '<span class="bn">বিক্রয় তালিকায় যোগ করতে ক্যাটালগ থেকে পণ্য নির্বাচন করুন</span>' +
                    '<span class="en" style="display:none;">Select items from the catalog to add to invoice</span>' +
                '</div>' +
                '<div class="cart-empty-hint">' +
                    '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>' +
                    '<span class="bn">ক্যাটালগ থেকে পণ্য যোগ করুন</span>' +
                    '<span class="en" style="display:none;">Choose items from catalog</span>' +
                '</div>' +
            '</div>';
            return;
        }

        cartList.innerHTML = cart.map((item, i) => {
            const p = productData[item.productId] || { name: 'Unknown', price: 0, units: [] };
            const factor = unitFactor(p, item.unitId);
            const referenceUnitPrice = (item.isWholesale ? (p.wholesalePrice || p.price) : p.price) * factor;
            const hasBarcode = !!p.hasBarcode;
            const hasWarrantyProduct = !!p.hasWarranty;
            const hasWarranty = !!item.warrantyExpiresAt;
            const warrantyLabel = hasWarranty ? formatDisplayDate(item.warrantyExpiresAt) : '';
            const hasTax = p.isVat && p.vatPercentage > 0;
            const itemTax = lineTaxAmount(item);
            const hasWholesale = p.isWholesale && (p.wholesalePrice > 0 || p.wholesaleMinQty > 0);
            const hasDiscountOffer = p.hasDiscount && p.discountValue > 0;
            const discountLabel = hasDiscountOffer
                ? ((p.discountType === 'percentage' || p.discountType === 'percent') ? p.discountValue + '%' : '৳' + fmt(p.discountValue))
                : '';

            return '<div class="cart-item" data-index="' + i + '">' +
                '<div class="ci-head">' +
                    '<div class="thumb"><svg width="15" height="15" viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="8" height="8" rx="1.6" stroke="currentColor" stroke-width="1.6"/><rect x="13" y="4" width="8" height="8" rx="1.6" stroke="currentColor" stroke-width="1.6"/><rect x="3" y="14" width="8" height="6" rx="1.6" stroke="currentColor" stroke-width="1.6"/><rect x="13" y="14" width="8" height="6" rx="1.6" stroke="currentColor" stroke-width="1.6"/></svg></div>' +
                    '<div class="nm" title="' + escapeHtml(p.name) + '">' + escapeHtml(p.name) + '</div>' +
                    '<div class="ci-head-popovers">' +
                        '<div class="item-popover barcode-popover">' +
                            '<div class="fld"><label class="bn">বারকোড</label><label class="en" style="display:none;">Barcode</label><input type="text" class="ci-barcode-input" value="' + escapeHtml(item.barcode) + '" placeholder="বারকোড স্ক্যান/লিখুন"></div>' +
                        '</div>' +
                    '</div>' +
                    '<div class="ci-actions">' +
                        (hasTax ? '<div class="ci-tax-badge" title="ভ্যাট প্রযোজ্য (' + p.vatPercentage + '%)">' +
                            '<span class="bn">ভ্যাট (' + p.vatPercentage + '%): ৳<span class="ci-item-tax-amt">' + fmt(itemTax) + '</span></span>' +
                            '<span class="en" style="display:none;">Tax (' + p.vatPercentage + '%): ৳<span class="ci-item-tax-amt">' + fmt(itemTax) + '</span></span>' +
                        '</div>' : '') +
                        (hasDiscountOffer ? '<div class="ci-discount-offer-badge" title="ছাড় প্রযোজ্য">' +
                            '<span class="bn">ছাড়: ' + discountLabel + '</span>' +
                            '<span class="en" style="display:none;">Discount: ' + discountLabel + '</span>' +
                        '</div>' : '') +
                        (hasWholesale ? '<label class="ci-wholesale-toggle' + (item.isWholesale ? ' is-active' : '') + '" title="পাইকারি বিক্রয় / Wholesale">' +
                            '<input type="checkbox" class="ci-wholesale-chk" ' + (item.isWholesale ? 'checked' : '') + '>' +
                            '<span class="bn">পাইকারি</span><span class="en" style="display:none;">Wholesale</span>' +
                        '</label>' : '') +
                        (hasBarcode ? '<button type="button" class="barcode-toggle-btn has-value" title="Barcode"><svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M4 5v14M8 5v14M11 5v14M15 5v14M17 5v14M20 5v14" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg></button>' : '') +
                        (hasWarrantyProduct ? '<button type="button" class="warranty-toggle-btn' + (hasWarranty ? ' has-value' : '') + '" title="ওয়ারেন্টি">' +
                            '<svg width="13" height="13" viewBox="0 0 24 24" fill="none">' +
                                '<rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.6"/>' +
                                '<path d="M3 10h18M8 3v4M16 3v4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>' +
                            '</svg>' + (hasWarranty ? '<span class="ci-warranty-label bn">ওয়ারেন্টি</span><span class="ci-warranty-label en" style="display:none;">Warranty</span><span class="ci-warranty-date">' + warrantyLabel + '</span>' : '') +
                        '</button>' : '') +
                        '<button type="button" class="ci-remove" title="Remove">&times;</button>' +
                    '</div>' +
                    (hasWarrantyProduct ? '<div class="warranty-popover">' +
                        '<div class="warranty-title"><span class="bn">ওয়ারেন্টির মেয়াদ</span><span class="en" style="display:none;">Warranty Period</span></div>' +
                        '<div class="warranty-presets">' +
                            warrantyPresets.map((w) => '<button type="button" class="warranty-preset-btn" data-n="' + w.n + '" data-u="' + w.u + '">' + w.n + ' ' + warrantyUnitLabels[w.u] + '</button>').join('') +
                        '</div>' +
                        '<div class="warranty-custom">' +
                            '<input type="number" min="1" class="ci-warranty-custom-n" placeholder="সংখ্যা">' +
                            '<select class="ci-warranty-custom-u"><option value="day">দিন</option><option value="week">সপ্তাহ</option><option value="month" selected>মাস</option><option value="year">বছর</option></select>' +
                        '</div>' +
                        '<button type="button" class="ci-warranty-set-btn warranty-set-main-btn"><span class="bn">সেট করুন</span><span class="en" style="display:none;">Set</span></button>' +
                    '</div>' : '') +
                '</div>' +
                '<div class="ci-grid ci-grid-6">' +
                    '<div class="ci-qty-field"></div>' +
                    '<div><label class="bn">একক</label><label class="en" style="display:none;">Unit</label><select class="ci-unit-select">' +
                        (p.units || []).map((u) => '<option value="' + u.id + '"' + (String(u.id) === String(item.unitId) ? ' selected' : '') + '>' + escapeHtml(u.label) + '</option>').join('') +
                    '</select></div>' +
                    '<div><label class="bn">একক মূল্য</label><label class="en" style="display:none;">Unit Price</label><input type="text" class="ci-unit-price" value="' + fmt(referenceUnitPrice) + '" readonly></div>' +
                    '<div class="ci-price-field"></div>' +
                    '<div><label class="bn">ছাড়</label><label class="en" style="display:none;">Discount</label>' +
                        '<div class="disc-row ci-disc-row">' +
                            '<input type="number" step="0.01" min="0" class="ci-discount-raw" value="' + (item.discountRaw > 0 ? item.discountRaw : '') + '">' +
                            '<select class="ci-discount-type"><option value="flat"' + (item.discountType === 'flat' ? ' selected' : '') + '>৳</option><option value="percent"' + (item.discountType === 'percent' || item.discountType === 'percentage' ? ' selected' : '') + '>%</option></select>' +
                        '</div>' +
                    '</div>' +
                    '<div class="ci-total-field"></div>' +
                '</div>' +
            '</div>';
        }).join('');
        $('#cart-list .cart-item').each(function (i) {
            const item = cart[i];
            const $row = $(this);
            $row.find('.ci-total-field').html($('#sale-amount-control').html());
            $row.find('.ci-total').val(fmt(lineAmount(item)));
            $row.find('.ci-qty-field').html($('#sale-quantity-control').html());
            $row.find('.ci-price-field').html($('#sale-price-control').html());
            $row.find('.ci-qty').val(item.qty);
            $row.find('.ci-price').val(item.price);
            $row.find('.ci-price-error').prop('hidden', item.price > 0);
        });
    }

    $(document).on('input', '#cart-list .ci-total', function () {
        const $row = $(this).closest('.cart-item');
        const item = cart[$row.data('index')];
        const validPrice = setLineAmount(item, parseFloat($(this).val()) || 0);
        $row.find('.ci-price-error').prop('hidden', validPrice);
        $row.find('.ci-qty').val(item.qty);
        $row.find('.ci-discount-raw').val(item.discountRaw > 0 ? item.discountRaw : '');
        $row.find('.ci-item-tax-amt').text(fmt(lineTaxAmount(item)));
        renderHiddenFields();
        recalcGrand();
    });

    function renderHiddenFields() {
        const container = document.getElementById('hidden-fields-container');
        let html = '';
        cart.forEach((item, i) => {
            html += $('<div>').append($('<input>', {type: 'hidden', name: 'items[' + i + '][entry_mode]', value: item.entryMode || 'quantity'}), $('<input>', {type: 'hidden', name: 'items[' + i + '][amount]', value: item.amount || 0})).html();
            html += '<input type="hidden" name="items[' + i + '][product_id]" value="' + item.productId + '">';
            html += '<input type="hidden" name="items[' + i + '][quantity]" value="' + item.qty + '">';
            html += '<input type="hidden" name="items[' + i + '][unit_id]" value="' + (item.unitId || '') + '">';
            html += '<input type="hidden" name="items[' + i + '][unit_price]" value="' + item.price + '">';
            html += '<input type="hidden" name="items[' + i + '][discount]" value="' + fmt(lineDiscountAmount(item)) + '">';
            html += '<input type="hidden" name="items[' + i + '][barcode]" value="' + escapeHtml(item.barcode) + '">';
            html += '<input type="hidden" name="items[' + i + '][warranty_expires_at]" value="' + item.warrantyExpiresAt + '">';
            html += '<input type="hidden" name="items[' + i + '][is_wholesale]" value="' + (item.isWholesale ? '1' : '0') + '">';
        });
        container.innerHTML = html;
    }

    function subtotal() {
        return cart.reduce((sum, item) => sum + lineAmount(item), 0);
    }

    function discountAmount() {
        const raw = parseFloat($('#discount-raw-input').val()) || 0;
        const type = $('#discount-type-select').val() || 'flat';
        return type === 'percent' ? subtotal() * (raw / 100) : raw;
    }

    // Loyalty points: a member can pay part of the bill with points.
    const LOYALTY_URL = @json($loyaltyActive ? route('loyalty.customers.show', ['customer' => '__ID__']) : null);
    const EDITING_SALE_ID = @json($sale->id ?? null);
    let loyaltyInfo = null;

    function loyaltyDiscount(billBeforePoints) {
        if (!loyaltyInfo || !loyaltyInfo.active || !loyaltyInfo.member) {
            return 0;
        }
        const points = Math.max(0, Math.min(parseInt($('#loyalty-points-input').val(), 10) || 0, loyaltyInfo.available));
        const cap = Math.max(billBeforePoints, 0) * loyaltyInfo.max_redeem_percent / 100;
        return Math.min(points * loyaltyInfo.point_value, cap);
    }

    function refreshLoyalty(customerId) {
        if (!LOYALTY_URL) {
            return;
        }
        const cid = parseInt(customerId, 10);
        const hide = function () {
            loyaltyInfo = null;
            $('#loyalty-member-badge, #loyalty-redeem-row, #loyalty-discount-row').hide();
            $('#loyalty-points-input').val(0);
            recalcGrand();
        };
        if (!cid) {
            hide();
            return;
        }
        $.getJSON(LOYALTY_URL.replace('__ID__', cid), { sale_id: EDITING_SALE_ID || '' }, function (data) {
            if (!data.active || !data.member) {
                hide();
                return;
            }

            // Every member sees their points; redeeming needs some to spend.
            $('#loyalty-badge-points').text(data.balance);
            $('#loyalty-badge-value').text(fmt(data.value));
            $('#loyalty-badge-rule').text(data.spend_amount > 0
                ? 'প্রতি ৳' + data.spend_amount + ' কেনাকাটায় ' + data.points_per_spend + ' পয়েন্ট / ' + data.points_per_spend + ' pts per ৳' + data.spend_amount + ' spent'
                : '');
            $('#loyalty-member-badge').show();

            if (data.available <= 0) {
                loyaltyInfo = null;
                $('#loyalty-redeem-row, #loyalty-discount-row').hide();
                $('#loyalty-points-input').val(0);
                recalcGrand();
                return;
            }
            loyaltyInfo = data;
            $('#loyalty-balance-note').text(data.available + ' পয়েন্ট / pts × ৳' + data.point_value);
            $('#loyalty-points-input').attr('max', data.available);
            $('#loyalty-redeem-row').css('display', 'flex');
            recalcGrand();
        });
    }

    function calcGrandTotalCost() {
        const sub = subtotal();
        const discount = Math.min(discountAmount(), sub);
        const tax = totalTax();
        const deliveryCharge = parseFloat($('#delivery-charge-input').val()) || 0;
        const adjustment = parseFloat($('#adjustment-input').val()) || 0;
        const beforePoints = sub - discount + tax + deliveryCharge + adjustment;
        return Math.max(0, beforePoints - loyaltyDiscount(beforePoints) + collectedPreviousDue());
    }

    /**
     * Previous due is part of the payable amount only when the cashier ticks
     * "collect previous due".
     */
    function collectedPreviousDue() {
        if (!$('#collect-previous-due-toggle').is(':checked')) {
            return 0;
        }
        return parseFloat($('#total_previous_due').val()) || 0;
    }

    /**
     * Split what the customer hands over into the amount recorded as paid and
     * the change returned. Change only comes back from cash; a bank or mobile
     * payment can never be more than the payable amount.
     */
    function paymentBreakdown(paymentType, total, cashVal, bankVal) {
        const round2 = (n) => Math.round(n * 100) / 100;
        if (paymentType === 'bank') {
            return { received: bankVal, paid: bankVal, change: 0, cashPaid: 0, bankPaid: bankVal, isOverpaid: round2(bankVal - total) > 0.01 };
        }
        if (paymentType === 'both') {
            const change = Math.max(0, round2(cashVal + bankVal - total));
            const cashPaid = Math.max(0, round2(cashVal - change));
            return { received: cashVal + bankVal, paid: cashPaid + bankVal, change, cashPaid, bankPaid: bankVal, isOverpaid: round2(bankVal - total) > 0.01 };
        }
        const change = Math.max(0, round2(cashVal - total));
        return { received: cashVal, paid: round2(cashVal - change), change, cashPaid: round2(cashVal - change), bankPaid: 0, isOverpaid: false };
    }

    function showChange(change) {
        $('#drawer-change-amount').text(fmt(change));
        $('#drawer-change-box').css('display', change > 0.009 ? 'flex' : 'none');
    }

    let drawerMode = 'cash';
    let amountManuallyEdited = false;
    let bothCashManuallyEdited = false;
    let bothBankManuallyEdited = false;

    function syncPaymentTypeUI(type) {
        if (!type) {
            type = $('#drawer-payment-type-select').val() || 'cash';
        }
        const $accountGroup = $('#drawer-account-group');
        const $amountGroup = $('#drawer-amount-group');
        const $bothGroup = $('#drawer-both-amount-group');

        if (type === 'cash') {
            $accountGroup.slideUp(120);
            $amountGroup.show();
            $bothGroup.hide();
        } else if (type === 'bank') {
            $accountGroup.slideDown(120);
            $amountGroup.show();
            $bothGroup.hide();
        } else if (type === 'both') {
            $accountGroup.slideDown(120);
            $amountGroup.hide();
            $bothGroup.show();
        }
    }

    function isWalkinCustomer() {
        const customerId = $('#customer-id-select').val();
        const phone = $('#customer-phone-input').val() ? $('#customer-phone-input').val().trim() : '';
        const name = $('#customer-name-input').val() ? $('#customer-name-input').val().trim() : '';
        return (!customerId || customerId === '__create_new__') && phone === '' && name === '';
    }

    function checkOverpaymentWarning(isOver, maxTotal) {
        const $overWarning = $('#drawer-overpayment-warning');
        if (isOver) {
            $('#overpayment-max-display').text(fmt(maxTotal));
            $('#overpayment-max-display-en').text(fmt(maxTotal));
            $overWarning.slideDown(120);
            return true;
        } else {
            $overWarning.slideUp(120);
            return false;
        }
    }

    function syncSaveButtonState(isWalkinDue, isOverpaid) {
        if (isWalkinDue || isOverpaid) {
            $('#drawer-save-btn').prop('disabled', true).css('opacity', '0.6').css('cursor', 'not-allowed');
        } else {
            $('#drawer-save-btn').prop('disabled', false).css('opacity', '1').css('cursor', 'pointer');
        }
    }

    function checkWalkinDueWarning(remainingDue) {
        const $warning = $('#walkin-due-warning');
        const isDue = isWalkinCustomer() && remainingDue > 0.01;
        if (isDue) {
            $warning.slideDown(120);
        } else {
            $warning.slideUp(120);
        }
        return isDue;
    }

    function updateBothAmountsSummary() {
        const total = calcGrandTotalCost();
        const cashVal = parseFloat($('#drawer-cash-amount-input').val()) || 0;
        const bankVal = parseFloat($('#drawer-bank-amount-input').val()) || 0;
        const breakdown = paymentBreakdown('both', total, cashVal, bankVal);
        const remainingDue = Math.max(0, total - breakdown.paid);

        $('#drawer-both-total-paid').text(fmt(breakdown.paid));
        $('#drawer-both-remaining-due').text(fmt(remainingDue));
        showChange(breakdown.change);

        const isWalkinDue = checkWalkinDueWarning(remainingDue);
        const isOverpaid = checkOverpaymentWarning(breakdown.isOverpaid, total);
        syncSaveButtonState(isWalkinDue, isOverpaid);
    }

    function updateSingleAmountSummary() {
        const total = calcGrandTotalCost();
        const paymentType = $('#drawer-payment-type-select').val() || 'cash';
        const enteredVal = parseFloat($('#drawer-amount-input').val()) || 0;
        const breakdown = paymentType === 'bank'
            ? paymentBreakdown('bank', total, 0, enteredVal)
            : paymentBreakdown('cash', total, enteredVal, 0);
        const remainingDue = Math.max(0, total - breakdown.paid);

        $('#drawer-single-total-paid').text(fmt(breakdown.paid));
        $('#drawer-single-remaining-due').text(fmt(remainingDue));
        showChange(breakdown.change);

        const isWalkinDue = checkWalkinDueWarning(remainingDue);
        const isOverpaid = checkOverpaymentWarning(breakdown.isOverpaid, total);
        syncSaveButtonState(isWalkinDue, isOverpaid);
    }

    function updateGrandTotalCostDisplay() {
        const grandTotal = calcGrandTotalCost();
        const formatted = fmt(grandTotal);
        const totalProductDiscount = cart.reduce((sum, item) => sum + lineDiscountAmount(item), 0);

        $('#grand_total_cost').val(formatted);
        $('#grand_total_cost_display').text(formatted);
        $('#drawer-calc-subtotal').text(fmt(subtotal() + totalProductDiscount));
        $('#drawer-calc-tax').text(fmt(totalTax()));
        $('#drawer-total-payable').text(formatted);
        $('#drawer-calc-product-discount').text(fmt(totalProductDiscount));

        if (totalProductDiscount > 0) {
            $('#drawer-product-discount-row').css('display', 'flex');
        } else {
            $('#drawer-product-discount-row').hide();
        }

        if (drawerMode === 'cash') {
            if (!amountManuallyEdited) {
                $('#drawer-amount-input').val(formatted);
            }
            if (!bothCashManuallyEdited && !bothBankManuallyEdited) {
                $('#drawer-cash-amount-input').val(formatted);
                $('#drawer-bank-amount-input').val('0.00');
            } else if (!bothBankManuallyEdited && bothCashManuallyEdited) {
                const cashVal = parseFloat($('#drawer-cash-amount-input').val()) || 0;
                $('#drawer-bank-amount-input').val(fmt(Math.max(0, grandTotal - cashVal)));
            } else if (!bothCashManuallyEdited && bothBankManuallyEdited) {
                const bankVal = parseFloat($('#drawer-bank-amount-input').val()) || 0;
                $('#drawer-cash-amount-input').val(fmt(Math.max(0, grandTotal - bankVal)));
            }
        }

        if (($('#drawer-payment-type-select').val() || 'cash') === 'both') {
            updateSingleAmountSummary();
            updateBothAmountsSummary();
        } else {
            updateBothAmountsSummary();
            updateSingleAmountSummary();
        }
    }

    function recalcGrand() {
        const sub = subtotal();
        const discount = Math.min(discountAmount(), sub);
        const tax = totalTax();
        const totalProductDiscount = cart.reduce((sum, item) => sum + lineDiscountAmount(item), 0);
        const deliveryCharge = parseFloat($('#delivery-charge-input').val()) || 0;
        const adjustment = parseFloat($('#adjustment-input').val()) || 0;
        const beforePoints = sub - discount + tax + deliveryCharge + adjustment;
        const pointsDiscount = loyaltyDiscount(beforePoints);
        const total = Math.max(beforePoints - pointsDiscount, 0);

        $('#loyalty-discount-display').text(fmt(pointsDiscount));
        $('#loyalty-discount-row').css('display', pointsDiscount > 0 ? 'flex' : 'none');
        $('#subtotal-display').text('৳' + fmt(sub + totalProductDiscount));
        $('#tax-hidden').val(fmt(tax));
        $('#tax-display').text('৳' + fmt(tax));
        $('#drawer-calc-tax').text(fmt(tax));
        $('#product-discount-display').text('-৳' + fmt(totalProductDiscount));
        $('#adjustment-hidden').val(fmt(adjustment));

        if (cart.length > 0) {
            $('#cart-subtotal-row').css('display', 'flex');
        } else {
            $('#cart-subtotal-row').hide();
        }

        if (totalProductDiscount > 0) {
            $('#cart-discount-row').css('display', 'flex');
        } else {
            $('#cart-discount-row').hide();
        }

        if (tax > 0) {
            $('#cart-tax-row').css('display', 'flex');
            $('#drawer-tax-row').css('display', 'flex');
        } else {
            $('#cart-tax-row').hide();
            $('#drawer-tax-row').hide();
        }

        $('#total-display').text(fmt(total));
        $('#discount-hidden').val(fmt(discount));

        updateGrandTotalCostDisplay();

        return total;
    }

    function renderAll() {
        cart.forEach(syncEntry);
        renderCatalog();
        renderCart();
        renderHiddenFields();
        recalcGrand();
    }

    cartList.addEventListener('click', (e) => {
        const row = e.target.closest('.cart-item');
        if (!row) return;
        const index = parseInt(row.dataset.index, 10);
        const item = cart[index];

        if (e.target.closest('.ci-remove')) {
            cart.splice(index, 1);
            renderAll();
            return;
        }
        if (e.target.closest('.barcode-toggle-btn')) {
            const btn = e.target.closest('.barcode-toggle-btn');
            const warBtn = row.querySelector('.warranty-toggle-btn');
            const bcPopover = row.querySelector('.barcode-popover');
            const isOpen = bcPopover.classList.toggle('open');
            btn.classList.toggle('active', isOpen);
            const warPopoverRef = row.querySelector('.warranty-popover');
            if (warPopoverRef) warPopoverRef.classList.remove('open');
            if (warBtn) warBtn.classList.remove('active');
            if (isOpen) {
                const input = bcPopover.querySelector('.ci-barcode-input');
                if (input) setTimeout(() => input.focus(), 50);
            }
            return;
        }
        if (e.target.closest('.warranty-toggle-btn')) {
            const btn = e.target.closest('.warranty-toggle-btn');
            const bcBtn = row.querySelector('.barcode-toggle-btn');
            const warPopover = row.querySelector('.warranty-popover');
            const isOpen = warPopover.classList.toggle('open');
            btn.classList.toggle('active', isOpen);
            const bcPopoverRef = row.querySelector('.barcode-popover');
            if (bcPopoverRef) bcPopoverRef.classList.remove('open');
            if (bcBtn) bcBtn.classList.remove('active');
            return;
        }
        const presetBtn = e.target.closest('.warranty-preset-btn');
        if (presetBtn && item) {
            item.warrantyExpiresAt = addDuration(document.getElementById('sale-date-input').value, parseInt(presetBtn.dataset.n, 10), presetBtn.dataset.u);
            renderAll();
            return;
        }
        if (e.target.closest('.ci-warranty-set-btn') && item) {
            const n = parseInt(row.querySelector('.ci-warranty-custom-n').value, 10) || 0;
            const u = row.querySelector('.ci-warranty-custom-u').value;
            if (n > 0) {
                item.warrantyExpiresAt = addDuration(document.getElementById('sale-date-input').value, n, u);
                renderAll();
            }
            return;
        }
        if (e.target.closest('.ci-warranty-clear-btn') && item) {
            item.warrantyExpiresAt = '';
            renderAll();
            return;
        }
    });

    cartList.addEventListener('change', (e) => {
        const row = e.target.closest('.cart-item');
        if (!row) return;
        const index = parseInt(row.dataset.index, 10);
        const item = cart[index];
        if (!item) return;

        if (e.target.classList.contains('ci-wholesale-chk')) {
            const isChecked = e.target.checked;
            item.isWholesale = isChecked;
            const p = productData[item.productId];
            const factor = unitFactor(p, item.unitId);
            if (isChecked) {
                const minQty = Math.max(1, p.wholesaleMinQty || 1);
                if (item.qty < minQty) {
                    item.qty = minQty;
                }
                const wholesaleBase = p.wholesalePrice > 0 ? p.wholesalePrice : p.price;
                item.price = Number((wholesaleBase * factor).toFixed(6));
            } else {
                item.qty = 1;
                item.price = Number((p.price * factor).toFixed(6));
            }
            if (p && p.hasDiscount && (p.discountType === 'flat') && !item.manuallyDiscounted) {
                item.discountRaw = Math.round(p.discountValue * factor * item.qty * 100) / 100;
            }
            renderAll();
            return;
        }

        if (e.target.classList.contains('ci-unit-select')) {
            const p = productData[item.productId];
            const factor = unitFactor(p, e.target.value);
            item.unitId = e.target.value;
            const basePrice = item.isWholesale ? (p.wholesalePrice || p.price) : p.price;
            item.price = Number((basePrice * factor).toFixed(6));
            if (p && p.hasDiscount && (p.discountType === 'flat') && !item.manuallyDiscounted) {
                item.discountRaw = Math.round(p.discountValue * factor * item.qty * 100) / 100;
            }
            renderAll();
            return;
        }

        if (e.target.classList.contains('ci-discount-type')) {
            item.entryMode = 'quantity';
            item.discountType = e.target.value;
            item.manuallyDiscounted = true;
            syncEntry(item);
            row.querySelector('.ci-total').value = fmt(lineAmount(item));
            const p = productData[item.productId];
            if (p && p.isVat && p.vatPercentage > 0) {
                const taxEl = row.querySelector('.ci-item-tax-amt');
                if (taxEl) taxEl.textContent = fmt(lineTaxAmount(item));
            }
            renderHiddenFields();
            recalcGrand();
            return;
        }
    });

    $(document).on('input', '#cart-list .ci-qty, #cart-list .ci-price, #cart-list .ci-discount-raw, #cart-list .ci-discount-type, #cart-list .ci-barcode-input', function (e) {
        const row = e.target.closest('.cart-item');
        if (!row) return;
        const index = parseInt(row.dataset.index, 10);
        const item = cart[index];
        if (!item) return;

        if (e.target.classList.contains('ci-qty')) {
            item.entryMode = 'quantity';
            const newQty = parseFloat(e.target.value) || 0;
            const p = productData[item.productId];
            if (item.isWholesale) {
                const minQty = Math.max(1, p.wholesaleMinQty || 1);
                if (newQty < minQty) {
                    item.qty = minQty;
                    e.target.value = minQty;
                    Swal.fire({
                        icon: 'warning',
                        title: 'Minimum quantity',
                        text: 'Quantity set to minimum allowed ' + minQty
                    });
                } else {
                    item.qty = Number(newQty.toFixed(6));
                }
            } else {
                item.qty = Number(newQty.toFixed(6));
            }
            if (p && p.hasDiscount && (p.discountType === 'flat') && !item.manuallyDiscounted) {
                const factor = unitFactor(p, item.unitId);
                item.discountRaw = Math.round(p.discountValue * factor * item.qty * 100) / 100;
                const discInput = row.querySelector('.ci-discount-raw');
                if (discInput) discInput.value = item.discountRaw > 0 ? item.discountRaw : '';
            }
        }
        if (e.target.classList.contains('ci-price')) {
            item.price = Number(Math.max(0, parseFloat(e.target.value) || 0).toFixed(6));
        }
        syncEntry(item);
        if (item.entryMode === 'amount') $(row).find('.ci-qty').val(item.qty);
        $(row).find('.ci-price-error').prop('hidden', item.price > 0);
        if (e.target.classList.contains('ci-discount-raw')) {
            item.entryMode = 'quantity';
            item.discountRaw = parseFloat(e.target.value) || 0;
            item.manuallyDiscounted = true;
            syncEntry(item);
        }
        if (e.target.classList.contains('ci-discount-type')) {
            item.entryMode = 'quantity';
            item.discountType = e.target.value;
            item.manuallyDiscounted = true;
            syncEntry(item);
        }
        if (!e.target.classList.contains('ci-discount-raw')) {
            $(row).find('.ci-discount-raw').val(item.discountRaw > 0 ? item.discountRaw : '');
        }
        if (e.target.classList.contains('ci-barcode-input')) {
            item.barcode = e.target.value;
            const btn = row.querySelector('.barcode-toggle-btn');
            if (btn) btn.classList.toggle('has-value', !!item.barcode);
        }

        if (
            e.target.classList.contains('ci-qty') || e.target.classList.contains('ci-price')
            || e.target.classList.contains('ci-discount-raw') || e.target.classList.contains('ci-discount-type')
        ) {
            row.querySelector('.ci-total').value = fmt(lineAmount(item));
            const p = productData[item.productId];
            if (p && p.isVat && p.vatPercentage > 0) {
                const taxEl = row.querySelector('.ci-item-tax-amt');
                if (taxEl) taxEl.textContent = fmt(lineTaxAmount(item));
            }
        }
        renderHiddenFields();
        recalcGrand();
    });

    $(document).on('click', '#clear-cart-btn', function () {
        if (cart.length === 0) return;
        cart = [];
        renderAll();
    });

    $(document).on('input change', '#discount-raw-input, #discount-type-select, #delivery-charge-input, #adjustment-input, #loyalty-points-input, #total_previous_due', function () {
        recalcGrand();
    });

    $(document).on('change', '#collect-previous-due-toggle', function () {
        recalcGrand();
    });

    $('#drawer-amount-input, #drawer-cash-amount-input, #drawer-bank-amount-input').each(function () {
        this.addEventListener('wheel', function (e) {
            if (document.activeElement === this) {
                e.preventDefault();
            }
        }, { passive: false });
    });

    $(document).on('input', '#drawer-amount-input', function () {
        amountManuallyEdited = true;
        updateSingleAmountSummary();
    });

    $(document).on('input', '#drawer-cash-amount-input', function () {
        bothCashManuallyEdited = true;
        const total = calcGrandTotalCost();
        const cashVal = parseFloat($(this).val()) || 0;
        if (!bothBankManuallyEdited && drawerMode === 'cash') {
            const autoBank = Math.max(0, total - cashVal);
            $('#drawer-bank-amount-input').val(fmt(autoBank));
        }
        updateBothAmountsSummary();
    });

    $(document).on('input', '#drawer-bank-amount-input', function () {
        bothBankManuallyEdited = true;
        const total = calcGrandTotalCost();
        const bankVal = parseFloat($(this).val()) || 0;
        if (!bothCashManuallyEdited && drawerMode === 'cash') {
            const autoCash = Math.max(0, total - bankVal);
            $('#drawer-cash-amount-input').val(fmt(autoCash));
        }
        updateBothAmountsSummary();
    });

    $(document).on('change', '#drawer-payment-type-select', function () {
        const type = $(this).val();
        syncPaymentTypeUI(type);
        const total = calcGrandTotalCost();
        if (drawerMode === 'cash') {
            if (type === 'both') {
                if (!bothCashManuallyEdited && !bothBankManuallyEdited) {
                    $('#drawer-cash-amount-input').val(fmt(total));
                    $('#drawer-bank-amount-input').val('0.00');
                    updateBothAmountsSummary();
                }
            } else {
                if (!amountManuallyEdited) {
                    $('#drawer-amount-input').val(fmt(total));
                }
                updateSingleAmountSummary();
            }
        }
    });

    /* ---------------- Confirm payment drawer ---------------- */
    function openDrawer(mode = 'cash') {
        if (cart.length === 0) {
            toast('কার্টে অন্তত একটি পণ্য যোগ করুন', 'Add at least one product to the cart');
            return;
        }
        drawerMode = mode;
        amountManuallyEdited = false;
        bothCashManuallyEdited = false;
        bothBankManuallyEdited = false;
        recalcGrand();

        $('#drawer-date-display').val($('#sale-date-input').val());

        const currentType = $('#drawer-payment-type-select').val() || 'cash';
        syncPaymentTypeUI(currentType);

        const currentCustomerId = $('#customer-id-select').val();
        updateCustomerDueNotice(currentCustomerId);
        refreshLoyalty(currentCustomerId);

        const total = calcGrandTotalCost();

        if (mode === 'due') {
            if (isWalkinCustomer()) {
                Swal.fire({
                    icon: 'warning',
                    title: 'ওয়াক-ইন গ্রাহকে বাকি সম্ভব নয়',
                    text: 'ওয়াক-ইন গ্রাহকের ক্ষেত্রে বাকি বিক্রয় করা যাবে না। অনুগ্রহ করে গ্রাহক নির্বাচন করুন অথবা সম্পূর্ণ মূল্য পরিশোধ করুন।',
                    confirmButtonText: 'ঠিক আছে',
                });
                return;
            }
            $('#drawer-amount-input').val('0.00');
            $('#drawer-cash-amount-input').val('0.00');
            $('#drawer-bank-amount-input').val('0.00');
            amountManuallyEdited = true;
            bothCashManuallyEdited = true;
            bothBankManuallyEdited = true;
        } else {
            $('#drawer-amount-input').val(fmt(total));
            $('#drawer-cash-amount-input').val(fmt(total));
            $('#drawer-bank-amount-input').val('0.00');
        }

        updateGrandTotalCostDisplay();
        const currentPayType = $('#drawer-payment-type-select').val() || 'cash';
        if (currentPayType === 'both') {
            updateBothAmountsSummary();
        } else {
            updateSingleAmountSummary();
        }
        $('#confirmPaymentDrawer').addClass('open');
    }

    $(document).on('click', '#make-sale-btn, #open-cash-btn', function () {
        openDrawer('cash');
    });

    $(document).on('click', '#open-due-btn', function () {
        if (isWalkinCustomer()) {
            Swal.fire({
                icon: 'warning',
                title: 'ওয়াক-ইন গ্রাহকে বাকি সম্ভব নয়',
                text: 'ওয়াক-ইন গ্রাহকের ক্ষেত্রে বাকি বিক্রয় করা যাবে না। অনুগ্রহ করে গ্রাহক নির্বাচন করুন অথবা সম্পূর্ণ মূল্য পরিশোধ করুন।',
                confirmButtonText: 'ঠিক আছে',
            });
            return;
        }
        openDrawer('due');
    });

    $(document).on('click', '#drawer-close-btn', function () {
        $('#confirmPaymentDrawer').removeClass('open');
    });

    $(document).on('click', '#confirmPaymentDrawer', function (e) {
        if ($(e.target).is('#confirmPaymentDrawer')) {
            $(this).removeClass('open');
        }
    });

    $(document).on('change', '#custom-invoice-toggle', function () {
        if (this.checked) {
            $('#custom-invoice-field').show();
        } else {
            $('#custom-invoice-field').hide();
            $('#invoice-no-input').val('');
        }
    });

    $(document).on('change', '#employee-toggle', function () {
        if (this.checked) {
            $('#employee-fields').show();
        } else {
            $('#employee-fields').hide();
            $('#employee-name-input').val('');
            $('#employee-phone-input').val('');
        }
    });

    /* ---------------- Quick Add Customer Modal ---------------- */
    $(function () {
        const $quickModal = $('#quickCustomerModal');
        if ($quickModal.length && !$quickModal.parent().is('body')) {
            $('body').append($quickModal);
        }
    });

    let lastCustomerId = $('#customer-id-select').val() || '';

    function openQuickCustomerModal() {
        const $modal = $('#quickCustomerModal');
        if ($modal.length && !$modal.parent().is('body')) {
            $('body').append($modal);
        }
        const $form = $('#quick_customer_form');
        if ($form.length && $form[0]) {
            $form[0].reset();
            $form.find('.is-invalid').removeClass('is-invalid');
            $form.find('.dynamic-error').remove();
            $('#quick_customer_opening_due').val('0');
        }
        openModal('quickCustomerModal');
        setTimeout(() => $('#quick_customer_name').focus(), 150);
    }

    function revertCustomerSelectIfNeeded() {
        if ($('#customer-id-select').val() === '__create_new__') {
            $('#customer-id-select').val(lastCustomerId || '');
        }
    }

    $(document).on('click', '.btn-open-quick-customer', function (e) {
        e.preventDefault();
        openQuickCustomerModal();
    });

    $(document).on('click', '#quickCustomerModal .modal-close-btn', function (e) {
        e.preventDefault();
        closeModal('quickCustomerModal');
        revertCustomerSelectIfNeeded();
    });

    $(document).on('click', '#quickCustomerModal', function (e) {
        if ($(e.target).hasClass('modal-backdrop')) {
            closeModal('quickCustomerModal');
            revertCustomerSelectIfNeeded();
        }
    });

    function submitQuickCustomer() {
        const $form = $('#quick_customer_form');
        const $btn = $('#btn-save-quick-customer');
        const url = $form.attr('action') || '{{ route('customers.store') }}';

        $form.find('.is-invalid').removeClass('is-invalid');
        $form.find('.dynamic-error').remove();

        const openingDueVal = parseFloat($('#quick_customer_opening_due').val());
        if (!isNaN(openingDueVal) && openingDueVal < 0) {
            const $field = $('#quick_customer_opening_due');
            $field.addClass('is-invalid');
            const msg = $('body').hasClass('lang-en') ? 'Opening due cannot be negative.' : 'প্রারম্ভিক বাকি ঋণাত্মক হতে পারবে না।';
            $field.closest('.form-group, .field, div').append('<div class="field-error dynamic-error" style="color:var(--red-600); font-size:11.5px; margin-top:3px; font-weight:600;">' + msg + '</div>');
            $field.focus();
            return false;
        }

        $btn.prop('disabled', true);

        $.ajax({
            url: url,
            type: 'POST',
            data: $form.serialize(),
            dataType: 'json',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            success: function (response) {
                $btn.prop('disabled', false);
                if (response.success && response.customer) {
                    const c = response.customer;
                    const due = parseFloat(c.opening_due) || 0;
                    customerData.push({
                        id: c.id,
                        name: c.name,
                        phone: c.phone || '',
                        address: c.address || '',
                        due: due
                    });

                    const phoneTxt = c.phone ? ` (${c.phone})` : '';
                    const $newOption = $('<option></option>')
                        .val(c.id)
                        .attr('data-due', due)
                        .attr('data-phone', c.phone || '')
                        .attr('data-address', c.address || '')
                        .text(c.name + phoneTxt);
                    $('#customer-id-select').append($newOption);
                    $('#customer-id-select').val(c.id);
                    lastCustomerId = c.id;

                    $('#customer-name-input').val(c.name);
                    $('#customer-phone-input').val(c.phone || '');
                    $('#customer-address-input').val(c.address || '');

                    $('#customer-id-select').trigger('change');

                    closeModal('quickCustomerModal');
                    if ($form.length && $form[0]) {
                        $form[0].reset();
                    }
                    toast(response.message || 'গ্রাহক সফলভাবে যোগ করা হয়েছে', 'Customer created successfully');
                }
            },
            error: function (xhr) {
                $btn.prop('disabled', false);
                if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                    $.each(xhr.responseJSON.errors, function (field, messages) {
                        const $field = $form.find('[name="' + field + '"]');
                        if ($field.length) {
                            $field.addClass('is-invalid');
                            const $err = $('<div class="field-error dynamic-error" style="color:var(--red-600); font-size:11.5px; margin-top:3px; font-weight:600;">' + messages[0] + '</div>');
                            $field.closest('.form-group, .field, div').append($err);
                        }
                    });
                } else {
                    toast('গ্রাহক যোগ করতে সমস্যা হয়েছে', 'Failed to create customer');
                }
            }
        });
    }

    $(document).on('click', '#btn-save-quick-customer', function (e) {
        e.preventDefault();
        e.stopPropagation();
        submitQuickCustomer();
        return false;
    });

    $(document).on('submit', '#quick_customer_form', function (e) {
        e.preventDefault();
        e.stopPropagation();
        submitQuickCustomer();
        return false;
    });

    $(document).on('keydown', '#quick_customer_form input', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            e.stopPropagation();
            submitQuickCustomer();
            return false;
        }
    });

    function updateCustomerDueNotice(customerId) {
        const $alertEl = $('#customer-due-alert');
        const cid = parseInt(customerId, 10);
        const $collectRow = $('#collect-previous-due-row');
        const previousCustomerId = $alertEl.data('customerId');
        $alertEl.data('customerId', cid || null);
        if (previousCustomerId !== (cid || null)) {
            $('#collect-previous-due-toggle').prop('checked', false);
        }

        if (!cid) {
            $alertEl.hide();
            $collectRow.hide();
            $('#total_previous_due').val('0');
            $('#total_previous_due_display').text('0.00');
            updateGrandTotalCostDisplay();
            return;
        }

        const match = customerData.find((c) => c.id === cid);
        let due = 0;
        if (match && match.due !== undefined) {
            due = parseFloat(match.due) || 0;
        } else {
            const selectedOpt = $('#customer-id-select option[value="' + cid + '"]');
            if (selectedOpt.length && selectedOpt.attr('data-due') !== undefined) {
                due = parseFloat(selectedOpt.attr('data-due')) || 0;
            }
        }

        const formattedDue = fmt(due);
        $('#total_previous_due').val(due > 0 ? due : 0);
        $('#total_previous_due_display').text(formattedDue);

        if (due > 0) {
            $alertEl.css('display', 'flex');
            $collectRow.show();
        } else {
            $alertEl.hide();
            $collectRow.hide();
            $('#collect-previous-due-toggle').prop('checked', false);
        }

        updateGrandTotalCostDisplay();
    }

    $(document).on('change', '#customer-id-select', function () {
        const val = $(this).val();
        if (val === '__create_new__') {
            openQuickCustomerModal();
            return;
        }
        lastCustomerId = val;
        const cid = parseInt(val, 10);
        const match = customerData.find((c) => c.id === cid);
        const $selectedOpt = $(this).find('option:selected');

        const name = match ? match.name : ($selectedOpt.length && cid ? $selectedOpt.text().split(' (')[0].trim() : '');
        const phone = match ? (match.phone || '') : ($selectedOpt.data('phone') || '');
        const address = match ? (match.address || '') : ($selectedOpt.data('address') || '');

        $('#customer-name-input').val(name);
        $('#customer-phone-input').val(phone);
        $('#customer-address-input').val(address);

        updateCustomerDueNotice(val);
        refreshLoyalty(val);

        const currentPayType = $('#drawer-payment-type-select').val() || 'cash';
        if (currentPayType === 'both') {
            updateBothAmountsSummary();
        } else {
            updateSingleAmountSummary();
        }
    });

    $(document).on('input', '#customer-phone-input, #customer-name-input', function () {
        const currentPayType = $('#drawer-payment-type-select').val() || 'cash';
        if (currentPayType === 'both') {
            updateBothAmountsSummary();
        } else {
            updateSingleAmountSummary();
        }
    });

    /* ---------------- Quick Add Customer Modal & Invoice Preview Modal ---------------- */
    $(function () {
        const $quickModal = $('#quickCustomerModal');
        if ($quickModal.length && !$quickModal.parent().is('body')) {
            $('body').append($quickModal);
        }

        const $previewModal = $('#saleInvoicePreviewModal');
        if ($previewModal.length && !$previewModal.parent().is('body')) {
            $('body').append($previewModal);
        }
    });

    const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
    const BN_MONTHS = ['', 'জানু', 'ফেব্রু', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্ট', 'অক্টো', 'নভে', 'ডিসে'];
    const BN_WORDS = {
        0: 'শূন্য', 1: 'এক', 2: 'দুই', 3: 'তিন', 4: 'চার', 5: 'পাঁচ', 6: 'ছয়', 7: 'সাত', 8: 'আট', 9: 'নয়',
        10: 'দশ', 11: 'এগারো', 12: 'বারো', 13: 'তেরো', 14: 'চৌদ্দ', 15: 'পনেরো', 16: 'ষোলো', 17: 'সতেরো', 18: 'আঠারো', 19: 'উনিশ',
        20: 'বিশ', 21: 'একুশ', 22: 'বাইশ', 23: 'তেইশ', 24: 'চব্বিশ', 25: 'পঁচিশ', 26: 'ছাব্বিশ', 27: 'সাতাশ', 28: 'আঠাশ', 29: 'উনত্রিশ',
        30: 'ত্রিশ', 31: 'একত্রিশ', 32: 'বত্রিশ', 33: 'তেত্রিশ', 34: 'চৌত্রিশ', 35: 'পঁয়ত্রিশ', 36: 'ছত্রিশ', 37: 'সাঁইত্রিশ', 38: 'আটত্রিশ', 39: 'উনচল্লিশ',
        40: 'চল্লিশ', 41: 'একচল্লিশ', 42: 'বিয়াল্লিশ', 43: 'তেতাল্লিশ', 44: 'চুয়াল্লিশ', 45: 'পঁয়তাল্লিশ', 46: 'ছেচল্লিশ', 47: 'সাতচল্লিশ', 48: 'আটচল্লিশ', 49: 'উনপঞ্চাশ',
        50: 'পঞ্চাশ', 51: 'একান্ন', 52: 'বায়ান্ন', 53: 'তিপ্পান্ন', 54: 'চুয়ান্ন', 55: 'পঞ্চান্ন', 56: 'ছাপ্পান্ন', 57: 'সাতান্ন', 58: 'আটান্ন', 59: 'উনষাট',
        60: 'ষাট', 61: 'একষট্টি', 62: 'বাষট্টি', 63: 'তেষট্টি', 64: 'চৌষট্টি', 65: 'পঁয়ষট্টি', 66: 'ছেষট্টি', 67: 'সাতষট্টি', 68: 'আটষট্টি', 69: 'উনসত্তর',
        70: 'সত্তর', 71: 'একাত্তর', 72: 'বাহাত্তর', 73: 'তিয়াত্তর', 74: 'চুয়াত্তর', 75: 'পঁচাত্তর', 76: 'ছিয়াত্তর', 77: 'সাতাত্তর', 78: 'আটাত্তর', 79: 'উনাশি',
        80: 'আশি', 81: 'একাশি', 82: 'বিরাশি', 83: 'তিরাশি', 84: 'চুরাশি', 85: 'পঁচাশি', 86: 'ছিয়াশি', 87: 'সাতাশি', 88: 'আটাশি', 89: 'ঊননব্বই',
        90: 'নব্বই', 91: 'একানব্বই', 92: 'বানব্বই', 93: 'তিরানব্বই', 94: 'চুরানব্বই', 95: 'পঁচানব্বই', 96: 'ছিয়ানব্বই', 97: 'সাতানব্বই', 98: 'আটানব্বই', 99: 'নিরানব্বই'
    };

    function toBn(val) {
        if (val === null || val === undefined || val === '') return '';
        return String(val).replace(/\d/g, (d) => BN_DIGITS[d]);
    }

    function convertIntToBnWords(number) {
        if (!number || number <= 0) return '';
        let parts = [];
        if (number >= 10000000) {
            let crore = Math.floor(number / 10000000);
            parts.push(convertIntToBnWords(crore) + ' কোটি');
            number %= 10000000;
        }
        if (number >= 100000) {
            let lakh = Math.floor(number / 100000);
            parts.push((BN_WORDS[lakh] || lakh) + ' লক্ষ');
            number %= 100000;
        }
        if (number >= 1000) {
            let thousand = Math.floor(number / 1000);
            parts.push((BN_WORDS[thousand] || thousand) + ' হাজার');
            number %= 1000;
        }
        if (number >= 100) {
            let hundred = Math.floor(number / 100);
            parts.push((BN_WORDS[hundred] || hundred) + ' শত');
            number %= 100;
        }
        if (number > 0) {
            parts.push(BN_WORDS[number] || number);
        }
        return parts.join(' ');
    }

    function toBnWords(amount) {
        let val = Math.round((parseFloat(amount) || 0) * 100) / 100;
        if (val === 0) return 'শূন্য টাকা';
        let abs = Math.abs(val);
        let whole = Math.floor(abs);
        let fraction = Math.round((abs - whole) * 100);
        if (fraction === 100) {
            whole += 1;
            fraction = 0;
        }
        let words = convertIntToBnWords(whole);
        let res = words ? words + ' টাকা' : '';
        if (fraction > 0) {
            let fracWords = BN_WORDS[fraction] || convertIntToBnWords(fraction);
            res = (res ? res + ' ' : '') + fracWords + ' পয়সা';
        }
        return val < 0 ? 'মাইনাস ' + res : res;
    }

    function formatBnDateTime(dateStr) {
        if (!dateStr) return '—';
        const d = new Date(dateStr + (dateStr.includes('T') ? '' : 'T' + new Date().toTimeString().slice(0, 8)));
        const now = new Date();
        const day = String(d.getDate()).padStart(2, '0');
        const month = BN_MONTHS[d.getMonth() + 1] || (d.getMonth() + 1);
        const year = toBn(d.getFullYear());
        let hours = now.getHours();
        const ampm = hours >= 12 ? 'PM' : 'AM';
        hours = hours % 12 || 12;
        const timeHour = toBn(String(hours).padStart(2, '0'));
        const timeMin = toBn(String(now.getMinutes()).padStart(2, '0'));
        return `${toBn(day)} ${month} ${year}, ${timeHour}:${timeMin} ${ampm}`;
    }

    function buildSalePaymentsToSubmit() {
        const total = calcGrandTotalCost();
        const paymentType = $('#drawer-payment-type-select').val() || 'cash';
        const defaultCashAccountId = document.getElementById('sale-default-cash-account-id') ? JSON.parse(document.getElementById('sale-default-cash-account-id').textContent) : null;

        const accountSelect = document.getElementById('drawer-account-select');
        const selectedOpt = accountSelect && accountSelect.selectedIndex >= 0 ? accountSelect.options[accountSelect.selectedIndex] : null;
        const selectedBankAccountId = selectedOpt ? selectedOpt.value : null;
        const selectedAccountType = selectedOpt ? selectedOpt.getAttribute('data-type') : 'bank';
        const bankMethod = selectedAccountType === 'mfs' ? 'mobile_banking' : 'bank';

        let paymentsToSubmit = [];
        let enteredTotalPayment = 0;
        let receivedAmount = 0;
        let changeAmount = 0;

        if (paymentType === 'cash') {
            let amount = parseFloat($('#drawer-amount-input').val()) || 0;
            if (drawerMode === 'cash' && amount <= 0 && !amountManuallyEdited) amount = total;
            const breakdown = paymentBreakdown('cash', total, Math.max(0, amount), 0);
            enteredTotalPayment = breakdown.paid;
            receivedAmount = breakdown.received;
            changeAmount = breakdown.change;
            if (breakdown.cashPaid > 0) {
                paymentsToSubmit.push({
                    account_id: defaultCashAccountId || '',
                    method: 'cash',
                    amount: fmt(breakdown.cashPaid),
                });
            }
        } else if (paymentType === 'bank') {
            let amount = parseFloat($('#drawer-amount-input').val()) || 0;
            if (drawerMode === 'cash' && amount <= 0 && !amountManuallyEdited) amount = total;
            enteredTotalPayment = amount;
            receivedAmount = amount;
            if (amount > 0) {
                paymentsToSubmit.push({
                    account_id: selectedBankAccountId || '',
                    method: bankMethod,
                    amount: fmt(amount),
                });
            }
        } else if (paymentType === 'both') {
            let cashAmount = parseFloat($('#drawer-cash-amount-input').val()) || 0;
            let bankAmount = parseFloat($('#drawer-bank-amount-input').val()) || 0;
            cashAmount = Math.max(0, cashAmount);
            bankAmount = Math.max(0, bankAmount);
            const breakdown = paymentBreakdown('both', total, cashAmount, bankAmount);
            enteredTotalPayment = breakdown.paid;
            receivedAmount = breakdown.received;
            changeAmount = breakdown.change;

            if (breakdown.cashPaid > 0) {
                paymentsToSubmit.push({
                    account_id: defaultCashAccountId || '',
                    method: 'cash',
                    amount: fmt(breakdown.cashPaid),
                });
            }
            if (bankAmount > 0) {
                paymentsToSubmit.push({
                    account_id: selectedBankAccountId || '',
                    method: bankMethod,
                    amount: fmt(bankAmount),
                });
            }
        }

        return { total, enteredTotalPayment, paymentsToSubmit, receivedAmount, changeAmount };
    }

    function renderSaleInvoicePreview() {
        const { total, paymentsToSubmit, receivedAmount, changeAmount } = buildSalePaymentsToSubmit();
        const totalPaid = paymentsToSubmit.reduce((sum, p) => sum + parseFloat(p.amount || 0), 0);
        const sub = subtotal();
        const disc = discountAmount();
        const prodDisc = cart.reduce((sum, item) => sum + lineDiscountAmount(item), 0);
        const tax = totalTax();
        const delCharge = parseFloat($('#delivery-charge-input').val()) || 0;
        const adj = parseFloat($('#adjustment-input').val()) || 0;
        const prevDue = parseFloat($('#total_previous_due').val()) || 0;
        const billTotal = total - collectedPreviousDue();
        const curDue = Math.max(0, billTotal - totalPaid);
        const totalCustomerDue = Math.max(0, prevDue + billTotal - totalPaid);

        const customerId = $('#customer-id-select').val();
        const custName = $('#customer-name-input').val() ? $('#customer-name-input').val().trim() : '';
        const custPhone = $('#customer-phone-input').val() ? $('#customer-phone-input').val().trim() : '';
        const custAddr = $('#customer-address-input').val() ? $('#customer-address-input').val().trim() : '';

        const displayCustName = custName || (customerId && customerId !== '__create_new__' ? $('#customer-id-select option:selected').text().split(' (')[0].trim() : 'ওয়াক-ইন গ্রাহক');
        const displayCustPhone = custPhone || '—';
        const displayCustAddr = custAddr || '—';

        const customInvChecked = $('#custom-invoice-toggle').is(':checked');
        const invoiceNoVal = customInvChecked && $('#invoice-no-input').val().trim() ? $('#invoice-no-input').val().trim() : 'স্বয়ংক্রিয়ভাবে তৈরি হবে';

        const saleDateVal = $('#sale-date-input').val() || new Date().toISOString().slice(0, 10);
        const formattedDate = formatBnDateTime(saleDateVal);
        const currentDateTimeStr = formatBnDateTime(new Date().toISOString().slice(0, 10));

        const empName = $('#employee-name-input').val() ? $('#employee-name-input').val().trim() : '{{ auth()->user()?->name ?? 'অ্যাডমিন' }}';

        // 1. Standard Layout Fields
        $('#sale-preview-customer-name').text(displayCustName);
        $('#sale-preview-customer-phone').text(displayCustPhone);
        $('#sale-preview-customer-address').text(displayCustAddr);
        $('#sale-preview-seller-name').text(empName);
        $('#sale-preview-invoice-no').text(invoiceNoVal.startsWith('#') ? invoiceNoVal : '#' + invoiceNoVal);
        $('#sale-preview-date').text(formattedDate);
        $('#sale-preview-print-time').text(currentDateTimeStr);

        let itemsHtml = '';
        let totalQty = 0;
        cart.forEach((item, idx) => {
            const p = productData[item.productId] || { name: 'Unknown', price: 0, units: [] };
            const u = (p.units || []).find((x) => String(x.id) === String(item.unitId));
            const unitName = u ? u.label.split(' (')[0] : 'পিছ';
            const lineTot = lineAmount(item);
            totalQty += item.qty;

            let extraMeta = [];
            if (item.barcode || p.barcode) extraMeta.push('বারকোড : ' + (item.barcode || p.barcode));
            if (p.sku) extraMeta.push('SKU : ' + p.sku);
            const metaStr = extraMeta.length ? `<div style="font-size:10px; color:#64748b; margin-top:2px;">${escapeHtml(extraMeta.join(' · '))}</div>` : '';

            itemsHtml += `
                <tr>
                    <td style="border-right:1px solid #94a3b8 !important; border-bottom:1px solid #94a3b8 !important; padding:6px 2px; text-align:center; vertical-align:middle;">${toBn(idx + 1)}.</td>
                    <td class="col-product-name" style="border-right:1px solid #94a3b8 !important; border-bottom:1px solid #94a3b8 !important; padding:6px 8px; text-align:left; vertical-align:middle; white-space:normal !important; word-break:break-word;">
                        <div class="product-title" style="font-weight:600; color:#0f172a; line-height:1.4;">${escapeHtml(p.name)}</div>
                        ${metaStr}
                    </td>
                    <td style="border-right:1px solid #94a3b8 !important; border-bottom:1px solid #94a3b8 !important; padding:6px 2px; text-align:center; vertical-align:middle; white-space:nowrap;">${toBn(item.qty)}</td>
                    <td style="border-right:1px solid #94a3b8 !important; border-bottom:1px solid #94a3b8 !important; padding:6px 2px; text-align:center; vertical-align:middle; white-space:nowrap;">${escapeHtml(unitName)}</td>
                    <td style="border-right:1px solid #94a3b8 !important; border-bottom:1px solid #94a3b8 !important; padding:6px 4px; text-align:right; vertical-align:middle; white-space:nowrap;">${toBn(fmt(item.price))}</td>
                    <td style="border-bottom:1px solid #94a3b8 !important; padding:6px 4px; text-align:right; vertical-align:middle; white-space:nowrap;">${toBn(fmt(lineTot))}</td>
                </tr>
            `;
        });
        $('#sale-preview-items-body').html(itemsHtml);
        $('#sale-preview-total-qty').text(toBn(fmt(totalQty)));
        $('#sale-preview-table-subtotal').text(toBn(fmt(sub + prodDisc)));

        $('#sale-preview-subtotal').text('৳' + toBn(fmt(sub + prodDisc)));
        if (prodDisc > 0) {
            $('#sale-preview-product-discount').text('৳' + toBn(fmt(prodDisc)));
            $('#sale-preview-product-discount-row').css('display', 'flex');
        } else {
            $('#sale-preview-product-discount-row').hide();
        }

        if (disc > 0) {
            $('#sale-preview-discount').text('৳' + toBn(fmt(disc)));
            $('#sale-preview-discount-row').css('display', 'flex');
        } else {
            $('#sale-preview-discount-row').hide();
        }

        if (tax > 0) {
            $('#sale-preview-tax').text('৳' + toBn(fmt(tax)));
            $('#sale-preview-tax-row').css('display', 'flex');
        } else {
            $('#sale-preview-tax-row').hide();
        }

        if (delCharge > 0) {
            $('#sale-preview-delivery').text('৳' + toBn(fmt(delCharge)));
            $('#sale-preview-delivery-row').css('display', 'flex');
        } else {
            $('#sale-preview-delivery-row').hide();
        }

        if (adj !== 0) {
            $('#sale-preview-adjustment-lbl').text(adj > 0 ? '(+) সমন্বয়' : '(-) সমন্বয়');
            $('#sale-preview-adjustment').text('৳' + toBn(fmt(Math.abs(adj))));
            $('#sale-preview-adjustment-row').css('display', 'flex');
        } else {
            $('#sale-preview-adjustment-row').hide();
        }

        $('#sale-preview-grand-total').text('৳' + toBn(fmt(total)));
        $('#sale-preview-paid').text('৳' + toBn(fmt(totalPaid)));
        $('#sale-preview-received').text('৳' + toBn(fmt(receivedAmount)));
        $('#sale-preview-change').text('৳' + toBn(fmt(changeAmount)));
        $('.sale-preview-change-tr').toggle(changeAmount > 0);
        $('#sale-preview-due').text('৳' + toBn(fmt(curDue)));
        if (curDue > 0) {
            $('#sale-preview-due').css('color', '#dc2626');
        } else {
            $('#sale-preview-due').css('color', '#0f172a');
        }

        if (customerId && customerId !== '__create_new__') {
            $('#sale-preview-due-box').show();
            $('#sale-preview-prev-due').text('৳' + toBn(fmt(prevDue)));
            $('#sale-preview-current-due').text('৳' + toBn(fmt(curDue)));
            $('#sale-preview-total-customer-due').text('৳' + toBn(fmt(totalCustomerDue)));
        } else {
            $('#sale-preview-due-box').hide();
        }

        $('#sale-preview-amount-words').text(toBnWords(total));

        // 2. Thermal Layout Fields (if present)
        $('#sale-thermal-preview-invoice-no').text(invoiceNoVal);
        $('#sale-thermal-preview-date').text(formattedDate);
        $('#sale-thermal-preview-customer-name').text(displayCustName);
        if (custPhone) {
            $('#sale-thermal-preview-customer-phone').text(custPhone);
            $('#sale-thermal-preview-customer-phone-wrap').show();
        } else {
            $('#sale-thermal-preview-customer-phone-wrap').hide();
        }
        if (custAddr) {
            $('#sale-thermal-preview-customer-address').text(custAddr);
            $('#sale-thermal-preview-customer-addr-wrap').show();
        } else {
            $('#sale-thermal-preview-customer-addr-wrap').hide();
        }
        $('#sale-thermal-preview-seller-name').text(empName);

        let thermalItemsHtml = '';
        cart.forEach((item) => {
            const p = productData[item.productId] || { name: 'Unknown', price: 0, units: [] };
            const u = (p.units || []).find((x) => String(x.id) === String(item.unitId));
            const unitName = u ? u.label.split(' (')[0] : 'পিছ';
            const lineTot = lineAmount(item);

            thermalItemsHtml += `
                <tr>
                    <td style="padding:3px 2px; vertical-align:top; text-align:left;">
                        <div style="font-weight:600;">${escapeHtml(p.name)}</div>
                        ${item.barcode ? `<div style="font-size:8px; color:#555;">${escapeHtml(item.barcode)}</div>` : ''}
                    </td>
                    <td style="padding:3px 2px; vertical-align:top; text-align:center; white-space:nowrap;">${toBn(item.qty)} ${escapeHtml(unitName)}</td>
                    <td style="padding:3px 2px; vertical-align:top; text-align:right; white-space:nowrap;">${toBn(fmt(item.price))}</td>
                    <td style="padding:3px 2px; vertical-align:top; text-align:right; white-space:nowrap;">${toBn(fmt(lineTot))}</td>
                </tr>
            `;
        });
        $('#sale-thermal-preview-items-body').html(thermalItemsHtml);

        $('#sale-thermal-preview-subtotal').text('৳' + toBn(fmt(sub + prodDisc)));
        if (prodDisc > 0) {
            $('#sale-thermal-preview-product-discount').text('৳' + toBn(fmt(prodDisc)));
            $('#sale-thermal-preview-product-discount-row').css('display', 'flex');
        } else {
            $('#sale-thermal-preview-product-discount-row').hide();
        }
        if (disc > 0) {
            $('#sale-thermal-preview-discount').text('৳' + toBn(fmt(disc)));
            $('#sale-thermal-preview-discount-row').css('display', 'flex');
        } else {
            $('#sale-thermal-preview-discount-row').hide();
        }
        if (tax > 0) {
            $('#sale-thermal-preview-tax').text('৳' + toBn(fmt(tax)));
            $('#sale-thermal-preview-tax-row').css('display', 'flex');
        } else {
            $('#sale-thermal-preview-tax-row').hide();
        }
        if (delCharge > 0) {
            $('#sale-thermal-preview-delivery').text('৳' + toBn(fmt(delCharge)));
            $('#sale-thermal-preview-delivery-row').css('display', 'flex');
        } else {
            $('#sale-thermal-preview-delivery-row').hide();
        }
        if (adj !== 0) {
            $('#sale-thermal-preview-adjustment-lbl').text(adj > 0 ? '(+) সমন্বয়:' : '(-) সমন্বয়:');
            $('#sale-thermal-preview-adjustment').text('৳' + toBn(fmt(Math.abs(adj))));
            $('#sale-thermal-preview-adjustment-row').css('display', 'flex');
        } else {
            $('#sale-thermal-preview-adjustment-row').hide();
        }

        $('#sale-thermal-preview-grand-total').text('৳' + toBn(fmt(total)));
        $('#sale-thermal-preview-paid').text('৳' + toBn(fmt(totalPaid)));
        $('#sale-thermal-preview-received').text('৳' + toBn(fmt(receivedAmount)));
        $('#sale-thermal-preview-change').text('৳' + toBn(fmt(changeAmount)));
        $('.sale-preview-change-row').css('display', changeAmount > 0 ? 'flex' : 'none');
        $('#sale-thermal-preview-due').text('৳' + toBn(fmt(curDue)));

        if (customerId && customerId !== '__create_new__') {
            $('#sale-thermal-preview-due-box').show();
            $('#sale-thermal-preview-prev-due').text('৳' + toBn(fmt(prevDue)));
            $('#sale-thermal-preview-total-due').text('৳' + toBn(fmt(totalCustomerDue)));
        } else {
            $('#sale-thermal-preview-due-box').hide();
        }
    }

    $(document).on('click', '#drawer-save-btn', function () {
        if (cart.length === 0) {
            toast('কার্টে অন্তত একটি পণ্য যোগ করুন', 'Add at least one product to the cart');
            return;
        }

        const belowMinimumLine = cart.find((item) => {
            const p = productData[item.productId];
            const baseQty = item.qty * (p ? unitFactor(p, item.unitId) : 1);
            if (!p || !(p.minPrice > 0) || !(baseQty > 0)) {
                return false;
            }
            return Math.round((lineAmount(item) / baseQty) * 100) / 100 < Math.round(p.minPrice * 100) / 100;
        });

        if (belowMinimumLine) {
            const p = productData[belowMinimumLine.productId];
            const baseQty = belowMinimumLine.qty * unitFactor(p, belowMinimumLine.unitId);
            Swal.fire({
                icon: 'warning',
                title: 'সর্বনিম্ন মূল্যের কমে বিক্রি সম্ভব নয়',
                text: '"' + p.name + '" এর সর্বনিম্ন বিক্রয় মূল্য ৳' + fmt(p.minPrice) + ' (প্রতি মূল একক), কিন্তু বর্তমান মূল্য ৳' + fmt(lineAmount(belowMinimumLine) / baseQty) + '। মূল্য বা ছাড় ঠিক করুন। / "' + p.name + '" cannot be sold below its minimum price.',
                confirmButtonText: 'ঠিক আছে',
            });
            return;
        }

        const { total, enteredTotalPayment, paymentsToSubmit } = buildSalePaymentsToSubmit();

        if (Math.round((enteredTotalPayment - total) * 100) / 100 > 0.01) {
            Swal.fire({
                icon: 'warning',
                title: 'অতিরিক্ত পরিশোধ সম্ভব নয়',
                text: 'প্রদেয় টাকার পরিমাণ সর্বমোট খরচের চেয়ে বেশি হতে পারে না (সর্বোচ্চ: ৳' + fmt(total) + ')।',
                confirmButtonText: 'ঠিক আছে',
            });
            return;
        }

        const totalPaidToSubmit = paymentsToSubmit.reduce((sum, p) => sum + parseFloat(p.amount || 0), 0);
        const remainingDueToSubmit = Math.max(0, total - totalPaidToSubmit);

        if (isWalkinCustomer() && remainingDueToSubmit > 0.01) {
            Swal.fire({
                icon: 'warning',
                title: 'ওয়াক-ইন গ্রাহকে বাকি সম্ভব নয়',
                text: 'ওয়াক-ইন গ্রাহকের ক্ষেত্রে বাকি বিক্রয় করা যাবে না। অনুগ্রহ করে সম্পূর্ণ মূল্য পরিশোধ করুন অথবা কাস্টমার নির্বাচন করুন।',
                confirmButtonText: 'ঠিক আছে',
            });
            return;
        }

        renderSaleInvoicePreview();
        openModal('saleInvoicePreviewModal');
    });

    $(document).on('click', '#btn-confirm-sale-submit', function () {
        const $btn = $(this);
        $btn.prop('disabled', true).css('opacity', '0.7');

        const { paymentsToSubmit, receivedAmount } = buildSalePaymentsToSubmit();
        const $hiddenPayments = $('#hidden-payments-container');
        $hiddenPayments.empty();
        $hiddenPayments.append(`<input type="hidden" name="collect_previous_due" value="${$('#collect-previous-due-toggle').is(':checked') ? 1 : 0}">`);
        $hiddenPayments.append(`<input type="hidden" name="received_amount" value="${fmt(receivedAmount)}">`);

        paymentsToSubmit.forEach((p, idx) => {
            if (p.account_id) {
                $hiddenPayments.append(`<input type="hidden" name="payments[${idx}][account_id]" value="${escapeHtml(p.account_id)}">`);
            }
            $hiddenPayments.append(`<input type="hidden" name="payments[${idx}][method]" value="${escapeHtml(p.method)}">`);
            $hiddenPayments.append(`<input type="hidden" name="payments[${idx}][amount]" value="${p.amount}">`);
        });

        renderHiddenFields();
        document.getElementById('sale-form').submit();
    });

    syncPaymentTypeUI();
    renderAll();
    updateCustomerDueNotice($('#customer-id-select').val());
    refreshLoyalty($('#customer-id-select').val());
})();
</script>

