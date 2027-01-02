<?php

namespace App\Console\Commands;

use App\Models\WhatsappBot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Owner 2026-11-09: "the bot answers some customers and not others". Bots 96, 101 and 104 had been
 * logged out by WhatsApp for one to three days (99 twice that day) while the dashboard still said
 * "qr" / active - every customer writing to those numbers got nothing and nobody knew. The worker
 * is the truth: this copies what it reports into whatsapp_bots.session_status and tells the owner
 * on WhatsApp (through a bot that IS connected) which numbers need their QR scanned again.
 */
class WatchWhatsappSessions extends Command
{
    protected $signature = 'whatsapp:watch-sessions {--quiet-alerts : update the status only}';

    protected $description = 'Sync live WhatsApp session status from the worker and alert when an active bot is down';

    public function handle(): int
    {
        try {
            $response = Http::connectTimeout(5)->timeout(10)
                ->withHeaders(['X-BOT-TOKEN' => config('services.whatsapp.bot_token'), 'Accept' => 'application/json'])
                ->get(config('services.whatsapp.worker_url').'/status');
        } catch (\Throwable $e) {
            $this->alertOnce('worker', 'سيرفر الواتساب (whatsapp-worker) مش بيرد: '.$e->getMessage(), null);

            return self::FAILURE;
        }

        if (! $response->successful()) {
            $this->alertOnce('worker', 'سيرفر الواتساب (whatsapp-worker) رجّع '.$response->status(), null);

            return self::FAILURE;
        }

        $live = collect($response->json('sessions') ?? [])->keyBy(fn ($s) => (string) ($s['bot_id'] ?? ''));
        $connectedIds = $live->filter(fn ($s) => ($s['connected'] ?? false) === true)->keys()->map(fn ($id) => (int) $id)->all();
        $down = [];
        $restrictedBots = [];
        $warned = [];

        foreach (WhatsappBot::where('is_active', true)->get() as $bot) {
            $session = $live->get((string) $bot->id);
            $status = $session['status'] ?? 'not_running';
            $connected = ($session['connected'] ?? false) === true;
            // Owner 2026-11-15 (Baileys rc14): connected, but WhatsApp itself restricts the number
            // (reachout timelock / new-chat cap) - its turns wait (ProcessWhatsappMessageJobs).
            $restricted = $connected && ($session['restricted'] ?? false) === true;

            if ($restricted) {
                $restrictedBots[] = [$bot, $session];
            }

            $changes = ['session_status' => $restricted ? 'restricted' : ($connected ? 'connected' : $status)];

            // Owner 2026-11-15: WhatsApp's warning / temporary restriction and when it ends. Kept while
            // the number is offline (the worker forgets it on a restart until WhatsApp tells it again).
            if ($connected) {
                $level = $session['limit_level'] ?? null;
                $changes += [
                    'wa_limit_level' => $level,
                    'wa_limit_until' => $level && ! empty($session['limit_until']) ? \Illuminate\Support\Carbon::parse($session['limit_until']) : null,
                    'wa_limit_since' => $level ? ($bot->wa_limit_level === $level ? ($bot->wa_limit_since ?? now()) : now()) : null,
                    'wa_limit_detail' => $level ? array_filter([
                        'reason' => $session['reachout_timelock']['type'] ?? null,
                        'used' => $session['new_chat_cap']['used'] ?? null,
                        'total' => $session['new_chat_cap']['total'] ?? null,
                    ], fn ($v) => $v !== null) : null,
                ];

                if ($level && in_array($level, ['first_warning', 'second_warning'], true)) {
                    $warned[] = [$bot, $level, $changes['wa_limit_until']];
                }
            }
            // Owner 2027-01-02: another number on this bot starts a warm-up (NumberWarmup). The first time
            // a number is seen, a date already there (bots older than this column) is kept.
            $phone = $connected ? ($session['phone'] ?? null) : null;
            if ($phone && $bot->linked_phone !== (string) $phone) {
                $changes['linked_phone'] = (string) $phone;
                $changes['linked_phone_since'] = $bot->linked_phone === null && $bot->linked_phone_since ? $bot->linked_phone_since : now();
            }
            if ($connected && $bot->session_status !== 'connected') {
                $changes['connected_at'] = now();
            }
            $bot->forceFill($changes)->save();

            if (! $connected) {
                $down[] = $bot;
            }
        }

        $this->line('connected: '.implode(',', $connectedIds).' | down: '.collect($down)->map(fn ($b) => "{$b->id}({$b->session_status})")->implode(','));
        $this->clearedBut('worker', []);

        // Owner 2026-12-17: ~200 «واقفة» alerts a day reached him. The key was the whole set of down bots,
        // so a bot that dropped and came back changed the set and every set was said again each hour.
        // Now each bot's problem is its own: said when it starts (or starts again after it was fixed),
        // reminded only after REMIND_HOURS, and never more than DAILY_CAP times a day for one bot.
        $downIds = collect($down)->map(fn ($b) => 'down:'.$b->id)->all();
        $restrictedIds = collect($restrictedBots)->map(fn ($p) => 'restricted:'.$p[0]->id)->all();
        $warnedIds = collect($warned)->map(fn ($w) => 'warned:'.$w[0]->id)->all();
        $this->clearedBut('down:', $downIds);
        $this->clearedBut('restricted:', $restrictedIds);
        $this->clearedBut('warned:', $warnedIds);

        if ($this->option('quiet-alerts')) {
            return self::SUCCESS;
        }

        $restrictedDue = array_values(array_filter($restrictedBots, fn ($p) => $this->due('restricted:'.$p[0]->id)));
        if ($restrictedDue !== []) {
            $lines = collect($restrictedDue)->map(fn ($pair) => "• {$pair[0]->name} (#{$pair[0]->id}) - ".(
                ($pair[1]['reachout_timelock'] ?? null)
                    ? 'واتساب منعه يكلّم أرقام جديدة لحد '.\Illuminate\Support\Carbon::parse($pair[1]['reachout_timelock']['until'])->timezone('Africa/Cairo')->format('m-d H:i')
                    : 'وصل للحد اللي واتساب مسموح بيه للمحادثات الجديدة'
            ))->implode("\n");
            $healthy = collect($connectedIds)->diff(collect($restrictedBots)->map(fn ($p) => (int) $p[0]->id))->first();

            $this->alertFor(collect($restrictedDue)->map(fn ($p) => 'restricted:'.$p[0]->id)->all(),
                "⛔ واتساب حاط قيد على الأرقام دي، والبوت وقّف الإرسال منها لحد ما القيد يتشال:\n{$lines}",
                $healthy);
        }

        $warnedDue = array_values(array_filter($warned, fn ($w) => $this->due('warned:'.$w[0]->id, $w[1])));
        if ($warnedDue !== []) {
            $lines = collect($warnedDue)->map(fn ($w) => "• {$w[0]->name} (#{$w[0]->id}) - ".($w[1] === 'first_warning'
                ? 'تحذير أول: البوت هيرد بنص السرعة'
                : 'تحذير تاني: البوت هيرد بربع السرعة ومش هيرد على الرسايل القديمة')
                .($w[2] ? ' لحد '.$w[2]->timezone('Africa/Cairo')->format('m-d H:i') : ''))->implode("\n");

            $this->alertFor(collect($warnedDue)->map(fn ($w) => 'warned:'.$w[0]->id)->all(),
                "⚠️ واتساب بعت تحذير للأرقام دي:\n{$lines}", $connectedIds[0] ?? null);
        }

        $downDue = array_values(array_filter($down, fn (WhatsappBot $b) => $this->due('down:'.$b->id)));
        if ($downDue !== []) {
            $why = fn (WhatsappBot $b) => match ($b->session_status) {
                'logged_out' => 'واتساب عمل تسجيل خروج، محتاج QR جديد',
                'qr' => 'مستني مسح QR',
                'not_running' => 'مش شغال على السيرفر، محتاج تشغيل ومسح QR',
                default => $b->session_status,
            };
            $lines = collect($downDue)->map(fn (WhatsappBot $b) => "• {$b->name} (#{$b->id}) - ".$why($b)
                .($this->wasAlerted('down:'.$b->id) ? ' (لسه واقف من '.$this->sinceText('down:'.$b->id).')' : ''))->implode("\n");
            // the others still down were already said - named in one line, not a new alert
            $others = collect($down)->reject(fn ($b) => in_array($b, $downDue, true))->map(fn ($b) => $b->name)->implode('، ');

            $this->alertFor(collect($downDue)->map(fn ($b) => 'down:'.$b->id)->all(),
                "⚠️ أرقام واتساب واقفة والعملاء اللي بيكلموها مش بيوصلهم رد:\n{$lines}"
                .($others !== '' ? "\n(ولسه واقفين من قبل: {$others})" : '')
                ."\nادخل صفحة البوتات وامسح الـ QR. بعد الربط البوت هيرد على الرسايل اللي وصلت وهو واقف.",
                $connectedIds[0] ?? null);
        }

        return self::SUCCESS;
    }

    /** a problem still there is said again only after this long */
    public const REMIND_HOURS = 12;

    /** at most this many alerts a day (Cairo) for one problem of one bot */
    public const DAILY_CAP = 2;

    private const STATE = 'whatsapp-alert-state:';

    /** the problems that were on and are not any more: the next time one of them happens it is new */
    private function clearedBut(string $prefix, array $stillOn): void
    {
        $index = Cache::get(self::STATE.'index', []);
        foreach ($index as $key) {
            if (str_starts_with($key, $prefix) && ! in_array($key, $stillOn, true)) {
                $state = Cache::get(self::STATE.$key);
                if ($state && ($state['active'] ?? false)) {
                    $state['active'] = false;
                    Cache::forever(self::STATE.$key, $state);
                }
            }
        }
    }

    /**
     * Whether this problem is to be said now: it is new (or back after it was fixed, or a different
     * $variant such as a second warning), or it was said REMIND_HOURS ago - and it was said fewer than
     * DAILY_CAP times today.
     */
    private function due(string $key, ?string $variant = null): bool
    {
        $state = Cache::get(self::STATE.$key) ?? [];
        $today = now('Africa/Cairo')->toDateString();
        $count = ($state['day'] ?? null) === $today ? (int) ($state['count'] ?? 0) : 0;
        if (! ($state['active'] ?? false) || ($state['variant'] ?? null) !== $variant) {
            // a new problem (or back after it was fixed): its own start, not said yet
            $state = ['since' => now()->timestamp, 'last' => null] + $state;
        }
        // on from now, so a problem not said today (the cap) is not «new» again in 5 minutes
        $this->remember($key, ['active' => true, 'variant' => $variant] + $state);

        return $count < self::DAILY_CAP
            && (($state['last'] ?? null) === null || now()->timestamp - (int) $state['last'] >= self::REMIND_HOURS * 3600);
    }

    private function wasAlerted(string $key): bool
    {
        return (Cache::get(self::STATE.$key)['last'] ?? null) !== null;
    }

    private function sinceText(string $key): string
    {
        $since = (int) (Cache::get(self::STATE.$key)['since'] ?? now()->timestamp);

        return \Illuminate\Support\Carbon::createFromTimestamp($since)->timezone('Africa/Cairo')->format('m-d h:i A');
    }

    private function remember(string $key, array $state): void
    {
        Cache::forever(self::STATE.$key, $state);
        $index = Cache::get(self::STATE.'index', []);
        if (! in_array($key, $index, true)) {
            $index[] = $key;
            Cache::forever(self::STATE.'index', $index);
        }
    }

    /** sends one alert for these problems and counts it for each of them (only when it went out) */
    private function alertFor(array $keys, string $message, ?int $viaBotId): void
    {
        if (! $this->send($message, $viaBotId)) {
            return;
        }
        $today = now('Africa/Cairo')->toDateString();
        foreach ($keys as $key) {
            $state = Cache::get(self::STATE.$key) ?? ['active' => true, 'since' => now()->timestamp];
            $count = ($state['day'] ?? null) === $today ? (int) ($state['count'] ?? 0) : 0;
            $this->remember($key, ['last' => now()->timestamp, 'day' => $today, 'count' => $count + 1] + $state);
        }
    }

    /** the worker itself not answering: the same rules, as one problem */
    private function alertOnce(string $key, string $message, ?int $viaBotId): void
    {
        if ($this->due($key)) {
            $this->alertFor([$key], $message, $viaBotId);
        }
    }

    private function send(string $message, ?int $viaBotId): bool
    {
        $number = config('gemini.alerts.whatsapp_number');

        if (! $number || ! $viaBotId) {
            Log::error('WhatsApp session alert not sent (no number or no connected bot)', ['message' => $message]);

            return false;
        }

        try {
            Http::connectTimeout(5)->timeout(30)
                ->withHeaders(['X-BOT-TOKEN' => config('services.whatsapp.bot_token'), 'Accept' => 'application/json'])
                ->post(config('services.whatsapp.worker_url').'/send-message', [
                    'bot_id' => (string) $viaBotId,
                    'jid' => str_contains($number, '@') ? $number : $number.'@s.whatsapp.net',
                    'message' => $message,
                ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('WhatsApp session alert failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
