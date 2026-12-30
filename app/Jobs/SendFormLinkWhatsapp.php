<?php

namespace App\Jobs;

use App\Domain\Conversations\DeliveryService;
use App\Models\FormLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * What the customer is told on WhatsApp after he sends his form (receipt, or "you applied before").
 * Live 2026-12-30: it was sent inside the submit request. A number sends one message every 1-2
 * minutes, Apache gives up after 30 s, so he saw a 504 although his request was saved.
 */
class SendFormLinkWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // same limits as SendWhatsappStatusNotification: the send may wait minutes in the worker
    public int $timeout = 600;

    public int $backoff = 60;

    public int $maxExceptions = 5;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    /** @param  string  $dedupeKey  a retry is the same message, never a second one */
    public function __construct(
        public int $formLinkId,
        public string $text,
        public string $dedupeKey,
        public bool $isReceipt = false,
    ) {
    }

    public function handle(DeliveryService $delivery): void
    {
        $link = FormLink::find($this->formLinkId);

        if (! $link?->conversation) {
            return;
        }

        $delivery->deliverForConversation($link->conversation, ['messages' => [$this->text]], 'bot', null, false, $this->dedupeKey);

        if ($this->isReceipt) {
            $link->update(['receipt_status' => 'sent']);
        }
    }

    /** Every try failed. */
    public function failed(?\Throwable $e): void
    {
        Log::warning('Form link message not delivered', ['form_link_id' => $this->formLinkId, 'key' => $this->dedupeKey, 'error' => $e?->getMessage()]);

        if ($this->isReceipt) {
            FormLink::find($this->formLinkId)?->update(['receipt_status' => 'failed']);
        }
    }
}
