<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User note (Dec 26, 2026): the paper document behind a transfer between
 * treasuries or banks. Free text, optional and not unique, as on vouchers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_transfers', function (Blueprint $table): void {
            $table->string('document_number', 100)->nullable()->after('notes');
            $table->index('document_number');
        });
    }

    public function down(): void
    {
        Schema::table('treasury_transfers', function (Blueprint $table): void {
            $table->dropIndex(['document_number']);
            $table->dropColumn('document_number');
        });
    }
};
