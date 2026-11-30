<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Owner 2026-11-30: a request he files through «عصفورة» - the data and photos until he says «ارفع». */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asfoora_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asfoora_chat_id')->constrained('asfoora_chats')->cascadeOnDelete();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->json('data')->nullable();
            $table->json('files')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('reviewed_hash', 64)->nullable();
            $table->unsignedBigInteger('reviewed_message_id')->nullable();
            $table->unsignedBigInteger('installment_request_id')->nullable();
            $table->timestamps();
            $table->index(['asfoora_chat_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asfoora_drafts');
    }
};
