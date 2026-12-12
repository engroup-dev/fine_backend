<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User note (Dec 10, 2026): a voucher on a bank account carries the bank's own
 * transaction number, so it can be matched against the bank statement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->string('bank_reference', 100)->nullable()->after('payee');
            $table->index('bank_reference');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->dropIndex(['bank_reference']);
            $table->dropColumn('bank_reference');
        });
    }
};
