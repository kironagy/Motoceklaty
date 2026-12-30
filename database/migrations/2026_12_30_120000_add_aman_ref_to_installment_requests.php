<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** رقم طلب أمان: written when a request goes «تحت الاستعلام». Older requests stay without one. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('installment_requests', 'aman_ref')) {
            Schema::table('installment_requests', function (Blueprint $table) {
                $table->string('aman_ref', 100)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('installment_requests', function (Blueprint $table) {
            $table->dropColumn('aman_ref');
        });
    }
};
