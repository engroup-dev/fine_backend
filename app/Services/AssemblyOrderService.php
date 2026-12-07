<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AssemblyOrderStatus;
use App\Enums\ProductionBatchStatus;
use App\Exceptions\LedgerRuleException;
use App\Exceptions\OptimisticLockConflictException;
use App\Models\AssemblyOrder;
use App\Models\AssemblyOrderLaborLog;
use App\Models\AssemblyOrderLine;
use App\Models\AssemblyOrderOutput;
use App\Models\Bundle;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\ItemStockLevel;
use App\Models\OperatingUnit;
use App\Models\StockLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryAccounts;
use App\Support\LedgerAccounts;
use App\Support\LotSize;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Assembly orders (W4-07, owner decision #12), shown to users as manufacturing
 * invoices (voice note, Dec 2026).
 *
 * - An order names one or more products (each with a quantity, a warehouse and
 *   optionally a size and a cost percentage) and its components. All
 *   warehouses belong to one unit, which is the order's unit. Any item type can
 *   be produced except foam blocks (one block per lot, identity from foam
 *   batches) and container-tracked items (drawing them later would recover
 *   empties that never cost anything).
 * - Components come from a bundle template (single-product orders only) or are
 *   entered by hand. A line may name the warehouse and the lot to draw from, a
 *   piece size (then only lots of that size, LotSize) and a price per stock
 *   unit.
 * - A draft reserves nothing, so cancelling it releases nothing.
 * - Completion draws every component through `consumption` movements (INV-06):
 *   a line with a lot draws from that lot, a line without one draws oldest
 *   matching lot first and is split into one line per lot drawn. Lots of a foam
 *   batch that is not closed carry no cost yet, so they are never drawn. Any
 *   shortfall refuses the whole completion (INSUFFICIENT_STOCK) before
 *   anything moves.
 * - Cost: the order costs Σ (quantity × entered price, or the lot's actual cost
 *   when no price was entered) + logged labour, split over the products by
 *   cost percentage, or by quantity when none is given. Components leave stock
 *   at actual lot cost and the difference goes to 52 — the owner's exception to
 *   "costing is actuals".
 * - Each product's lot (FG-<number>, then FG-<number>-O2…) enters its warehouse
 *   through a `production_output` movement. When its cost does not divide
 *   evenly, one unit goes into its own lot (…-2) carrying the rounding
 *   remainder, so the lots sum exactly to the debit on the item's account.
 */
final class AssemblyOrderService
{
    /** Movement and journal source type. */
    public const SOURCE_TYPE = 'AssemblyOrder';

    public function __construct(
        private readonly AccountingService $accountingService,
        private readonly DocumentNumberService $documentNumbers,
        private readonly StockLotService $stockLots,
    ) {}

    /**
     * Open a draft order. Products come as `outputs`, or as the single
     * finished_item_id / quantity / output_warehouse_id older clients send.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws LedgerRuleException
     */
    public function create(array $data, User $user): AssemblyOrder
    {
        $outputs = $this->resolveOutputs($data);
        $unitId = $outputs[0]['unit_id'];
        $bundle = isset($data['bundle_id']) ? Bundle::with('items')->findOrFail($data['bundle_id']) : null;

        if ($bundle !== null && count($outputs) > 1) {
            throw new LedgerRuleException('A bundle template can only fill an order with one product.', 'ASSEMBLY_BUNDLE_SINGLE_OUTPUT');
        }

        $rows = $data['lines'] ?? null;

        if (($rows === null || $rows === []) && $bundle !== null) {
            $rows = $bundle->items
                ->map(fn ($item): array => [
                    'inventory_item_id' => $item->inventory_item_id,
                    'quantity' => round((float) $item->suggested_quantity * $outputs[0]['quantity'], 4),
                    'stock_lot_id' => null,
                    'length_m' => $item->length_m,
                    'width_m' => $item->width_m,
                    'height_m' => $item->height_m,
                ])
                ->all();
        }

        if ($rows === null || $rows === []) {
            throw new LedgerRuleException('An assembly order needs at least one component.', 'ASSEMBLY_NO_COMPONENTS');
        }

        $productIds = array_column($outputs, 'inventory_item_id');
        $rows = array_map(fn (array $row): array => $this->resolveLine($row, $productIds, $unitId), array_values($rows));

        return DB::transaction(function () use ($data, $user, $unitId, $bundle, $outputs, $rows): AssemblyOrder {
            $order = AssemblyOrder::create([
                'operating_unit_id' => $unitId,
                'number' => $this->documentNumbers->next(DocumentNumberService::ASSEMBLY_ORDER),
                'finished_item_id' => $outputs[0]['inventory_item_id'],
                'quantity' => $outputs[0]['quantity'],
                'output_warehouse_id' => $outputs[0]['warehouse_id'],
                'status' => AssemblyOrderStatus::Draft,
                'bundle_id' => $bundle?->id,
                'notes' => $data['notes'] ?? null,
                'created_by_user_id' => $user->id,
            ]);

            foreach ($outputs as $position => $output) {
                AssemblyOrderOutput::create([
                    ...Arr::except($output, ['unit_id']),
                    'assembly_order_id' => $order->id,
                    'position' => $position,
                ]);
            }

            foreach ($rows as $position => $row) {
                AssemblyOrderLine::create([
                    ...$row,
                    'assembly_order_id' => $order->id,
                    'position' => $position,
                ]);
            }

            return $order;
        });
    }

    /**
     * Consume the components and produce the finished lot.
     *
     * @throws LedgerRuleException
     */
    public function complete(AssemblyOrder $order, User $user, ?int $recordVersion = null): AssemblyOrder
    {
        return DB::transaction(function () use ($order, $user, $recordVersion): AssemblyOrder {
            $locked = $this->lock($order);
            $this->ensureVersion($locked, $recordVersion);
            $this->ensureTransition($locked, AssemblyOrderStatus::Completed);

            // Products are re-checked: one may have been archived or retyped
            // since the draft, and its account follows its type.
            $outputs = $locked->outputs()->get();
            $products = [];

            foreach ($outputs as $output) {
                $product = InventoryItem::find($output->inventory_item_id);

                if ($product === null) {
                    throw new LedgerRuleException(
                        "A product of order {$locked->number} has been deleted; it cannot be produced.",
                        'ASSEMBLY_ITEM_DELETED',
                        ['finished_item_id' => $output->inventory_item_id],
                    );
                }

                $this->guardProductType($product);
                $products[$output->id] = $product;
            }

            $lines = $locked->lines()->get();

            if ($lines->isEmpty()) {
                throw new LedgerRuleException("Order {$locked->number} has no components.", 'ASSEMBLY_NO_COMPONENTS');
            }

            $unitId = $locked->operating_unit_id;
            $itemIds = $lines->pluck('inventory_item_id')->unique()->values()->all();

            /** @var array<string, Collection<int, StockLot>> $lotsByItem oldest first, locked */
            $lotsByItem = [];
            /** @var array<string, float> $remainingByLot */
            $remainingByLot = [];

            foreach ($itemIds as $itemId) {
                $lotsByItem[$itemId] = $this->availableLotsFor((string) $itemId, $unitId);

                foreach ($lotsByItem[$itemId] as $lot) {
                    $remainingByLot[$lot->id] = round((float) $lot->quantity, 4);
                }
            }

            /** @var array<string, float> $pickedByLot quantity hand-picked from each lot */
            $pickedByLot = [];

            // Hand-picked lots first: they are taken whatever their age.
            foreach ($lines as $line) {
                if ($line->stock_lot_id === null) {
                    continue;
                }

                $lot = $lotsByItem[$line->inventory_item_id]->firstWhere('id', $line->stock_lot_id);

                if ($lot === null) {
                    $gone = StockLot::withoutGlobalScopes()->find($line->stock_lot_id);

                    throw new LedgerRuleException(
                        'Lot '.($gone?->lot_number ?? $line->stock_lot_id).' is no longer available stock of this component in the unit.',
                        'ASSEMBLY_LOT_REJECTED',
                        ['line_id' => $line->id, 'stock_lot_id' => $line->stock_lot_id],
                    );
                }

                if ($line->warehouse_id !== null && $lot->warehouse_id !== $line->warehouse_id) {
                    throw new LedgerRuleException(
                        "Lot {$lot->lot_number} is no longer in the warehouse of this component.",
                        'ASSEMBLY_LOT_REJECTED',
                        ['line_id' => $line->id, 'stock_lot_id' => $lot->id],
                    );
                }

                if (! LotSize::matches($line->size(), $lot)) {
                    throw new LedgerRuleException(
                        "Lot {$lot->lot_number} is not the size of this component.",
                        'ASSEMBLY_LOT_SIZE_MISMATCH',
                        ['line_id' => $line->id, 'stock_lot_id' => $lot->id],
                    );
                }

                $quantity = round((float) $line->quantity, 4);
                $remainingByLot[$lot->id] = round($remainingByLot[$lot->id] - $quantity, 4);
                $pickedByLot[$lot->id] = round(($pickedByLot[$lot->id] ?? 0) + $quantity, 4);
            }

            // Then the open lines, oldest matching lot first. Lines tied to a
            // warehouse go first, then sized before unsized ones, so a looser
            // line cannot take the only lot a stricter one needs.
            /** @var array<string, list<array{lot: StockLot, quantity: float}>> $draws by line id */
            $draws = [];
            /** @var array<string, array{inventory_item_id: string, warehouse_id: string|null, size: array{0: float, 1: float, 2: float}|null, required: float, unmet: float}> $wanted */
            $wanted = [];

            $openLines = $lines
                ->filter(fn (AssemblyOrderLine $line): bool => $line->stock_lot_id === null)
                ->sortBy(fn (AssemblyOrderLine $line): int => ($line->warehouse_id === null ? 2 : 0) + ($line->size() === null ? 1 : 0))
                ->values();

            foreach ($openLines as $line) {
                $size = $line->size();
                $quantity = round((float) $line->quantity, 4);
                $remaining = $quantity;
                $draws[$line->id] = [];

                foreach ($lotsByItem[$line->inventory_item_id] as $lot) {
                    if ($remaining <= 0) {
                        break;
                    }

                    if (($line->warehouse_id !== null && $lot->warehouse_id !== $line->warehouse_id) || ! LotSize::matches($size, $lot)) {
                        continue;
                    }

                    $take = round(min($remainingByLot[$lot->id], $remaining), 4);

                    if ($take <= 0) {
                        continue;
                    }

                    $remainingByLot[$lot->id] = round($remainingByLot[$lot->id] - $take, 4);
                    $remaining = round($remaining - $take, 4);
                    $draws[$line->id][] = ['lot' => $lot, 'quantity' => $take];
                }

                $key = $line->inventory_item_id.'|'.$line->warehouse_id.'|'.($size === null ? '' : implode('x', $size));
                $wanted[$key] ??= ['inventory_item_id' => $line->inventory_item_id, 'warehouse_id' => $line->warehouse_id, 'size' => $size, 'required' => 0.0, 'unmet' => 0.0];
                $wanted[$key]['required'] = round($wanted[$key]['required'] + $quantity, 4);
                $wanted[$key]['unmet'] = round($wanted[$key]['unmet'] + $remaining, 4);
            }

            $this->refuseShortfalls($locked, $wanted, $pickedByLot, $remainingByLot, $lotsByItem);

            $actualCost = 0.0;
            $pricedCost = 0.0;
            /** @var array<string, float> $creditByAccount */
            $creditByAccount = [];
            $position = (int) $lines->max('position') + 1;

            foreach ($lines as $line) {
                if ($line->stock_lot_id !== null) {
                    $planned = [['lot' => $lotsByItem[$line->inventory_item_id]->firstWhere('id', $line->stock_lot_id), 'quantity' => round((float) $line->quantity, 4)]];
                } else {
                    $planned = $draws[$line->id];
                }

                // Entered units per stock unit, to share an entry in barrels over the split.
                $uomRatio = $line->uom_quantity === null ? null : (float) $line->uom_quantity / (float) $line->quantity;

                // A line that spans lots becomes one line per lot.
                foreach ($planned as $index => $draw) {
                    $target = $line;

                    if ($index > 0) {
                        $target = AssemblyOrderLine::create([
                            'assembly_order_id' => $locked->id,
                            'inventory_item_id' => $line->inventory_item_id,
                            'quantity' => $draw['quantity'],
                            'length_m' => $line->length_m,
                            'width_m' => $line->width_m,
                            'height_m' => $line->height_m,
                            'warehouse_id' => $line->warehouse_id,
                            'unit_price' => $line->unit_price,
                            'uom' => $line->uom,
                            'position' => $position++,
                        ]);
                    }

                    $target->stock_lot_id = $draw['lot']->id;
                    $target->warehouse_id = $draw['lot']->warehouse_id;
                    $target->quantity = $draw['quantity'];
                    $target->uom_quantity = $uomRatio === null ? null : round($draw['quantity'] * $uomRatio, 4);

                    $cost = $this->drawLine($locked, $target, $draw['lot'], $draw['quantity']);
                    $actualCost = round($actualCost + $cost['value'], 4);
                    $creditByAccount[$cost['account']] = round(($creditByAccount[$cost['account']] ?? 0) + $cost['value'], 4);
                    $pricedCost = round($pricedCost + ($target->unit_price === null
                        ? $cost['value']
                        : round($draw['quantity'] * (float) $target->unit_price, 4)), 4);
                }
            }

            // FUR-06: the labour logged on the order joins the product's cost.
            $laborCost = round((float) AssemblyOrderLaborLog::query()->where('assembly_order_id', $locked->id)->sum('amount'), 4);
            $totalCost = round($pricedCost + $laborCost, 4);
            $variance = round($pricedCost - $actualCost, 4);

            $shares = self::splitCost($totalCost, $outputs);
            $journalLines = [];
            $finishedLot = null;

            foreach ($outputs as $index => $output) {
                $product = $products[$output->id];
                $share = $shares[$index];
                $quantity = round((float) $output->quantity, 4);
                $lotNumber = 'FG-'.$locked->number.($index === 0 ? '' : '-O'.($index + 1));
                $lots = $this->stockOutput($locked, $output, $product, self::finishedLots($lotNumber, $quantity, $share));

                $output->update([
                    'total_cost' => $share,
                    'unit_cost' => round($share / $quantity, 4),
                    'stock_lot_id' => $lots[0]->id,
                    'remainder_stock_lot_id' => isset($lots[1]) ? $lots[1]->id : null,
                ]);

                if ($share > 0) {
                    $journalLines[] = [
                        'account_code' => InventoryAccounts::forItem($product),
                        'debit' => $share,
                        'operating_unit_id' => $unitId,
                        'memo' => "{$product->code} — {$lots[0]->lot_number}",
                    ];
                }

                $finishedLot ??= $lots[0];
            }

            foreach ($creditByAccount as $account => $amount) {
                if ($amount <= 0) {
                    continue;
                }

                $journalLines[] = [
                    'account_code' => (string) $account,
                    'credit' => $amount,
                    'operating_unit_id' => $unitId,
                ];
            }

            if ($laborCost > 0) {
                // Payroll expensed these wages to 57; 58 moves them into the product.
                $journalLines[] = [
                    'account_code' => LedgerAccounts::APPLIED_LABOR,
                    'credit' => $laborCost,
                    'operating_unit_id' => $unitId,
                    'memo' => 'labour logged on the order',
                ];
            }

            if ($variance != 0.0) {
                $journalLines[] = [
                    'account_code' => LedgerAccounts::INVENTORY_VARIANCE,
                    ($variance > 0 ? 'credit' : 'debit') => abs($variance),
                    'operating_unit_id' => $unitId,
                    'memo' => 'entered material prices against actual cost',
                ];
            }

            // A zero-cost build moves no value, and postJournal refuses an empty entry.
            $entry = $journalLines === [] ? null : $this->accountingService->postJournal(
                "Manufacturing invoice {$locked->number}",
                $journalLines,
                self::SOURCE_TYPE,
                $locked->id,
                OperatingUnit::withoutGlobalScopes()->whereKey($unitId)->value('company_id'),
                false,
                $user->id,
            );

            if ($recordVersion !== null) {
                $locked->record_version = $recordVersion;
            }

            $locked->status = AssemblyOrderStatus::Completed;
            $locked->total_cost = $totalCost;
            $locked->labor_cost = $laborCost;
            $locked->materials_actual_cost = $actualCost;
            $locked->variance_amount = $variance;
            $locked->finished_stock_lot_id = $finishedLot->id;
            $locked->journal_entry_id = $entry?->id;
            $locked->completed_by_user_id = $user->id;
            $locked->completed_at = now();
            $locked->save();

            return $locked;
        });
    }

    /**
     * Cancel a draft. Nothing was reserved, so nothing is released.
     *
     * @throws LedgerRuleException
     */
    public function cancel(AssemblyOrder $order, ?int $recordVersion = null): AssemblyOrder
    {
        return DB::transaction(function () use ($order, $recordVersion): AssemblyOrder {
            $locked = $this->lock($order);
            $this->ensureVersion($locked, $recordVersion);
            $this->ensureTransition($locked, AssemblyOrderStatus::Cancelled);

            if ($recordVersion !== null) {
                $locked->record_version = $recordVersion;
            }

            $locked->status = AssemblyOrderStatus::Cancelled;
            $locked->cancelled_at = now();
            $locked->save();

            return $locked;
        });
    }

    /**
     * The order as the API returns it, with its cost breakdown.
     *
     * @return array<string, mixed>
     */
    public function present(AssemblyOrder $order): array
    {
        $order->loadMissing([
            'finishedItem:id,name,code,item_type,unit_of_measure',
            'outputWarehouse:id,name,operating_unit_id',
            'bundle:id,name',
            'finishedStockLot:id,lot_number,quantity,unit_cost,status,warehouse_id',
            'journalEntry:id,reference,entry_date',
            'createdBy:id,name',
            'completedBy:id,name',
            'lines.inventoryItem:id,name,code,item_type,unit_of_measure',
            'lines.stockLot:id,lot_number,quantity,unit_cost,status,warehouse_id,bin_location',
            'lines.warehouse:id,name',
            'outputs.inventoryItem:id,name,code,item_type,unit_of_measure',
            'outputs.warehouse:id,name',
            'laborLogs.employee:id,entity_id,labor_role',
            'laborLogs.employee.entity:id,name',
        ]);

        $lines = $order->lines
            ->map(fn (AssemblyOrderLine $line): array => [
                ...$line->withoutRelations()->toArray(),
                'inventory_item' => $line->inventoryItem,
                'stock_lot' => $line->stockLot,
                'warehouse' => $line->warehouse,
                'total_cost' => $line->unit_cost === null ? null : round((float) $line->quantity * (float) $line->unit_cost, 4),
                // What the line adds to the invoice: the entered price, else the actual cost.
                'priced_total' => ($line->unit_price ?? $line->unit_cost) === null
                    ? null
                    : round((float) $line->quantity * (float) ($line->unit_price ?? $line->unit_cost), 4),
            ])
            ->all();

        $total = $order->total_cost === null ? null : round((float) $order->total_cost, 4);

        // Every lot the order produced (two when one unit carries the rounding remainder).
        $finishedLots = StockLot::withoutGlobalScopes()
            ->whereIn('id', InventoryMovement::withoutGlobalScopes()
                ->where('reference_document_type', self::SOURCE_TYPE)
                ->where('reference_id', $order->id)
                ->where('movement_type', 'production_output')
                ->select('stock_lot_id'))
            ->orderBy('lot_number')
            ->get(['id', 'lot_number', 'inventory_item_id', 'quantity', 'unit_cost', 'status', 'warehouse_id']);

        $outputs = $order->outputs
            ->map(fn (AssemblyOrderOutput $output): array => [
                ...$output->withoutRelations()->toArray(),
                'inventory_item' => $output->inventoryItem,
                'warehouse' => $output->warehouse,
                'lots' => $finishedLots->where('inventory_item_id', $output->inventory_item_id)->values(),
            ])
            ->all();

        $estimable = collect($lines)->every(fn (array $line): bool => $line['priced_total'] !== null);

        return [
            ...$order->withoutRelations()->toArray(),
            'finished_item' => $order->finishedItem,
            'output_warehouse' => $order->outputWarehouse,
            'bundle' => $order->bundle,
            'finished_stock_lot' => $order->finishedStockLot,
            'finished_stock_lots' => $finishedLots,
            'journal_entry' => $order->journalEntry,
            'created_by' => $order->createdBy,
            'completed_by' => $order->completedBy,
            'lines' => $lines,
            'outputs' => $outputs,
            'labor_logs' => $order->laborLogs->map(fn (AssemblyOrderLaborLog $log): array => [
                ...$log->withoutRelations()->toArray(),
                'employee_name' => $log->employee?->entity?->name,
            ])->all(),
            'summary' => [
                'lines_total' => count($lines),
                'total_cost' => $total,
                // The first product's; each product carries its own in `outputs`.
                'unit_cost' => $order->outputs->first()?->unit_cost === null ? null : round((float) $order->outputs->first()->unit_cost, 4),
                // A draft's labour so far; a completed order's labour as costed.
                'labor_cost' => $order->labor_cost !== null
                    ? round((float) $order->labor_cost, 4)
                    : round((float) $order->laborLogs->sum('amount'), 4),
                'materials_cost' => $total === null ? null : round($total - (float) ($order->labor_cost ?? 0), 4),
                'materials_actual_cost' => $order->materials_actual_cost === null ? null : round((float) $order->materials_actual_cost, 4),
                'variance' => $order->variance_amount === null ? null : round((float) $order->variance_amount, 4),
                // A draft's materials, once every line has a price.
                'estimated_materials_cost' => $total === null && $estimable ? round(array_sum(array_column($lines, 'priced_total')), 4) : null,
            ],
        ];
    }

    /**
     * Draw one line's quantity from one lot: the `consumption` movement (via
     * drawFromLot, which also handles containers) and the line's actual cost.
     *
     * @return array{value: float, account: string}
     */
    private function drawLine(AssemblyOrder $order, AssemblyOrderLine $line, StockLot $lot, float $quantity): array
    {
        $unitCost = round((float) $lot->unit_cost, 4);

        $this->stockLots->drawFromLot(
            $lot,
            $quantity,
            'furniture_assembly',
            self::SOURCE_TYPE,
            $order->id,
            'consumption',
        );

        $line->unit_cost = $unitCost;
        $line->save();

        return [
            'value' => round($quantity * $unitCost, 4),
            'account' => InventoryAccounts::forLot($lot), // INV-11
        ];
    }

    /**
     * Available lots of an item in the unit's warehouses, oldest first, locked.
     * Lots of a foam batch that is not closed are left out: their cost is
     * still in work in process.
     *
     * @return Collection<int, StockLot>
     */
    private function availableLotsFor(string $itemId, string $unitId): Collection
    {
        return $this->drawableLots($unitId)
            ->with('inventoryItem')
            ->where('inventory_item_id', $itemId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Lots an order of the unit can draw: available, holding stock, in one of
     * the unit's warehouses, and not of a foam batch that is not closed.
     *
     * @return Builder<StockLot>
     */
    private function drawableLots(string $unitId): Builder
    {
        return StockLot::withoutGlobalScopes()
            ->where('status', 'available')
            ->where('quantity', '>', 0)
            ->whereNull('deleted_at')
            ->whereIn('warehouse_id', Warehouse::withoutGlobalScopes()->where('operating_unit_id', $unitId)->select('id'))
            ->where(fn (Builder $query) => $query->whereNull('production_batch_id')->orWhereNotIn(
                'production_batch_id',
                DB::table('production_batches')->where('status', '!=', ProductionBatchStatus::Closed->value)->select('id'),
            ));
    }

    /**
     * Refuse the completion, before anything moves, when stock cannot cover
     * it: each component (warehouse and size) the open lines cannot fill, and each
     * hand-picked lot asked for more than it holds.
     *
     * @param  array<string, array{inventory_item_id: string, warehouse_id: string|null, size: array{0: float, 1: float, 2: float}|null, required: float, unmet: float}>  $wanted
     * @param  array<string, float>  $pickedByLot
     * @param  array<string, float>  $remainingByLot
     * @param  array<string, Collection<int, StockLot>>  $lotsByItem
     *
     * @throws LedgerRuleException
     */
    private function refuseShortfalls(AssemblyOrder $order, array $wanted, array $pickedByLot, array $remainingByLot, array $lotsByItem): void
    {
        $shortfalls = [];
        $phrases = [];

        foreach ($wanted as $want) {
            if ($want['unmet'] <= 0) {
                continue;
            }

            $code = InventoryItem::withTrashed()->whereKey($want['inventory_item_id'])->value('code');
            $available = round($want['required'] - $want['unmet'], 4);
            $sizeLabel = $want['size'] === null ? '' : ' '.implode('×', array_map(fn (float $d): string => (string) $d, $want['size']));

            $warehouseName = $want['warehouse_id'] === null
                ? null
                : Warehouse::withoutGlobalScopes()->whereKey($want['warehouse_id'])->value('name');

            $shortfalls[] = [
                'inventory_item_id' => $want['inventory_item_id'],
                'warehouse_id' => $want['warehouse_id'],
                'warehouse_name' => $warehouseName,
                'code' => $code,
                'stock_lot_id' => null,
                'lot_number' => null,
                'length_m' => $want['size'][0] ?? null,
                'width_m' => $want['size'][1] ?? null,
                'height_m' => $want['size'][2] ?? null,
                'required' => $want['required'],
                'available' => $available,
            ];
            $where = $warehouseName === null ? '' : " in {$warehouseName}";
            $phrases[] = "{$code}{$sizeLabel}{$where}: need {$want['required']}, have {$available}";
        }

        foreach ($pickedByLot as $lotId => $picked) {
            if ($remainingByLot[$lotId] >= 0) {
                continue;
            }

            $lot = collect($lotsByItem)->flatten(1)->firstWhere('id', $lotId);
            $held = round((float) $lot->quantity, 4);

            $shortfalls[] = [
                'inventory_item_id' => $lot->inventory_item_id,
                'warehouse_id' => $lot->warehouse_id,
                'warehouse_name' => null,
                'code' => $lot->inventoryItem?->code,
                'stock_lot_id' => $lot->id,
                'lot_number' => $lot->lot_number,
                'length_m' => null,
                'width_m' => null,
                'height_m' => null,
                'required' => $picked,
                'available' => $held,
            ];
            $phrases[] = "lot {$lot->lot_number} ({$lot->inventoryItem?->code}): {$picked} picked, holds only {$held}";
        }

        if ($shortfalls === []) {
            return;
        }

        throw new LedgerRuleException(
            "Stock cannot cover the components of order {$order->number} — ".implode('، ', $phrases).'.',
            'INSUFFICIENT_STOCK',
            ['shortfalls' => $shortfalls],
        );
    }

    /**
     * The finished lot(s) for a build of $quantity costing $totalCost. When
     * the cost does not divide evenly, the main lot takes a unit cost rounded
     * down and the remainder rides on one unit of its own, so the lots sum
     * exactly to the value posted to 1134 (the convention of
     * ProductionBatchService and CutterWorkOrderService) and neither cost is
     * ever negative. Rounding down keeps the remainder at least one unit cost.
     * For a fractional quantity the main lot's unit cost steps down until its
     * value is a whole ten-thousandth. A build of one piece or less is a
     * single lot: a fraction of a piece cannot split, so its value rounds.
     *
     * Amounts are worked in ten-thousandths (the 4 dp of the stock columns).
     *
     * @return list<array{lot_number: string, quantity: float, unit_cost: float}>
     */
    private static function finishedLots(string $lotNumber, float $quantity, float $totalCost): array
    {
        $scale = 10000;
        $totalUnits = (int) round($totalCost * $scale);
        $quantityUnits = (int) round($quantity * $scale);
        // Rounded to 6 dp first so a float just under a whole ten-thousandth is not floored a step too far.
        $unitUnits = (int) floor(round($totalCost / $quantity * $scale, 6));

        if ($quantity <= 1 || self::lotValueUnits($quantityUnits, $unitUnits) === $totalUnits) {
            $unitCost = $quantity <= 1 ? round($totalCost / $quantity, 4) : $unitUnits / $scale;

            return [['lot_number' => $lotNumber, 'quantity' => $quantity, 'unit_cost' => $unitCost]];
        }

        $mainUnits = $quantityUnits - $scale;
        $step = intdiv($scale, self::gcd($mainUnits, $scale));
        $unitUnits = intdiv($unitUnits, $step) * $step;
        $remainderUnits = $totalUnits - (int) self::lotValueUnits($mainUnits, $unitUnits);

        return [
            ['lot_number' => $lotNumber, 'quantity' => $mainUnits / $scale, 'unit_cost' => $unitUnits / $scale],
            ['lot_number' => $lotNumber.'-2', 'quantity' => 1.0, 'unit_cost' => $remainderUnits / $scale],
        ];
    }

    /**
     * The value, in ten-thousandths, of a lot of $quantityUnits at
     * $unitCostUnits (both in ten-thousandths), or null when it is not a whole
     * ten-thousandth.
     */
    private static function lotValueUnits(int $quantityUnits, int $unitCostUnits): ?int
    {
        $divisor = self::gcd($quantityUnits, 10000);
        $step = intdiv(10000, $divisor);

        if ($unitCostUnits % $step !== 0) {
            return null;
        }

        return intdiv($quantityUnits, $divisor) * intdiv($unitCostUnits, $step);
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return abs($a);
    }

    /**
     * A row's piece size, or null unless all three dimensions are given.
     *
     * @param  array<string, mixed>  $row
     * @return array{0: float, 1: float, 2: float}|null
     */
    private static function rowSize(array $row): ?array
    {
        return LotSize::of($row['length_m'] ?? null, $row['width_m'] ?? null, $row['height_m'] ?? null);
    }

    /**
     * The products of a new order, checked, each with the unit its warehouse
     * belongs to. All must share one unit.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     *
     * @throws LedgerRuleException
     */
    private function resolveOutputs(array $data): array
    {
        $rows = $data['outputs'] ?? [[
            'inventory_item_id' => $data['finished_item_id'],
            'quantity' => $data['quantity'],
            'warehouse_id' => $data['output_warehouse_id'],
        ]];

        $outputs = [];
        $uoms = [];

        foreach (array_values($rows) as $row) {
            $product = InventoryItem::findOrFail($row['inventory_item_id']);
            $this->guardProductType($product);

            $quantity = round((float) $row['quantity'], 4);

            if ($quantity <= 0) {
                throw new LedgerRuleException('An assembly order must produce at least 0.0001.', 'INVALID_QUANTITY');
            }

            if (isset($outputs[$product->id])) {
                throw new LedgerRuleException("{$product->name} is listed twice among the products.", 'ASSEMBLY_DUPLICATE_OUTPUT');
            }

            $size = self::rowSize($row);
            // A lot without dimensions could never be drawn by size or priced by volume.
            $needsSize = in_array($product->item_type, ['cut_template_piece', 'slice'], true)
                || ($product->price_basis === 'm3' && $product->unit_of_measure !== 'm3');

            if ($size === null && $needsSize) {
                $size = LotSize::of($product->length_m, $product->width_m, $product->height_m);

                if ($size === null) {
                    throw new LedgerRuleException(
                        "{$product->name} is a sized piece; give its length, width and height.",
                        'ASSEMBLY_OUTPUT_SIZE_REQUIRED',
                        ['inventory_item_id' => $product->id],
                    );
                }
            }

            $outputs[$product->id] = [
                'inventory_item_id' => $product->id,
                'warehouse_id' => $row['warehouse_id'],
                'unit_id' => Warehouse::withoutGlobalScopes()->findOrFail($row['warehouse_id'])->operating_unit_id,
                'quantity' => $quantity,
                'length_m' => $size[0] ?? null,
                'width_m' => $size[1] ?? null,
                'height_m' => $size[2] ?? null,
                'cost_percent' => isset($row['cost_percent']) ? round((float) $row['cost_percent'], 4) : null,
            ];
            $uoms[] = (string) $product->unit_of_measure;
        }

        $outputs = array_values($outputs);

        if (count(array_unique(array_column($outputs, 'unit_id'))) > 1) {
            throw new LedgerRuleException('All warehouses of an order must belong to one operating unit.', 'ASSEMBLY_CROSS_UNIT');
        }

        $percents = array_filter(array_column($outputs, 'cost_percent'), fn ($percent): bool => $percent !== null);

        if ($percents === [] && count(array_unique($uoms)) > 1) {
            throw new LedgerRuleException(
                'Products measured in different units need a cost percentage each.',
                'ASSEMBLY_COST_PERCENT_REQUIRED',
            );
        }

        if ($percents !== [] && (count($percents) !== count($outputs) || abs(array_sum($percents) - 100) > 0.001)) {
            throw new LedgerRuleException(
                'Give every product a cost percentage, adding up to 100.',
                'ASSEMBLY_COST_PERCENT_INVALID',
                ['total' => round(array_sum($percents), 4)],
            );
        }

        return $outputs;
    }

    /**
     * @throws LedgerRuleException
     */
    private function guardProductType(InventoryItem $product): void
    {
        if ($product->item_type === 'foam_block' || $product->tracksContainers()) {
            throw new LedgerRuleException(
                "{$product->name} cannot be produced here: foam blocks come from foam batches, and container items are received through stock intake.",
                'ASSEMBLY_OUTPUT_NOT_ALLOWED',
                ['inventory_item_id' => $product->id, 'item_type' => $product->item_type],
            );
        }
    }

    /**
     * A line names a component that is not one of the products, a positive
     * quantity (converted to the stock unit) and, optionally, a warehouse of
     * the order's unit, a price and a lot the order could draw.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $productIds
     * @return array<string, mixed>
     *
     * @throws LedgerRuleException
     */
    private function resolveLine(array $row, array $productIds, string $unitId): array
    {
        if (in_array($row['inventory_item_id'], $productIds, true)) {
            throw new LedgerRuleException('A product cannot be a component of itself.', 'ASSEMBLY_COMPONENT_IS_PRODUCT');
        }

        $item = InventoryItem::withTrashed()->findOrFail($row['inventory_item_id']);
        $units = $item->quantityUnits();
        $uom = filled($row['uom'] ?? null) ? (string) $row['uom'] : (string) $item->unit_of_measure;

        if (! isset($units[$uom])) {
            throw new LedgerRuleException(
                "{$item->name} cannot be entered in \"{$uom}\".",
                'ASSEMBLY_UOM_INVALID',
                ['inventory_item_id' => $item->id, 'allowed' => array_keys($units)],
            );
        }

        $quantity = round((float) $row['quantity'] * $units[$uom], 4);

        if ($quantity <= 0) {
            throw new LedgerRuleException('A component quantity must be at least 0.0001.', 'INVALID_QUANTITY');
        }

        $warehouseId = $row['warehouse_id'] ?? null;

        if ($warehouseId !== null && Warehouse::withoutGlobalScopes()->whereKey($warehouseId)->value('operating_unit_id') !== $unitId) {
            throw new LedgerRuleException('All warehouses of an order must belong to one operating unit.', 'ASSEMBLY_CROSS_UNIT');
        }

        $size = self::rowSize($row);
        $lotId = $row['stock_lot_id'] ?? null;

        if ($lotId !== null) {
            $lot = $this->drawableLots($unitId)
                ->where('inventory_item_id', $item->id)
                ->when($warehouseId !== null, fn (Builder $query) => $query->where('warehouse_id', $warehouseId))
                ->whereKey($lotId)
                ->first();

            if ($lot === null) {
                throw new LedgerRuleException(
                    'A chosen lot is not available stock of this component in the order\'s unit and warehouse.',
                    'ASSEMBLY_LOT_REJECTED',
                    ['stock_lot_id' => $lotId],
                );
            }

            if (! LotSize::matches($size, $lot)) {
                throw new LedgerRuleException(
                    "Lot {$lot->lot_number} is not the size of this component.",
                    'ASSEMBLY_LOT_SIZE_MISMATCH',
                    ['stock_lot_id' => $lotId],
                );
            }
        }

        return [
            'inventory_item_id' => $item->id,
            'stock_lot_id' => $lotId,
            'warehouse_id' => $warehouseId,
            'quantity' => $quantity,
            'uom' => $uom === (string) $item->unit_of_measure ? null : $uom,
            'uom_quantity' => $uom === (string) $item->unit_of_measure ? null : round((float) $row['quantity'], 4),
            'unit_price' => isset($row['unit_price']) ? round((float) $row['unit_price'], 4) : null,
            'length_m' => $size[0] ?? null,
            'width_m' => $size[1] ?? null,
            'height_m' => $size[2] ?? null,
        ];
    }

    /**
     * Each product's share of the order's cost: by cost percentage, or by
     * quantity when none is given (so every unit costs the same). The last
     * product that carries any cost takes the rounding remainder.
     *
     * @param  Collection<int, AssemblyOrderOutput>  $outputs
     * @return list<float>
     */
    private static function splitCost(float $totalCost, Collection $outputs): array
    {
        // Percentages are given for every product or for none (resolveOutputs).
        $weights = $outputs
            ->map(fn (AssemblyOrderOutput $output): float => (float) ($output->cost_percent ?? $output->quantity))
            ->values()
            ->all();

        $totalUnits = (int) round($totalCost * 10000);
        $weightTotal = array_sum($weights);
        $last = max(array_keys(array_filter($weights, fn (float $weight): bool => $weight > 0)));
        $shares = [];
        $given = 0;

        foreach ($weights as $index => $weight) {
            $units = $index === $last ? 0 : (int) floor(round($totalUnits * $weight / $weightTotal, 6));
            $given += $units;
            $shares[$index] = $units;
        }

        $shares[$last] = $totalUnits - $given;

        return array_map(fn (int $units): float => $units / 10000, $shares);
    }

    /**
     * Put one product's lot(s) into its warehouse through `production_output`
     * movements.
     *
     * @param  list<array{lot_number: string, quantity: float, unit_cost: float}>  $planned
     * @return list<StockLot>
     */
    private function stockOutput(AssemblyOrder $order, AssemblyOrderOutput $output, InventoryItem $product, array $planned): array
    {
        $bin = ItemStockLevel::binFor($product->id, $output->warehouse_id);
        $lots = [];

        foreach ($planned as $plan) {
            $lot = StockLot::create([
                'inventory_item_id' => $product->id,
                'warehouse_id' => $output->warehouse_id,
                'bin_location' => $bin,
                'lot_number' => $plan['lot_number'],
                'quantity' => $plan['quantity'],
                'unit_cost' => $plan['unit_cost'],
                'length_m' => $output->length_m,
                'width_m' => $output->width_m,
                'height_m' => $output->height_m,
                'status' => 'available',
            ]);

            InventoryMovement::create([
                'operating_unit_id' => $order->operating_unit_id,
                'stock_lot_id' => $lot->id,
                'to_warehouse_id' => $output->warehouse_id,
                'sku' => $product->code ?? 'ITEM',
                'movement_type' => 'production_output',
                'quantity_delta' => $plan['quantity'],
                'unit_cost' => $plan['unit_cost'],
                'reason' => 'furniture_assembled',
                'reference_document_type' => self::SOURCE_TYPE,
                'reference_id' => $order->id,
            ]);

            $lots[] = $lot;
        }

        return $lots;
    }

    private function lock(AssemblyOrder $order): AssemblyOrder
    {
        return AssemblyOrder::withoutGlobalScopes()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * A stale record_version is refused before anything is drawn (409).
     *
     * @throws OptimisticLockConflictException
     */
    private function ensureVersion(AssemblyOrder $order, ?int $recordVersion): void
    {
        if ($recordVersion !== null && $recordVersion !== (int) $order->record_version) {
            throw new OptimisticLockConflictException;
        }
    }

    /**
     * @throws LedgerRuleException
     */
    private function ensureTransition(AssemblyOrder $order, AssemblyOrderStatus $target): void
    {
        if (! $order->status->canTransitionTo($target)) {
            throw new LedgerRuleException(
                "Order {$order->number} is {$order->status->value} and cannot be {$target->value}.",
                'ASSEMBLY_STATUS_INVALID',
                ['status' => $order->status->value],
            );
        }
    }
}
