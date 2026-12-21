<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Concerns\ResolvesReportScope;
use App\Http\Controllers\Controller;
use App\Services\StockMovementCardService;
use App\Support\CurrentUnitContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StockMovementCardController extends Controller
{
    use ResolvesReportScope;

    public function __construct(
        private readonly StockMovementCardService $movementCardService,
        private readonly CurrentUnitContext $unitContext,
    ) {}

    public function show(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date',
            'warehouse_id' => 'sometimes|nullable|uuid|exists:warehouses,id',
        ]);

        $unitId = $this->resolveReportUnitId($request, $this->unitContext);

        $report = $this->movementCardService->movementCard(
            itemId: $id,
            from: $request->query('from'),
            to: $request->query('to'),
            warehouseId: $request->query('warehouse_id'),
            operatingUnitId: $unitId,
        );

        return response()->json($report);
    }

    /**
     * Every material's in/out movement for a period (user note, Dec 20, 2026).
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'warehouse_id' => ['sometimes', 'nullable', 'uuid', 'exists:warehouses,id'],
            'item_type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'include_idle' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->movementCardService->movementSummary(
            from: Carbon::parse($validated['from'])->toDateString(),
            to: Carbon::parse($validated['to'])->toDateString(),
            warehouseId: $validated['warehouse_id'] ?? null,
            operatingUnitId: $this->resolveReportUnitId($request, $this->unitContext),
            itemType: $validated['item_type'] ?? null,
            categoryId: $validated['category_id'] ?? null,
            search: $validated['search'] ?? null,
            includeIdle: $request->boolean('include_idle'),
        ));
    }
}
