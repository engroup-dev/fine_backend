<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class StockMovementCardService
{
    /**
     * Arabic names of the movement groups (user note, Dec 20, 2026: a clear
     * in/out report per material). Older desktops show the key when they do
     * not know it, so keys stay plain English.
     */
    public const GROUP_LABELS = [
        'opening balance' => 'رصيد افتتاحي',
        'purchase receipt' => 'استلام مشتريات',
        'production output' => 'إنتاج',
        'production consumption' => 'صرف للإنتاج',
        'production return' => 'مرتجع من الإنتاج',
        'cutting' => 'قص وتفصيل',
        'sale issue' => 'صرف مبيعات',
        'sale return' => 'مرتجع مبيعات',
        'internal transfer' => 'تحويل داخلي',
        'scrap' => 'هالك وخردة',
        'byproduct' => 'ناتج ثانوي',
        'stock count' => 'جرد',
        'adjustment' => 'تسوية مخزنية',
        'revaluation' => 'إعادة تقييم (تكاليف إضافية)',
        'other' => 'حركة أخرى',
    ];

    /**
     * @return array{
     *     item: array{id: string, name: string, code: string, unit: string|null},
     *     from: string|null,
     *     to: string|null,
     *     warehouse_id: string|null,
     *     opening_balance: float,
     *     rows: array<int, array{
     *         id: string,
     *         date: string|null,
     *         movement_type: string,
     *         group: string,
     *         reference_document_type: string|null,
     *         reference_id: string|null,
     *         reason: string,
     *         warehouse: array{id: string, name: string}|null,
     *         in: float,
     *         out: float,
     *         balance: float,
     *         unit_cost: float,
     *     }>,
     *     totals: array{in: float, out: float},
     *     closing_balance: float,
     * }
     */
    public function movementCard(
        string $itemId,
        ?string $from = null,
        ?string $to = null,
        ?string $warehouseId = null,
        ?string $operatingUnitId = null,
    ): array {
        $item = InventoryItem::findOrFail($itemId);

        if ($warehouseId !== null) {
            Warehouse::findOrFail($warehouseId);
        }

        $openingBalance = 0.0;
        $openingValue = 0.0;
        if ($from !== null) {
            $openingQuery = $this->baseMovementQuery($item, $operatingUnitId, $warehouseId)
                ->whereDate('inventory_movements.created_at', '<', $from)
                ->orderBy('inventory_movements.created_at')
                ->orderBy('inventory_movements.id');

            $openingMovements = $openingQuery->get();
            foreach ($openingMovements as $mov) {
                $delta = $this->calculateDeltaForWarehouse($mov, $warehouseId);
                $openingBalance += $delta;
                $openingValue += $delta * (float) $mov->unit_cost;
            }
        }

        $periodQuery = $this->baseMovementQuery($item, $operatingUnitId, $warehouseId)
            ->with(['fromWarehouse', 'toWarehouse'])
            ->orderBy('inventory_movements.created_at')
            ->orderBy('inventory_movements.id');

        if ($from !== null) {
            $periodQuery->whereDate('inventory_movements.created_at', '>=', $from);
        }

        if ($to !== null) {
            $periodQuery->whereDate('inventory_movements.created_at', '<=', $to);
        }

        $movements = $periodQuery->get();

        $runningBalance = $openingBalance;
        $runningValue = $openingValue;
        $totalIn = 0.0;
        $totalOut = 0.0;
        $totalInValue = 0.0;
        $totalOutValue = 0.0;
        $rows = [];

        foreach ($movements as $movement) {
            $delta = $this->calculateDeltaForWarehouse($movement, $warehouseId);

            $in = $delta > 0 ? $delta : 0.0;
            $out = $delta < 0 ? abs($delta) : 0.0;

            $unitCost = (float) $movement->unit_cost;
            $totalIn += $in;
            $totalOut += $out;
            $totalInValue += $in * $unitCost;
            $totalOutValue += $out * $unitCost;
            $runningBalance += $delta;
            $runningValue += $delta * $unitCost;

            $wh = null;
            if ($warehouseId !== null) {
                if ($movement->to_warehouse_id === $warehouseId) {
                    $wh = $movement->toWarehouse;
                } elseif ($movement->from_warehouse_id === $warehouseId) {
                    $wh = $movement->fromWarehouse;
                }
            } else {
                if ($movement->quantity_delta > 0) {
                    $wh = $movement->toWarehouse ?? $movement->fromWarehouse;
                } else {
                    $wh = $movement->fromWarehouse ?? $movement->toWarehouse;
                }
            }

            $warehouseData = $wh ? ['id' => $wh->id, 'name' => $wh->name] : null;

            $group = $this->resolveGroup($movement);

            $rows[] = [
                'id' => (string) $movement->id,
                'date' => $movement->created_at?->toIso8601String(),
                'movement_type' => (string) $movement->movement_type,
                'group' => $group,
                'group_label' => self::GROUP_LABELS[$group] ?? self::GROUP_LABELS['other'],
                'reference_document_type' => $movement->reference_document_type,
                'reference_id' => $movement->reference_id,
                'reason' => (string) $movement->reason,
                'warehouse' => $warehouseData,
                'in' => round($in, 4),
                'out' => round($out, 4),
                'balance' => round($runningBalance, 4),
                'unit_cost' => round($unitCost, 4),
                'in_value' => round($in * $unitCost, 4),
                'out_value' => round($out * $unitCost, 4),
            ];
        }

        return [
            'item' => [
                'id' => $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'unit' => $item->unit_of_measure,
            ],
            'from' => $from,
            'to' => $to,
            'warehouse_id' => $warehouseId,
            'opening_balance' => round($openingBalance, 4),
            'opening_value' => round($openingValue, 4),
            'rows' => $rows,
            'totals' => [
                'in' => round($totalIn, 4),
                'out' => round($totalOut, 4),
                'in_value' => round($totalInValue, 4),
                'out_value' => round($totalOutValue, 4),
            ],
            'closing_balance' => round($runningBalance, 4),
            'closing_value' => round($runningValue, 4),
        ];
    }

    /**
     * Every material's movement for a period (user note, Dec 20, 2026): opening,
     * in, out and closing in quantity and value, with in and out split by kind
     * of movement. Summed in SQL per item and kind; values are quantity times
     * the cost each movement carried (a landed-cost revaluation changes cost
     * without a quantity, so it adds nothing here).
     *
     * @return array{from: string, to: string, warehouse_id: string|null, items: list<array<string, mixed>>, totals: array<string, float>, group_labels: array<string, string>}
     */
    public function movementSummary(
        string $from,
        string $to,
        ?string $warehouseId = null,
        ?string $operatingUnitId = null,
        ?string $itemType = null,
        ?string $categoryId = null,
        ?string $search = null,
        bool $includeIdle = false,
    ): array {
        $end = Carbon::parse($to)->addDay()->toDateString();

        $query = DB::table('inventory_movements as m')
            ->leftJoin('stock_lots as sl', 'sl.id', '=', 'm.stock_lot_id')
            ->leftJoin('inventory_items as by_sku', function ($join): void {
                $join->on('by_sku.code', '=', 'm.sku')->whereNull('m.stock_lot_id');
            })
            ->where('m.created_at', '<', $end)
            ->selectRaw('COALESCE(sl.inventory_item_id, by_sku.id) as item_id')
            ->addSelect(['m.movement_type', 'm.reason', 'm.reference_document_type'])
            ->selectRaw('CASE WHEN m.created_at < ? THEN 1 ELSE 0 END as is_opening', [$from])
            ->selectRaw('CASE WHEN m.quantity_delta > 0 THEN 1 ELSE 0 END as is_in')
            ->selectRaw('SUM(m.quantity_delta) as qty')
            ->selectRaw('SUM(m.quantity_delta * m.unit_cost) as value')
            ->groupBy('item_id', 'm.movement_type', 'm.reason', 'm.reference_document_type', 'is_opening', 'is_in');

        if ($operatingUnitId !== null) {
            $query->where('m.operating_unit_id', $operatingUnitId);
        }

        if ($warehouseId !== null) {
            $query->where(fn ($q) => $q->where('m.from_warehouse_id', $warehouseId)->orWhere('m.to_warehouse_id', $warehouseId));
        }

        $items = InventoryItem::query()
            ->with('category:id,name')
            ->when($itemType !== null, fn ($q) => $q->where('item_type', $itemType))
            ->when($categoryId !== null, fn ($q) => $q->where('category_id', $categoryId))
            ->when($search !== null && trim($search) !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('name', 'like', '%'.trim($search).'%')
                ->orWhere('code', 'like', '%'.trim($search).'%')))
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'unit_of_measure', 'item_type', 'category_id'])
            ->keyBy('id');

        $blank = fn (): array => [
            'opening_qty' => 0.0, 'opening_value' => 0.0,
            'in_qty' => 0.0, 'in_value' => 0.0, 'out_qty' => 0.0, 'out_value' => 0.0,
            'in_by_group' => [], 'out_by_group' => [],
        ];
        $sums = [];

        foreach ($query->get() as $row) {
            if ($row->item_id === null || ! $items->has($row->item_id)) {
                continue;
            }

            $sum = $sums[$row->item_id] ?? $blank();
            $qty = (float) $row->qty;
            $value = (float) $row->value;

            if ((int) $row->is_opening === 1) {
                $sum['opening_qty'] += $qty;
                $sum['opening_value'] += $value;
            } else {
                $group = $this->groupFor((string) $row->movement_type, (string) $row->reason, (string) $row->reference_document_type);
                $side = (int) $row->is_in === 1 ? 'in' : 'out';
                $sum["{$side}_qty"] += abs($qty);
                $sum["{$side}_value"] += abs($value);
                $sum["{$side}_by_group"][$group] = ($sum["{$side}_by_group"][$group] ?? 0.0) + abs($qty);
            }

            $sums[$row->item_id] = $sum;
        }

        $result = [];
        $totals = ['opening_value' => 0.0, 'in_value' => 0.0, 'out_value' => 0.0, 'closing_value' => 0.0];

        foreach ($items as $item) {
            $sum = $sums[$item->id] ?? $blank();
            $closingQty = $sum['opening_qty'] + $sum['in_qty'] - $sum['out_qty'];
            $closingValue = $sum['opening_value'] + $sum['in_value'] - $sum['out_value'];
            $moved = $sum['in_qty'] > 0 || $sum['out_qty'] > 0;

            if (! $includeIdle && ! $moved && abs($closingQty) < 0.0001) {
                continue;
            }

            $round = fn (array $groups): array => array_map(fn (float $v): float => round($v, 4), $groups);

            $result[] = [
                'item' => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'code' => $item->code,
                    'unit' => $item->unit_of_measure,
                    'item_type' => $item->item_type,
                    'category' => $item->category?->name,
                ],
                'opening_qty' => round($sum['opening_qty'], 4),
                'opening_value' => round($sum['opening_value'], 4),
                'in_qty' => round($sum['in_qty'], 4),
                'in_value' => round($sum['in_value'], 4),
                'out_qty' => round($sum['out_qty'], 4),
                'out_value' => round($sum['out_value'], 4),
                'closing_qty' => round($closingQty, 4),
                'closing_value' => round($closingValue, 4),
                'in_by_group' => $round($sum['in_by_group']),
                'out_by_group' => $round($sum['out_by_group']),
            ];

            $totals['opening_value'] += $sum['opening_value'];
            $totals['in_value'] += $sum['in_value'];
            $totals['out_value'] += $sum['out_value'];
            $totals['closing_value'] += $closingValue;
        }

        return [
            'from' => $from,
            'to' => $to,
            'warehouse_id' => $warehouseId,
            'items' => $result,
            'totals' => array_map(fn (float $v): float => round($v, 4), $totals),
            'group_labels' => self::GROUP_LABELS,
        ];
    }

    private function baseMovementQuery(
        InventoryItem $item,
        ?string $operatingUnitId,
        ?string $warehouseId,
    ) {
        $query = InventoryMovement::query()
            ->where(function ($q) use ($item): void {
                $q->whereHas('stockLot', function ($lotQuery) use ($item): void {
                    $lotQuery->withoutGlobalScopes()->where('inventory_item_id', $item->id);
                })->orWhere('inventory_movements.sku', $item->code);
            });

        if ($operatingUnitId !== null) {
            $query->where('inventory_movements.operating_unit_id', $operatingUnitId);
        }

        if ($warehouseId !== null) {
            $query->where(function ($q) use ($warehouseId): void {
                $q->where('inventory_movements.from_warehouse_id', $warehouseId)
                    ->orWhere('inventory_movements.to_warehouse_id', $warehouseId);
            });
        }

        return $query;
    }

    private function calculateDeltaForWarehouse(InventoryMovement $movement, ?string $warehouseId): float
    {
        $rawDelta = (float) $movement->quantity_delta;

        if ($warehouseId === null) {
            return $rawDelta;
        }

        $isFrom = $movement->from_warehouse_id === $warehouseId;
        $isTo = $movement->to_warehouse_id === $warehouseId;

        if ($isFrom && $isTo) {
            return 0.0;
        }

        if ($isTo) {
            return abs($rawDelta);
        }

        if ($isFrom) {
            return -abs($rawDelta);
        }

        return $rawDelta;
    }

    private function resolveGroup(InventoryMovement $movement): string
    {
        return $this->groupFor(
            (string) $movement->movement_type,
            (string) $movement->reason,
            (string) $movement->reference_document_type,
        );
    }

    /**
     * The kind of a movement, read from its type, reason and source document.
     * Assembly and foam-batch consumption were once shown as cutting, and
     * returns as «other»; this reads them as what they are.
     */
    private function groupFor(string $type, string $rawReason, string $refType): string
    {
        $reason = strtolower($rawReason);

        if (str_contains($reason, 'scrap') || str_contains($reason, 'spill') || str_contains($reason, 'damage')) {
            return 'scrap';
        }

        if ($type === 'revaluation') {
            return 'revaluation';
        }

        $isCutter = str_starts_with($reason, 'cutter_') || str_starts_with($reason, 'cutter ') || $refType === 'CutterWorkOrder';

        return match (true) {
            $type === 'intake' && $reason === 'opening_balance' => 'opening balance',
            $type === 'intake' || $type === 'receipt' || $refType === 'PurchaseOrder' => 'purchase receipt',
            $type === 'sale_return' || $refType === 'SalesReturn' => 'sale return',
            $type === 'sale' => 'sale issue',
            $type === 'transfer' || $refType === 'WarehouseTransfer' => 'internal transfer',
            $type === 'consumption' && $isCutter => 'cutting',
            $type === 'consumption' && $reason === 'foam_material_returned' => 'production return',
            $type === 'consumption' => 'production consumption',
            $type === 'production_output' && $isCutter => 'cutting',
            $type === 'production_output' => 'production output',
            $type === 'byproduct_yield' => 'byproduct',
            $type === 'adjustment' && ($reason === 'stock_count' || $refType === 'StockCount') => 'stock count',
            $type === 'adjustment' || str_contains($reason, 'adjustment') || str_contains($reason, 'reconciliation') => 'adjustment',
            $type === 'issue' && $refType === 'SalesOrder' => 'sale issue',
            $type === 'issue' => 'production consumption',
            default => 'other',
        };
    }
}
