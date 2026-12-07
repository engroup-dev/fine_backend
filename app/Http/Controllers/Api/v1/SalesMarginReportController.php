<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Concerns\ResolvesReportScope;
use App\Http\Controllers\Controller;
use App\Models\SalesOrder;
use App\Models\Scopes\OperatingUnitScope;
use App\Services\SaleCostBreakdownService;
use App\Services\SalesMarginReportService;
use App\Support\CurrentUnitContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SalesMarginReportController extends Controller
{
    use ResolvesReportScope;

    public function __construct(
        private readonly SalesMarginReportService $reports,
        private readonly CurrentUnitContext $unitContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date',
            'group_by' => 'sometimes|nullable|string|in:item,category,client,client_group,sale',
            'client_group_id' => 'sometimes|nullable|uuid',
        ]);

        return response()->json($this->reports->salesMargin(
            $request->query('from'),
            $request->query('to'),
            $request->query('group_by') ?: 'item',
            $this->resolveUnitId($request),
            $request->query('client_group_id') ?: null,
        ));
    }

    /**
     * What one sale's goods cost, split into materials by category and labour
     * by role (user note, Dec 2026). A company-wide caller sees any unit's
     * sale; a unit-scoped one only its own unit's.
     */
    public function saleBreakdown(Request $request, string $id, SaleCostBreakdownService $breakdowns): JsonResponse
    {
        $query = SalesOrder::query();

        if ($this->hasCompanyWideRole($request)) {
            $query->withoutGlobalScope(OperatingUnitScope::class);
        }

        return response()->json(['data' => $breakdowns->forSale($query->findOrFail($id))]);
    }

    private function resolveUnitId(Request $request): ?string
    {
        return $this->resolveReportUnitId($request, $this->unitContext);
    }
}
