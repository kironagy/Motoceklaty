<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 2026-12-01: «عصفورة» answers in a WhatsApp group (mention her) and in her own number's chat.
 * Each group (or private chat) is one conversation of hers per owner, so she keeps its history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asfoora_chats', function (Blueprint $table) {
            $table->unsignedBigInteger('whatsapp_bot_id')->nullable()->after('title');
            $table->string('whatsapp_jid', 100)->nullable()->after('whatsapp_bot_id');
            $table->index(['staff_id', 'whatsapp_jid']);
        });
    }

    public function down(): void
    {
        Schema::table('asfoora_chats', function (Blueprint $table) {
            $table->dropIndex(['staff_id', 'whatsapp_jid']);
            $table->dropColumn(['whatsapp_bot_id', 'whatsapp_jid']);
        });
    }
};
