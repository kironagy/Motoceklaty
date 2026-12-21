<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** كشف الحساب: photos (one or more) staff attach to an employee's request. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('installment_requests', 'account_statement_files')) {
            Schema::table('installment_requests', function (Blueprint $table) {
                $table->json('account_statement_files')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('installment_requests', function (Blueprint $table) {
            $table->dropColumn('account_statement_files');
        });
    }
};
