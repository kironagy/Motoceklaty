<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** وصل المرافق: a photo the staff attach to the request. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('installment_requests', 'utility_receipt_file')) {
            Schema::table('installment_requests', function (Blueprint $table) {
                $table->string('utility_receipt_file')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('installment_requests', function (Blueprint $table) {
            $table->dropColumn('utility_receipt_file');
        });
    }
};
