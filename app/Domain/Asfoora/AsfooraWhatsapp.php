<?php

namespace App\Domain\Asfoora;

use App\Domain\Conversations\DirectWhatsapp;
use App\Jobs\SendOwnerWhatsapp;
use App\Models\AsfooraAction;
use App\Models\AsfooraChat;
use App\Models\AsfooraMessage;
use App\Models\Staff;
use App\Models\WhatsappBot;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Owner 2026-12-01: «عصفورة» has her own WhatsApp number (a bot with mode «asfoora»). It sits in the
 * staff group; when an owner mentions her (or replies to her), she answers him there, quoting him.
 * The listed numbers can also write to her number privately; strangers there get no answer.
 * Only the numbers listed on her number (asfoora_allowed, each with its employee) are answered, with
 * that employee's rights. Her actions (owners only) need the same go-ahead as in the page: she
 * prepares them, he replies «نفّذ» (or «الغي»).
 * The number never talks to customers: nothing it receives becomes a customer conversation.
 */
class AsfooraWhatsapp
{
    public const MODE = 'asfoora';

    private const GO = '/^\s*(?:تمام\s*|اه\s*|أيوه\s*)?(?:نف+[ذد]|نف+[ذد]ها|نف+[ذد]\s*يا\s*عصفور[ةه])\s*[.!؟?]*\s*$/u';

    private const STOP = '/^\s*(?:الغ[يى]|الغيها|إلغ[يى]|كنسل|لا\s*متنف+[ذد]ش?)\s*[.!؟?]*\s*$/u';

    public static function isAsfooraBot(mixed $botId): bool
    {
        return $botId !== null && WhatsappBot::whereKey((int) $botId)->where('mode', self::MODE)->exists();
    }

    /** @return list<int> the numbers that are hers: they never get customer chats */
    public static function botIds(): array
    {
        return WhatsappBot::where('mode', self::MODE)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** the employee this number belongs to, from the list on her number (owner 2026-12-01); null = not allowed */
    public static function allowedStaff(int $botId, ?string $phone): ?Staff
    {
        $phone = DirectWhatsapp::phone($phone);
        if (! $phone) {
            return null;
        }
        $row = collect((array) WhatsappBot::whereKey($botId)->value('asfoora_allowed'))
            ->first(fn ($r) => is_array($r) && DirectWhatsapp::phone($r['phone'] ?? null) === $phone);

        return $row ? Staff::find((int) ($row['staff_id'] ?? 0)) : null;
    }

    /**
     * A group message that mentions her or replies to her, from the bot worker.
     *
     * @param  array{bot_id: mixed, chat_jid: string, wa_message_id: string, sender_phone: ?string, text: ?string, quoted?: ?array, push_name?: ?string}  $m
     * @return string what happened: ignored | denied | applied | cancelled | asked
     */
    public static function receive(array $m): string
    {
        $botId = (int) ($m['bot_id'] ?? 0);
        $jid = (string) ($m['chat_jid'] ?? '');
        $group = str_ends_with($jid, '@g.us');
        if (! self::isAsfooraBot($botId) || $jid === '') {
            return 'ignored';
        }
        $staff = self::allowedStaff($botId, $m['sender_phone'] ?? null);
        // a stranger writing to her number privately gets nothing (it is not a customer line)
        if (! $staff && ! $group) {
            return 'denied';
        }
        if (! $staff) {
            // said once a day per person, so a joke mention does not start a back-and-forth
            if (Cache::add('asfoora_wa_denied:'.$jid.':'.($m['sender_phone'] ?? '?'), 1, now()->addDay())) {
                self::send($botId, $jid, 'أنا برد على الأرقام المسموحلها بس 🙏', $m['wa_message_id'] ?? null, 'asf_denied_'.md5($m['wa_message_id'] ?? $jid));
            }

            return 'denied';
        }

        $chat = AsfooraChat::firstOrCreate(['staff_id' => $staff->id, 'whatsapp_jid' => $jid],
            ['whatsapp_bot_id' => $botId, 'title' => $group ? 'جروب واتساب' : 'واتساب خاص']);
        if ((int) $chat->whatsapp_bot_id !== $botId) {
            $chat->update(['whatsapp_bot_id' => $botId]);
        }
        $text = self::clean((string) ($m['text'] ?? ''));
        // «نفّذ» and «نفذ» are the same word: the diacritics do not count
        $word = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text);
        $quote = $m['wa_message_id'] ?? null;

        // her prepared changes wait for his «نفّذ», like the button in the page
        $action = AsfooraAction::where('asfoora_chat_id', $chat->id)->where('status', 'pending')->latest('id')->first();
        if ($action && preg_match(self::GO, $word) && ! $staff->is_hitler) {
            self::send($botId, $jid, 'التنفيذ للملاك بس.', $quote, 'asf_notowner_'.md5($quote ?? $jid));

            return 'denied';
        }
        if ($action && preg_match(self::GO, $word)) {
            $r = self::as($staff, fn () => \App\Models\InstallmentRequest::viaAsfoora(fn () => AmanSheetSync::apply($action, $staff->id)));
            self::send($botId, $jid, '✅ اتنفّذ: '.$r['done'].' طلب اتغيرت حالته'
                .($r['skipped'] ? "\n".count($r['skipped']).' طلب اتساب لأن حالته اتغيرت من ساعة المعاينة.' : '')
                .($r['failed'] ? "\n".count($r['failed']).' طلب ما اتعدلش (خطأ).' : ''), $quote, 'asf_apply_'.$action->id);

            return 'applied';
        }
        if ($action && preg_match(self::STOP, $word)) {
            $action->update(['status' => 'cancelled']);
            self::send($botId, $jid, 'تمام، لغيتها ومفيش حاجة اتغيرت.', $quote, 'asf_cancel_'.$action->id);

            return 'cancelled';
        }

        $quoted = $m['quoted'] ?? null;
        $question = $text;
        // he answers a colleague's message with her mention: that message is what he asks about
        if (is_array($quoted) && filled($quoted['text'] ?? null) && empty($quoted['from_me'])) {
            $question = trim(($question !== '' ? $question : 'رد على الرسالة دي')
                ."\n\n[بيرد ".($group ? 'في جروب الشغل ' : '').'على رسالة'.(filled($quoted['name'] ?? null) ? ' من '.$quoted['name'] : '').': «'.mb_substr(trim($quoted['text']), 0, 1500).'»]');
        }
        if ($question === '') {
            $question = 'أيوه؟';
        }

        $answer = app(AsfooraAgent::class)->start($chat, mb_substr($question, 0, 2000), ['whatsapp' => ['wa_message_id' => $quote]]);
        // the answer can take minutes: made after the worker has its response (FPM finishes it first)
        app()->terminating(fn () => self::answer($answer->id, $staff->id, $botId, $jid, $quote));

        return 'asked';
    }

    /** a private message to her number, in the worker's usual incoming shape (owner 2026-12-01) */
    public static function receivePrivate(array $p): string
    {
        if (($p['direction'] ?? 'incoming') !== 'incoming' || ! empty($p['recovered']) || str_ends_with((string) ($p['chat_jid'] ?? ''), '@g.us')) {
            return 'ignored';
        }
        $pn = collect([$p['customer_jid'] ?? null, $p['chat_jid'] ?? null])
            ->first(fn ($j) => is_string($j) && str_ends_with($j, '@s.whatsapp.net'));
        $text = (string) ($p['text'] ?? '');
        if ($text === '' && empty($p['media'])) {
            return 'ignored';
        }

        return self::receive([
            'bot_id' => $p['bot_id'] ?? null, 'chat_jid' => (string) ($p['chat_jid'] ?? ''), 'wa_message_id' => $p['wa_message_id'] ?? null,
            'sender_phone' => $pn ? explode('@', $pn)[0] : null, 'text' => $text !== '' ? $text : 'بعتلك ملف/صورة',
            'quoted' => filled($p['quoted']['text'] ?? null) ? ['text' => $p['quoted']['text'], 'from_me' => false] : null,
        ]);
    }

    /** runs her answer as him and sends it to the chat, quoting his message */
    public static function answer(int $answerId, int $staffId, int $botId, string $jid, ?string $quote): void
    {
        $staff = Staff::find($staffId);
        if (! $staff) {
            return;
        }
        try {
            $message = self::as($staff, fn () => app(AsfooraAgent::class)->run($answerId));
        } catch (\Throwable $e) {
            report($e);
            self::send($botId, $jid, 'معلش، حصلت مشكلة وأنا بجاوب. جرّب تسألني تاني.', $quote, 'asf_err_'.$answerId);

            return;
        }
        $excel = SendOwnerWhatsapp::excelFor($message);
        $text = SendOwnerWhatsapp::plain($message->content, $excel !== null);
        if (($message->meta['action_id'] ?? null) && AsfooraAction::whereKey($message->meta['action_id'])->where('status', 'pending')->exists()) {
            $text .= "\n\nرد عليا بـ «نفّذ» علشان أنفّذ، أو «الغي».";
        }
        self::send($botId, $jid, trim($text) !== '' ? $text : 'معلش، ما عرفتش أجاوب على ده.', $quote, 'asf_'.$answerId);
        if ($excel) {
            self::post('/send-media-items', ['bot_id' => (string) $botId, 'jid' => $jid, 'media_items' => [$excel], 'client_id' => 'asf_'.$answerId.'_xlsx']);
        }
    }

    /** the mention itself («@201...» / «@عصفورة») is not part of the question */
    public static function clean(string $text): string
    {
        return trim(preg_replace(['/@\d{6,}/u', '/@عصفور[ةه]/u', '/\s{2,}/u'], ['', '', ' '], $text));
    }

    /** her tools act as the one who asked (they check he is an owner) */
    private static function as(Staff $staff, callable $callback): mixed
    {
        $guard = Auth::guard('filament');
        $before = $guard->user();
        $guard->setUser($staff);
        Auth::shouldUse('filament');
        try {
            return $callback();
        } finally {
            $before ? $guard->setUser($before) : $guard->forgetUser();
        }
    }

    private static function send(int $botId, string $jid, string $text, ?string $quote, string $clientId): void
    {
        // instant: her number talks to the owners only, so the customer pacing does not apply
        self::post('/send-message', ['bot_id' => (string) $botId, 'jid' => $jid, 'message' => $text, 'quoted_message' => $quote, 'client_id' => $clientId, 'instant' => true]);
    }

    private static function post(string $endpoint, array $payload): void
    {
        try {
            $response = Http::connectTimeout(10)->timeout(300)
                ->withHeaders(['X-BOT-TOKEN' => config('services.whatsapp.bot_token'), 'Accept' => 'application/json'])
                ->post(config('services.whatsapp.worker_url').$endpoint, $payload);
            if (! $response->successful() || ! $response->json('ok')) {
                Log::warning('Asfoora WhatsApp send failed', ['endpoint' => $endpoint, 'jid' => $payload['jid'], 'status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);
            }
        } catch (\Throwable $e) {
            Log::warning('Asfoora WhatsApp send failed', ['endpoint' => $endpoint, 'jid' => $payload['jid'], 'error' => $e->getMessage()]);
        }
    }
}
