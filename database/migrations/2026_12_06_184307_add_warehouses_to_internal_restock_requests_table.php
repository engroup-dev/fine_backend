<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A restock may name the warehouse it draws from (in the source unit) and the
 * one it lands in (in the requesting unit) — a sub-warehouse included, e.g.
 * the main raw-materials store into the production department's store. Both
 * stay optional: left empty, the draw spans the source unit and the goods land
 * in the requesting unit's first warehouse, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('internal_restock_requests', function (Blueprint $table) {
            $table->foreignUuid('source_warehouse_id')->nullable()->after('source_unit_id')->constrained('warehouses')->nullOnDelete();
            $table->foreignUuid('destination_warehouse_id')->nullable()->after('source_warehouse_id')->constrained('warehouses')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('internal_restock_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('destination_warehouse_id');
            $table->dropConstrainedForeignId('source_warehouse_id');
        });
    }
};
