<?php

namespace App\Domain\Bots;

use App\Models\WhatsappBot;
use Illuminate\Support\Facades\DB;

/**
 * Owner 2027-01-02: bot 96 got a new number and went from ~20 customers a day to 97 within days;
 * WhatsApp banned it (403). A new number now starts on a few customers a day and grows for two
 * weeks (config agent.delivery.warmup_daily_customers, one cap per day since it was linked).
 *
 * The cap holds back NEW customers only: whoever this number already answered is still answered,
 * so nobody is left in the middle of a conversation.
 */
class NumberWarmup
{
    /** @return array{day: int, days: int, per_day: int, per_hour: int}|null null = not warming up */
    public static function for(WhatsappBot $bot): ?array
    {
        $steps = array_values((array) config('agent.delivery.warmup_daily_customers', []));

        if ($steps === [] || ! $bot->linked_phone_since) {
            return null;
        }

        $index = max(0, (int) floor($bot->linked_phone_since->diffInHours(now()) / 24));

        if (! isset($steps[$index])) {
            return null;
        }

        // a warning from WhatsApp lowers these caps too
        $perDay = max(1, (int) floor($steps[$index] * WhatsappBot::limitFactor($bot->activeLimit())));

        return [
            'day' => $index + 1,
            'days' => count($steps),
            'per_day' => $perDay,
            // the day is not spent in one burst
            'per_hour' => max(5, (int) ceil($perDay / 6)),
        ];
    }

    /** Different customers this number wrote to since $since. */
    public static function customersSince(int $botId, $since): int
    {
        return (int) DB::table('whatsapp_messages')->where('whatsapp_bot_id', $botId)->where('direction', 'outgoing')
            ->where('delivery_status', 'sent')->where('created_at', '>=', $since)->distinct()->count('whatsapp_conversation_id');
    }

    public static function isFull(WhatsappBot $bot): bool
    {
        $warm = self::for($bot);

        return $warm !== null
            && (self::customersSince($bot->id, now()->subDay()) >= $warm['per_day']
                || self::customersSince($bot->id, now()->subHour()) >= $warm['per_hour']);
    }

    /** @return array<int, string> bot id => since when its number is linked, for numbers that take no new customer now */
    public static function fullBots(?int $onlyBotId = null): array
    {
        return WhatsappBot::where('is_active', true)->whereNotNull('linked_phone_since')
            ->when($onlyBotId, fn ($q) => $q->whereKey($onlyBotId))->get()
            ->filter(fn (WhatsappBot $bot) => self::isFull($bot))
            ->mapWithKeys(fn (WhatsappBot $bot) => [(int) $bot->id => $bot->linked_phone_since->toDateTimeString()])->all();
    }
}
