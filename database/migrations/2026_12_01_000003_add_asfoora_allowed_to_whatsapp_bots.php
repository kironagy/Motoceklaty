<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 2026-12-01: on «عصفورة»'s number he lists the numbers she answers in the WhatsApp group,
 * each with the employee it belongs to (she answers him with that employee's rights).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_bots', function (Blueprint $table) {
            $table->json('asfoora_allowed')->nullable()->after('mode');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_bots', function (Blueprint $table) {
            $table->dropColumn('asfoora_allowed');
        });
    }
};
