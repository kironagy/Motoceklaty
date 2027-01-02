<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The WhatsApp number really linked to a bot and since when (whatsapp:watch-sessions keeps both):
 * a new number warms up on low caps (App\Domain\Bots\NumberWarmup).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_bots', function (Blueprint $table) {
            $table->string('linked_phone', 32)->nullable();
            $table->timestamp('linked_phone_since')->nullable();
        });

        // The numbers already working are as old as their bot, so they are not slowed down. Bot 96 is
        // left empty: its number (changed about 2026-12-25) was banned on 2027-01-02, so whatever is
        // linked to it next starts its warm-up from day one.
        DB::table('whatsapp_bots')->where('id', '!=', 96)->update(['linked_phone_since' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('whatsapp_bots', function (Blueprint $table) {
            $table->dropColumn(['linked_phone', 'linked_phone_since']);
        });
    }
};
