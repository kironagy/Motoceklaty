<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('letters', function (Blueprint $table) {
            $table->string('company_customer_name')->nullable()->after('customer_name');
            $table->string('payment_type', 20)->nullable();
            $table->string('withdrawal_number')->nullable();
            $table->decimal('withdrawn_amount', 12, 2)->nullable();
            $table->string('fees_type', 20)->nullable();
            $table->string('dealer', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('letters', function (Blueprint $table) {
            $table->dropColumn(['company_customer_name', 'payment_type', 'withdrawal_number', 'withdrawn_amount', 'fees_type', 'dealer']);
        });
    }
};
