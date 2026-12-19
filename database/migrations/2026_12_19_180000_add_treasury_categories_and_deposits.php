<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treasury_expense_items', function (Blueprint $table) {
            $table->string('category', 30)->nullable();
            $table->foreignId('employee_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->foreignId('advance_request_id')->nullable()->constrained('employee_advance_requests')->nullOnDelete();
        });

        Schema::create('treasury_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('treasury_expense_id')->constrained('treasury_expenses')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('title');
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_deposits');

        Schema::table('treasury_expense_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('advance_request_id');
            $table->dropConstrainedForeignId('employee_id');
            $table->dropColumn('category');
        });
    }
};
