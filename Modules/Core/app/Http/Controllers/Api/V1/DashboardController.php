<?php

namespace Modules\Core\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Requests\Api\V1\DashboardSalesRequest;
use Modules\Sales\Models\Sale;
use Modules\Sales\Services\TopSellingProducts;

class DashboardController extends Controller
{
    /**
     * The periods the dashboard shows, keyed by the name in the response:
     * the same periods (and week start) as the web dashboard.
     *
     * @var array<string, string>
     */
    private const PERIODS = [
        'today' => 'today',
        'yesterday' => 'yesterday',
        'this_week' => 'week',
        'this_month' => 'month',
        'this_year' => 'year',
    ];

    /**
     * Sales totals for today, yesterday, this week, month and year, and for
     * a custom range when `from` and `to` are given.
     */
    public function sales(DashboardSalesRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->isShopAdmin() && ! $user->can('dashboard.stat-sales')) {
            return response()->json([
                'message' => 'বিক্রয়ের পরিসংখ্যান দেখার অনুমতি নেই। / You may not view sales figures.',
                'code' => 'forbidden',
            ], 403);
        }

        $data = [];
        foreach (self::PERIODS as $key => $range) {
            [$from, $to] = TopSellingProducts::rangeBounds($range);
            $data[$key] = $this->summary($from, $to);
        }

        $data['custom'] = $request->filled('from')
            ? $this->summary($request->validated('from'), $request->validated('to'))
            : null;

        return response()->json(['data' => $data]);
    }

    /**
     * @return array{from: string, to: string, total: float, paid: float, due: float, invoices: int}
     */
    private function summary(string $from, string $to): array
    {
        $totals = Sale::query()
            ->whereDate('sale_date', '>=', $from)
            ->whereDate('sale_date', '<=', $to)
            ->selectRaw('COALESCE(SUM(total), 0) as total, COALESCE(SUM(paid_amount), 0) as paid, COALESCE(SUM(due_amount), 0) as due, COUNT(id) as invoices')
            ->first();

        return [
            'from' => $from,
            'to' => $to,
            'total' => round((float) $totals->total, 2),
            'paid' => round((float) $totals->paid, 2),
            'due' => round((float) $totals->due, 2),
            'invoices' => (int) $totals->invoices,
        ];
    }
}
