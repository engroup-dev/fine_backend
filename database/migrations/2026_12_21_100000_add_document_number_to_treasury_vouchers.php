<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User note (Dec 20, 2026): a receipt or payment voucher records the number of
 * the paper document behind it (invoice, receipt book, cheque stub). Optional,
 * and not unique: two vouchers may settle the same document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->string('document_number', 100)->nullable()->after('bank_reference');
            $table->index('document_number');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_vouchers', function (Blueprint $table): void {
            $table->dropIndex(['document_number']);
            $table->dropColumn('document_number');
        });
    }
};
