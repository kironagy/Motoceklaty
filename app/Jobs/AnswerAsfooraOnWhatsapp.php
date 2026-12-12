<?php

namespace App\Jobs;

use App\Domain\Asfoora\AsfooraWhatsapp;
use App\Models\AsfooraMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Live 2026-12-06: two of her WhatsApp answers («لسه برضو؟؟»، «حدثهم») never came - they were made
 * after the web request ended, in a PHP-FPM worker that died with them and left no trace. Her answers
 * are made by their own queue worker (queue «asfoora», long timeout); a failed one tells him so.
 */
class AnswerAsfooraOnWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'asfoora';

    /** a sort of a few hundred requests is many AI calls */
    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public int $answerId, public int $staffId, public int $botId, public string $jid, public ?string $quote)
    {
        // her own connection waits long enough for a long answer (config queue.connections.asfoora)
        if (config('queue.default') === 'database') {
            $this->onConnection(self::QUEUE);
        }
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        AsfooraWhatsapp::answer($this->answerId, $this->staffId, $this->botId, $this->jid, $this->quote);
    }

    public function failed(?\Throwable $e): void
    {
        $answer = AsfooraMessage::find($this->answerId);
        if ($answer && ($answer->meta['pending'] ?? false)) {
            $answer->update(['content' => 'معلش، الرد ده ما كملش.', 'meta' => ['error' => mb_substr((string) $e?->getMessage(), 0, 300)]]);
        }
        AsfooraWhatsapp::send($this->botId, $this->jid, 'معلش، ما لحقتش أخلّص الرد ده. ابعتلي السؤال تاني أو خليه أصغر (فترة أقصر مثلاً).', $this->quote, 'asf_fail_'.$this->answerId);
    }
}
