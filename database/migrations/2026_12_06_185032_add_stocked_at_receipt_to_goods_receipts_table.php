<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A foreign import's goods now enter stock and the ledger when they are
 * received; close only adds the landed costs. The flag says which path a
 * receipt took, so close never posts the goods a second time — and receipts
 * made before the change (false) keep the old all-at-close path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->boolean('stocked_at_receipt')->default(false)->after('received_qty');
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropColumn('stocked_at_receipt');
        });
    }
};
