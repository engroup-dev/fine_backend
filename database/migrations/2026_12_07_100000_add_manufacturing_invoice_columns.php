<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manufacturing invoice (voice note, Dec 2026): an assembly order produces one
 * or more products, each component names its source warehouse and may carry an
 * entered price. assembly_orders.finished_item_id / quantity /
 * output_warehouse_id stay as a mirror of the first product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assembly_order_outputs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('assembly_order_id')->constrained('assembly_orders')->restrictOnDelete();
            $table->foreignUuid('inventory_item_id')->constrained('inventory_items')->restrictOnDelete();
            $table->foreignUuid('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('length_m', 8, 3)->nullable();
            $table->decimal('width_m', 8, 3)->nullable();
            $table->decimal('height_m', 8, 3)->nullable();
            $table->decimal('cost_percent', 9, 4)->nullable(); // null = split by quantity
            $table->decimal('total_cost', 18, 4)->nullable();
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->foreignUuid('stock_lot_id')->nullable()->constrained('stock_lots')->restrictOnDelete();
            $table->foreignUuid('remainder_stock_lot_id')->nullable()->constrained('stock_lots')->restrictOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['assembly_order_id', 'inventory_item_id']);
        });

        Schema::table('assembly_order_lines', function (Blueprint $table): void {
            $table->foreignUuid('warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            // Per stock unit. Null = costed at the drawn lot's actual cost.
            $table->decimal('unit_price', 18, 4)->nullable();
            $table->string('uom', 50)->nullable();
            $table->decimal('uom_quantity', 18, 4)->nullable();
        });

        Schema::table('assembly_orders', function (Blueprint $table): void {
            $table->decimal('materials_actual_cost', 18, 4)->nullable();
            $table->decimal('variance_amount', 18, 4)->nullable(); // entered prices − actual, posted to 52
        });
    }

    public function down(): void
    {
        Schema::table('assembly_orders', function (Blueprint $table): void {
            $table->dropColumn(['materials_actual_cost', 'variance_amount']);
        });

        Schema::table('assembly_order_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('warehouse_id');
            $table->dropColumn(['unit_price', 'uom', 'uom_quantity']);
        });

        Schema::dropIfExists('assembly_order_outputs');
    }
};
