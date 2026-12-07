<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FUR-06 / HR-05 (user note, Dec 2026): sewing and other workshop labour
 * becomes part of a furniture product's cost. Hours are logged against a
 * draft assembly order with the role's rate snapshotted at the work date;
 * completion adds the total to the finished lots.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assembly_order_labor_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('assembly_order_id')->constrained('assembly_orders')->cascadeOnDelete();
            $table->foreignUuid('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('role', 100);
            $table->date('work_date');
            $table->decimal('hours', 10, 4);
            $table->decimal('hourly_rate', 18, 4);
            $table->decimal('amount', 18, 4);
            $table->string('notes', 255)->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('assembly_order_id');
        });

        Schema::table('assembly_orders', function (Blueprint $table) {
            $table->decimal('labor_cost', 18, 4)->nullable()->after('total_cost');
        });
    }

    public function down(): void
    {
        Schema::table('assembly_orders', function (Blueprint $table) {
            $table->dropColumn('labor_cost');
        });

        Schema::dropIfExists('assembly_order_labor_logs');
    }
};
