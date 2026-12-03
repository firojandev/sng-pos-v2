<?php

namespace Modules\Sales\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Sales\Http\Requests\Api\V1\StoreSaleRequest;
use Modules\Sales\Http\Resources\SaleResource;
use Modules\Sales\Models\Sale;
use Modules\Sales\Services\SaleService;

class SaleController extends Controller
{
    private const MAX_PER_PAGE = 100;

    private const DETAIL_RELATIONS = ['customer', 'warehouse', 'items.product', 'items.unit', 'payments.account'];

    public function __construct(private SaleService $saleService) {}

    /**
     * The shop's sales, newest first. Filters: `from`/`to` (sale date),
     * `payment_status` (paid, partial, due) and `search` (invoice number or
     * customer name/phone).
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

        $sales = Sale::query()
            ->with('customer')
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->whereDate('sale_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->whereDate('sale_date', '<=', $to))
            ->when($filters['payment_status'] ?? null, fn (Builder $query, string $status) => $query->where('payment_status', $status))
            ->when($search !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->where('invoice_no', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
            ))
            ->latest('sale_date')
            ->latest('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), self::MAX_PER_PAGE))
            ->withQueryString();

        return SaleResource::collection($sales);
    }

    public function show(Sale $sale): SaleResource
    {
        return new SaleResource($sale->load(self::DETAIL_RELATIONS));
    }

    /**
     * Record a sale: the same payload and rules as the web sale screen.
     */
    public function store(StoreSaleRequest $request): JsonResponse
    {
        $sale = $this->saleService->create($request->validated());

        return (new SaleResource($sale->fresh(self::DETAIL_RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }
}
