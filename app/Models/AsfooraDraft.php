<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Owner 2026-11-30: a request he files through «عصفورة» - what he told her and the photos he sent,
 * checked as they come, until he confirms the summary and it becomes an installment request.
 */
class AsfooraDraft extends Model
{
    protected $fillable = ['asfoora_chat_id', 'staff_id', 'data', 'files', 'status', 'reviewed_hash', 'reviewed_message_id', 'installment_request_id'];

    protected $casts = ['data' => 'array', 'files' => 'array'];
}
