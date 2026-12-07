<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AssemblyOrder;
use App\Models\AssemblyOrderLaborLog;
use App\Models\AssemblyOrderOutput;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\SalesOrder;
use App\Models\StockLot;
use Illuminate\Support\Collection;

/**
 * User note (Dec 2026): selling a factory product must show what it cost —
 * a pyramid salon, for instance: how much foam, fabric, sewing and auxiliary
 * materials went into it.
 *
 * Read entirely from what was recorded: each lot the sale drew, followed back
 * through transfers (source_stock_lot_id) to the assembly order that produced
 * it; that order's component lines grouped by item category, plus its logged
 * labour by role, per finished unit, weighted by the quantity drawn from each
 * lot. Stock that was not assembled shows as one material line at its lot
 * cost. Anything the lot carries beyond its assembly (e.g. a landed-cost
 * uplift) shows as «تكاليف أخرى», so the parts always add up to the cost of
 * the sale.
 */
final class SaleCostBreakdownService
{
    private const ITEM_TYPE_LABEL = [
        'raw_material' => 'مواد خام',
        'foam_block' => 'إسفنج',
        'foam_piece' => 'إسفنج',
        'cut_piece' => 'إسفنج',
        'fabric' => 'قماش',
        'furniture_finished_good' => 'منتج تام',
    ];

    /**
     * @return array{sales_order_id: string, total_cost: float, items: list<array<string, mixed>>}
     */
    public function forSale(SalesOrder $order): array
    {
        $movements = InventoryMovement::withoutGlobalScopes()
            ->where('reference_document_type', 'SalesOrder')
            ->where('reference_id', $order->id)
            ->where('movement_type', 'sale')
            ->where('quantity_delta', '<', 0)
            ->get();

        $lots = StockLot::withoutGlobalScopes()->withTrashed()
            ->with('inventoryItem.category')
            ->whereIn('id', $movements->pluck('stock_lot_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');

        $items = [];
        $grandTotal = 0.0;

        foreach ($movements->groupBy(fn (InventoryMovement $m) => $lots[$m->stock_lot_id]->inventory_item_id ?? 'unknown') as $itemId => $itemMovements) {
            $components = [];
            $sources = [];
            $quantity = 0.0;
            $itemTotal = 0.0;
            $item = null;

            foreach ($itemMovements as $movement) {
                $lot = $lots[$movement->stock_lot_id] ?? null;
                $drawn = abs((float) $movement->quantity_delta);
                $unitCost = (float) ($movement->unit_cost ?? $lot?->unit_cost ?? 0);
                $item ??= $lot?->inventoryItem;
                $quantity += $drawn;
                $itemTotal += $drawn * $unitCost;

                $assembly = $lot !== null ? $this->assemblyBehind($lot) : null;
                $perUnit = $assembly !== null
                    ? $this->assemblyComponentsPerUnit($assembly, $lot->inventory_item_id)
                    : [['label' => $this->materialLabel($lot?->inventoryItem), 'kind' => 'material', 'per_unit' => $unitCost]];

                if ($assembly !== null) {
                    $sources[$assembly->id] = $assembly->number;

                    // What the lot carries beyond its assembly (rounding, uplifts).
                    $explained = array_sum(array_column($perUnit, 'per_unit'));
                    if (abs($unitCost - $explained) >= 0.005) {
                        $perUnit[] = ['label' => 'تكاليف أخرى', 'kind' => 'other', 'per_unit' => round($unitCost - $explained, 4)];
                    }
                }

                foreach ($perUnit as $part) {
                    $key = $part['kind'].'|'.$part['label'];
                    $components[$key] ??= ['label' => $part['label'], 'kind' => $part['kind'], 'total' => 0.0];
                    $components[$key]['total'] += $drawn * $part['per_unit'];
                }
            }

            $components = collect($components)
                ->map(fn (array $c) => [
                    ...$c,
                    'total' => round($c['total'], 4),
                    'per_unit' => $quantity > 0 ? round($c['total'] / $quantity, 4) : 0.0,
                ])
                ->sortBy(fn (array $c) => ['material' => 0, 'labor' => 1, 'other' => 2][$c['kind']] ?? 3)
                ->values()
                ->all();

            $itemTotal = round($itemTotal, 4);
            $grandTotal += $itemTotal;

            $items[] = [
                'inventory_item_id' => $itemId,
                'item' => $item ? ['id' => $item->id, 'name' => $item->name, 'code' => $item->code] : null,
                'quantity' => round($quantity, 4),
                'unit_cost' => $quantity > 0 ? round($itemTotal / $quantity, 4) : 0.0,
                'total_cost' => $itemTotal,
                'assembly_orders' => array_values($sources),
                'components' => $components,
            ];
        }

        return [
            'sales_order_id' => $order->id,
            'total_cost' => round($grandTotal, 4),
            'items' => $items,
        ];
    }

    /**
     * The assembly order that produced this lot or the lot it was split from.
     */
    private function assemblyBehind(StockLot $lot): ?AssemblyOrder
    {
        $current = $lot;

        for ($depth = 0; $current !== null && $depth < 20; $depth++) {
            $assemblyId = InventoryMovement::withoutGlobalScopes()
                ->where('stock_lot_id', $current->id)
                ->where('movement_type', 'production_output')
                ->where('reference_document_type', AssemblyOrderService::SOURCE_TYPE)
                ->value('reference_id');

            if ($assemblyId !== null) {
                return AssemblyOrder::withoutGlobalScopes()->find($assemblyId);
            }

            $current = $current->source_stock_lot_id !== null
                ? StockLot::withoutGlobalScopes()->withTrashed()->find($current->source_stock_lot_id)
                : null;
        }

        return null;
    }

    /**
     * One unit of one of the order's products: its share of the components (at
     * the price the invoice carried) by item category, then of the labour by
     * role.
     *
     * @return list<array{label: string, kind: string, per_unit: float}>
     */
    private function assemblyComponentsPerUnit(AssemblyOrder $assembly, string $itemId): array
    {
        static $cache = [];

        $cacheKey = $assembly->id.'|'.$itemId;

        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $output = AssemblyOrderOutput::query()
            ->where('assembly_order_id', $assembly->id)
            ->where('inventory_item_id', $itemId)
            ->first();
        $total = (float) $assembly->total_cost;
        $share = $output !== null && $total > 0 ? (float) $output->total_cost / $total : 1.0;
        $units = max((float) ($output?->quantity ?? $assembly->quantity), 0.0001);
        $parts = [];

        $lines = $assembly->lines()->with('inventoryItem.category')->get();
        /** @var Collection<string, float> $materials */
        $materials = $lines->groupBy(fn ($line) => $this->materialLabel($line->inventoryItem))
            ->map(fn (Collection $group) => $group->sum(fn ($line) => (float) $line->quantity * (float) ($line->unit_price ?? $line->unit_cost ?? 0)));

        foreach ($materials as $label => $total) {
            $parts[] = ['label' => (string) $label, 'kind' => 'material', 'per_unit' => round($total * $share / $units, 4)];
        }

        $labor = AssemblyOrderLaborLog::query()
            ->where('assembly_order_id', $assembly->id)
            ->get()
            ->groupBy('role')
            ->map(fn (Collection $group) => (float) $group->sum('amount'));

        foreach ($labor as $role => $total) {
            $parts[] = ['label' => "أجور — {$role}", 'kind' => 'labor', 'per_unit' => round($total * $share / $units, 4)];
        }

        return $cache[$cacheKey] = $parts;
    }

    private function materialLabel(?InventoryItem $item): string
    {
        if ($item === null) {
            return 'مواد';
        }

        return $item->category?->name
            ?? self::ITEM_TYPE_LABEL[$item->item_type] ?? 'مواد';
    }
}
