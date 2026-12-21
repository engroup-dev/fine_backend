<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User note (Dec 20, 2026): deferred (آجلة) purchase invoices. A local order
 * is either paid in cash on the order (the existing flow) or deferred: its
 * goods enter stock at receipt, owed on the supplier's account, and it is
 * paid later by voucher. Every existing order is a cash one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('payment_type', 20)->default('cash')->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn('payment_type');
        });
    }
};
