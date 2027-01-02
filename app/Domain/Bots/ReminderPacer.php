<?php

namespace App\Domain\Bots;

use App\Models\WhatsappBot;
use Illuminate\Support\Facades\Cache;

/**
 * Owner 2027-01-02: reminders held back overnight all left at 9:00 (bot 96 sent 23 in 50 minutes to
 * customers silent for hours, and was banned 8 minutes later). Each number now sends one reminder
 * every several minutes, at most so many a day; the rest wait for their turn.
 */
class ReminderPacer
{
    public function allows(WhatsappBot $bot): bool
    {
        if ($bot->activeLimit() !== null) {
            return false; // WhatsApp warned or restricted it: it only answers who writes
        }

        $warming = NumberWarmup::for($bot) !== null;

        if ($warming && NumberWarmup::isFull($bot)) {
            return false;
        }

        $sent = $this->sent($bot);
        $max = (int) config('agent.reminders.'.($warming ? 'warmup_max_per_day' : 'max_per_day'));

        return count($sent) < $max && ($sent === [] || now()->timestamp >= end($sent)['next']);
    }

    /** Called before the send: one that fails half way still counts, so a bad number is not tried in a row. */
    public function record(WhatsappBot $bot): void
    {
        $gap = (int) config('agent.reminders.'.(NumberWarmup::for($bot) !== null ? 'warmup_gap_minutes' : 'gap_minutes'));
        $sent = $this->sent($bot);
        // not on a fixed beat: up to half the gap more
        $sent[] = ['at' => now()->timestamp, 'next' => now()->timestamp + random_int($gap * 60, (int) ($gap * 90))];

        Cache::put($this->key($bot), $sent, now()->addDay());
    }

    /** @return list<array{at: int, next: int}> the last 24 hours */
    private function sent(WhatsappBot $bot): array
    {
        return array_values(array_filter((array) Cache::get($this->key($bot), []), fn ($s) => $s['at'] > now()->subDay()->timestamp));
    }

    private function key(WhatsappBot $bot): string
    {
        return 'reminders-sent:'.$bot->id;
    }
}
