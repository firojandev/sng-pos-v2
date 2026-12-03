<?php

namespace Modules\Purchase\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Purchase\Http\Requests\Api\V1\StorePurchaseRequest;
use Modules\Purchase\Http\Resources\PurchaseResource;
use Modules\Purchase\Models\Purchase;
use Modules\Purchase\Services\PurchaseService;

class PurchaseController extends Controller
{
    private const MAX_PER_PAGE = 100;

    private const DETAIL_RELATIONS = ['supplier', 'warehouse', 'items.product', 'items.unit', 'payments.account'];

    public function __construct(private PurchaseService $purchaseService) {}

    /**
     * The shop's purchases, newest first. Filters: `from`/`to` (purchase date),
     * `payment_status` (paid, partial, due) and `search` (invoice number or
     * supplier name/phone).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'payment_status' => ['nullable', 'in:paid,partial,due'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = ltrim(trim((string) ($filters['search'] ?? '')), '#');

        $purchases = Purchase::query()
            ->with('supplier')
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('purchase_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('purchase_date', '<=', $to))
            ->when($filters['payment_status'] ?? null, fn (Builder $query, string $status) => $query->where('payment_status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->where('invoice_no', 'like', "%{$search}%")
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
            ))
            ->latest('purchase_date')
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), self::MAX_PER_PAGE))
            ->withQueryString();

        return PurchaseResource::collection($purchases);
    }

    public function show(Purchase $purchase): PurchaseResource
    {
        return new PurchaseResource($purchase->load(self::DETAIL_RELATIONS));
    }

    /**
     * Record a purchase: the same payload and rules as the web purchase screen.
     */
    public function store(StorePurchaseRequest $request): JsonResponse
    {
        $purchase = $this->purchaseService->create($request->validated());

        return (new PurchaseResource($purchase->fresh(self::DETAIL_RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }
}
