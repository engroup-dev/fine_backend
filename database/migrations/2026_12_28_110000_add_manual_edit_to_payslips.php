<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User note (Dec 26, 2026): payslips can be corrected by hand during review.
 * Keeps what payroll had calculated, who changed it, when and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payslips', function (Blueprint $table): void {
            $table->json('manual_edit')->nullable()->after('net_pay');
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table): void {
            $table->dropColumn('manual_edit');
        });
    }
};
