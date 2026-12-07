<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Give every existing assembly order its single product row, and record that
 * completed ones carried no price variance. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('assembly_orders')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('assembly_order_outputs')
                ->whereColumn('assembly_order_outputs.assembly_order_id', 'assembly_orders.id'))
            ->orderBy('id')
            ->get()
            ->each(function (object $order): void {
                $remainderLotId = $order->finished_stock_lot_id === null ? null : DB::table('inventory_movements')
                    ->where('reference_document_type', 'AssemblyOrder')
                    ->where('reference_id', $order->id)
                    ->where('movement_type', 'production_output')
                    ->where('stock_lot_id', '!=', $order->finished_stock_lot_id)
                    ->value('stock_lot_id');

                DB::table('assembly_order_outputs')->insert([
                    'id' => (string) Str::uuid(),
                    'assembly_order_id' => $order->id,
                    'inventory_item_id' => $order->finished_item_id,
                    'warehouse_id' => $order->output_warehouse_id,
                    'quantity' => $order->quantity,
                    'cost_percent' => 100,
                    'total_cost' => $order->total_cost,
                    'unit_cost' => $order->total_cost === null ? null : round((float) $order->total_cost / (float) $order->quantity, 4),
                    'stock_lot_id' => $order->finished_stock_lot_id,
                    'remainder_stock_lot_id' => $remainderLotId,
                    'position' => 0,
                    'created_at' => $order->created_at,
                    'updated_at' => $order->updated_at,
                ]);

                if ($order->status === 'completed') {
                    DB::table('assembly_orders')->where('id', $order->id)->update([
                        'materials_actual_cost' => round((float) $order->total_cost - (float) ($order->labor_cost ?? 0), 4),
                        'variance_amount' => 0,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // The rows go with the table in the previous migration.
    }
};
