<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\InternalRestockRequest;
use App\Models\Warehouse;
use App\Services\SalesOrderService;
use App\Support\CurrentUnitContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InternalRestockController extends Controller
{
    public function __construct(
        public SalesOrderService $salesOrderService,
        public CurrentUnitContext $unitContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = InternalRestockRequest::with(['requestingUnit', 'sourceUnit', 'sourceWarehouse', 'destinationWarehouse', 'lines.inventoryItem'])
            ->latest();

        if (filled($request->query('status'))) {
            $query->where('status', $request->query('status'));
        }

        // A unit sees traffic in both directions: what it asked for and what is
        // being asked of it.
        if ($unitId = $this->unitContext->getUnitId()) {
            $query->where(function ($q) use ($unitId): void {
                $q->where('requesting_unit_id', $unitId)->orWhere('source_unit_id', $unitId);
            });
        }

        return response()->json($query->paginate($request->integer('per_page', 15)));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'request_number' => ['required', 'string', 'max:100', 'unique:internal_restock_requests,request_number'],
            'source_unit_id' => ['required', 'uuid', 'exists:operating_units,id'],
            // Optional: a specific store on each side, a sub-warehouse included.
            'source_warehouse_id' => ['nullable', 'uuid'],
            'destination_warehouse_id' => ['nullable', 'uuid', 'different:source_warehouse_id'],
            'notes' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.inventory_item_id' => ['required', 'uuid', 'exists:inventory_items,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $unitId = $this->unitContext->getUnitId();

        if ($unitId === null) {
            return response()->json([
                'message' => 'اختر الوحدة التشغيلية الطالبة من أعلى الشاشة قبل طلب المخزون.',
                'code' => 'OPERATING_UNIT_REQUIRED',
            ], 422);
        }

        if ($validated['source_unit_id'] === $unitId) {
            return response()->json([
                'message' => 'لا تطلب الوحدة مخزوناً من نفسها؛ للنقل داخل الوحدة استخدم «نقل بين المخازن».',
                'code' => 'SELF_TRANSFER',
            ], 422);
        }

        if ($refusal = $this->warehouseOutsideUnit($validated['source_warehouse_id'] ?? null, $validated['source_unit_id'], 'المخزن المصدر يجب أن يتبع الوحدة المُورِّدة.')
            ?? $this->warehouseOutsideUnit($validated['destination_warehouse_id'] ?? null, $unitId, 'مخزن الاستلام يجب أن يتبع الوحدة الطالبة.')) {
            return $refusal;
        }

        $restock = InternalRestockRequest::create([
            'request_number' => $validated['request_number'],
            'requesting_unit_id' => $unitId,
            'source_unit_id' => $validated['source_unit_id'],
            'source_warehouse_id' => $validated['source_warehouse_id'] ?? null,
            'destination_warehouse_id' => $validated['destination_warehouse_id'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);

        foreach ($validated['lines'] as $line) {
            $restock->lines()->create($line);
        }

        return response()->json($restock->fresh(['lines.inventoryItem', 'sourceUnit', 'sourceWarehouse', 'destinationWarehouse']), 201);
    }

    /**
     * A named warehouse has to sit in the unit on its side of the restock:
     * the source unit's store for the draw, the requesting unit's for landing.
     */
    private function warehouseOutsideUnit(?string $warehouseId, string $unitId, string $message): ?JsonResponse
    {
        if ($warehouseId === null) {
            return null;
        }

        $inUnit = Warehouse::withoutGlobalScopes()
            ->whereKey($warehouseId)
            ->where('operating_unit_id', $unitId)
            ->exists();

        return $inUnit ? null : response()->json([
            'message' => $message,
            'code' => 'RESTOCK_WAREHOUSE_UNIT_MISMATCH',
            'details' => ['warehouse_id' => $warehouseId, 'operating_unit_id' => $unitId],
        ], 422);
    }

    /**
     * Every warehouse of a unit, sub-warehouses labelled with their parent, so
     * a unit manager requesting stock can name the other unit's store without
     * owner-level access to that unit's warehouse settings. Names only.
     */
    public function unitWarehouses(string $unitId): JsonResponse
    {
        $warehouses = Warehouse::withoutGlobalScopes()
            ->where('operating_unit_id', $unitId)
            ->orderBy('name')
            ->get(['id', 'name', 'parent_id', 'operating_unit_id']);

        $names = $warehouses->pluck('name', 'id');

        return response()->json([
            'data' => $warehouses->map(fn (Warehouse $warehouse) => [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'parent_id' => $warehouse->parent_id,
                'path' => $warehouse->parent_id !== null && isset($names[$warehouse->parent_id])
                    ? $names[$warehouse->parent_id].' / '.$warehouse->name
                    : $warehouse->name,
            ])->values(),
        ]);
    }

    /** SALE-05: the source unit's manager says yes. */
    public function approve(Request $request, string $id): JsonResponse
    {
        $restock = InternalRestockRequest::findOrFail($id);

        if ($restock->status !== 'pending_approval') {
            return response()->json([
                'message' => "Request {$restock->request_number} is {$restock->status} and cannot be approved.",
                'code' => 'INVALID_STATE_TRANSITION',
            ], 422);
        }

        $restock->update([
            'status' => 'approved',
            'decided_by_user_id' => $request->user()?->id,
            'decided_at' => now(),
        ]);

        return response()->json($restock->fresh(['lines']));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $restock = InternalRestockRequest::findOrFail($id);

        if ($restock->status !== 'pending_approval') {
            return response()->json([
                'message' => "Request {$restock->request_number} is {$restock->status} and cannot be rejected.",
                'code' => 'INVALID_STATE_TRANSITION',
            ], 422);
        }

        $restock->update([
            'status' => 'rejected',
            'decided_by_user_id' => $request->user()?->id,
            'decided_at' => now(),
        ]);

        return response()->json($restock->fresh());
    }

    public function fulfill(string $id): JsonResponse
    {
        $restock = InternalRestockRequest::findOrFail($id);

        return response()->json($this->salesOrderService->fulfillRestock($restock));
    }
}
