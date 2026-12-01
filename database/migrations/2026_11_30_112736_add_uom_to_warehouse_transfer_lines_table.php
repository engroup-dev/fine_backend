<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A transfer line may be entered in the item's container unit (barrels)
     * instead of its stock unit (kg). `quantity` stays in the stock unit — it
     * is what moves — and these two keep what the user actually typed.
     */
    public function up(): void
    {
        Schema::table('warehouse_transfer_lines', function (Blueprint $table): void {
            $table->string('uom', 50)->nullable()->after('quantity');
            $table->decimal('uom_quantity', 15, 4)->nullable()->after('uom');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_transfer_lines', function (Blueprint $table): void {
            $table->dropColumn(['uom', 'uom_quantity']);
        });
    }
};
