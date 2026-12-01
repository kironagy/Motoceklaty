<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server 2026-12-01: each bot's worker claims its next turn with SELECT ... FOR UPDATE on
 * (bot, status, process_after). With only a status index, MySQL scanned and locked the matching
 * rows of EVERY bot, so workers of different bots locked each other's rows in opposite order
 * (~300 deadlocks a day). With this index each worker locks only its own bot's rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_message_jobs', function (Blueprint $table) {
            $table->index(['whatsapp_bot_id', 'status', 'process_after'], 'wmj_bot_status_process_after_idx');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_message_jobs', function (Blueprint $table) {
            $table->dropIndex('wmj_bot_status_process_after_idx');
        });
    }
};
