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
 * The listed numbers can also write to her number privately; anyone else is told once a day she may not answer.
 * Only the numbers listed on her number (asfoora_allowed, each with its employee) are answered, with
 * that employee's rights. Her actions (owners only) need the same go-ahead as in the page: she
 * prepares them, he replies «نفّذ» (or «الغي»).
 * The number never talks to customers: nothing it receives becomes a customer conversation.
 */
class AsfooraWhatsapp
{
    /** Live 2026-12-06: a 62-line Aman sheet was cut at 2000 chars (and a quoted one at 1500) - she saw 48. */
    public const MAX_QUESTION = 15000;

    public const MODE = 'asfoora';

    /**
     * His go-ahead for her prepared change. Live 2026-12-01: «نفذ يا ولد، نفذ» (a voice note) was not one -
     * only a bare typed «نفذ» was - so she prepared the delete four times. Any short message with the word is.
     */
    public static function isGo(string $text): bool
    {
        $t = self::bare($text);

        return $t !== '' && count(preg_split('/\s+/u', $t)) <= 8 && ! preg_match('/(?:لا|ما|مت)\s*(?:ت)?نف+[ذد]|متنف+[ذد]ش/u', $t)
            && (bool) preg_match('/(?<!\p{L})(?:نف+[ذد]|نف+[ذد]ها|دوس|اكد|أكد|موافق)(?!\p{L})/u', $t);
    }

    public static function isStop(string $text): bool
    {
        $t = self::bare($text);

        return $t !== '' && count(preg_split('/\s+/u', $t)) <= 8
            && (bool) preg_match('/(?<!\p{L})(?:[اإ]لغ[يى](?:ها|هم|ه)?|كنسل|بلاش)(?!\p{L})|(?:لا|ما|مت)\s*(?:ت)?نف+[ذد]|متنف+[ذد]ش/u', $t);
    }

    /** no diacritics, no punctuation, «🎙️» gone */
    private static function bare(string $text): string
    {
        return trim(preg_replace(['/[\x{064B}-\x{0652}\x{0640}]/u', '/[^\p{L}\p{N}\s]/u', '/\s+/u'], ['', ' ', ' '], $text));
    }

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
        if (! $staff) {
            // said once a day per person, so a joke mention does not start a back-and-forth
            if (Cache::add('asfoora_wa_denied:'.$jid.':'.($m['sender_phone'] ?? '?'), 1, now()->addDay())) {
                // owner 2026-12-01: privately «مش مسموحلي ارد عليك»
                self::send($botId, $jid, $group ? 'أنا برد على الأرقام المسموحلها بس 🙏' : 'مش مسموحلي أرد عليك 🙏', $m['wa_message_id'] ?? null, 'asf_denied_'.md5($m['wa_message_id'] ?? $jid));
            }

            return 'denied';
        }

        $chat = AsfooraChat::firstOrCreate(['staff_id' => $staff->id, 'whatsapp_jid' => $jid],
            ['whatsapp_bot_id' => $botId, 'title' => $group ? 'جروب واتساب' : 'واتساب خاص']);
        if ((int) $chat->whatsapp_bot_id !== $botId) {
            $chat->update(['whatsapp_bot_id' => $botId]);
        }
        $text = self::clean((string) ($m['text'] ?? ''));
        $quote = $m['wa_message_id'] ?? null;

        // her prepared changes wait for his «نفّذ», like the button in the page
        if ($done = self::confirm($chat, $staff, $botId, $jid, $quote, $text)) {
            return $done;
        }

        $quoted = $m['quoted'] ?? null;
        // he answers a colleague's message with her mention: that message is what he asks about.
        // Live 2026-12-17: akera answered HER message in the group («الطلبات دي مع مين من الموظفين») - it was
        // her answer to El Hawi, so it was not in akera's own chat with her, and she made up three request
        // numbers. Her own message he answers goes with the question too.
        $about = '';
        if (is_array($quoted) && filled($quoted['text'] ?? null)) {
            $about = empty($quoted['from_me'])
                ? "\n\n[بيرد ".($group ? 'في جروب الشغل ' : '').'على رسالة'.(filled($quoted['name'] ?? null) ? ' من '.$quoted['name'] : '').': «'.mb_substr(trim($quoted['text']), 0, 12000).'»]'
                : "\n\n[بيرد ".($group ? 'في جروب الشغل ' : '').'على رسالة منك إنتِ (عصفورة)، و«دي/دول» في سؤاله يقصد اللي فيها: «'.mb_substr(trim($quoted['text']), 0, 6000).'»]';
        }

        // Owner 2026-12-01: photos (and PDFs) go on the request he is filing, like the page's 📎
        $media = array_values(array_filter((array) ($m['media'] ?? []), 'is_array'));
        $meta = ['whatsapp' => ['wa_message_id' => $quote]];
        $files = self::storeFiles(array_filter($media, fn ($x) => ! self::isAudio($x)), $staff);
        if ($files !== []) {
            RequestDraft::addMedia(RequestDraft::open($chat->id, $staff->id), $files);
            $meta['images'] = array_map(fn ($f) => ['media_id' => $f->id, 'name' => mb_substr((string) $f->original_filename, 0, 80),
                'url' => \Illuminate\Support\Facades\Storage::disk(RequestDraft::DISK)->url($f->path), 'pdf' => $f->mime === 'application/pdf'], $files);
            if ($text === '') {
                $text = 'دي صور الطلب';
            }
        }

        // a voice note: heard after the worker has its response (it can take a while), then asked like typed words
        $voice = collect($media)->first(fn ($x) => self::isAudio($x));
        if ($voice && $text === '') {
            $path = 'asfoora-voice/'.\Illuminate\Support\Str::random(32).'.'.(str_contains((string) ($voice['mime'] ?? ''), 'mpeg') ? 'mp3' : 'ogg');
            \Illuminate\Support\Facades\Storage::disk('local')->put($path, base64_decode((string) ($voice['base64'] ?? '')));
            $mime = (string) ($voice['mime'] ?? 'audio/ogg');
            $heardOnce = false;
            app()->terminating(function () use (&$heardOnce, $chat, $staff, $botId, $jid, $quote, $path, $mime, $about, $meta) {
                if ($heardOnce) {
                    return;
                }
                $heardOnce = true;
                // Live 2026-12-11: the voice service timed out and he was told «مش واضح» about clear notes.
                // A failed service is tried once more, and said as it is.
                $heard = '';
                $failed = false;
                try {
                    foreach ([1, 2] as $try) {
                        $result = app(\App\Domain\Conversations\VoiceTranscriber::class)
                            ->transcribe(new \App\Models\MessageMedia(['disk' => 'local', 'path' => $path, 'mime' => $mime]));
                        $failed = $result->status !== 'completed';
                        $heard = trim((string) ($result->transcript ?? ''));
                        if (! $failed) {
                            break;
                        }
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $failed = true;
                } finally {
                    \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
                }
                if ($heard === '') {
                    self::send($botId, $jid, $failed
                        ? 'خدمة تحويل الصوت مش بترد دلوقتي، مش العيب في التسجيل. ابعته تاني بعد دقيقة أو اكتبلي.'
                        : 'التسجيل وصل فاضي من غير كلام، ابعته تاني أو اكتبلي.', $quote, 'asf_deaf_'.md5((string) $quote));

                    return;
                }
                // «نفذ يا عمي نفذ» said in a voice note is his go-ahead too
                if (self::confirm($chat, $staff, $botId, $jid, $quote, $heard)) {
                    return;
                }
                $answer = app(AsfooraAgent::class)->start($chat, mb_substr('🎙️ '.$heard.$about, 0, self::MAX_QUESTION), $meta);
                \App\Jobs\AnswerAsfooraOnWhatsapp::dispatch($answer->id, $staff->id, $botId, $jid, $quote);
            });

            return 'asked';
        }

        // Live 2026-12-06: «؟؟» and «لسه برضو» while a big answer was being made each started the whole
        // question again (and starved the customers' bot of AI keys). A nudge is answered with where it stands.
        // (a «لسه؟» answering her own message is a nudge too)
        if (($about === '' || ! empty($quoted['from_me'])) && $files === [] && ($busy = self::busyWith($chat, $text))) {
            self::send($botId, $jid, $busy, $quote, 'asf_busy_'.md5((string) $quote));

            return 'busy';
        }

        $question = trim(($text !== '' ? $text : ($about !== '' ? 'رد على الرسالة دي' : 'أيوه؟')).$about);
        $answer = app(AsfooraAgent::class)->start($chat, mb_substr($question, 0, self::MAX_QUESTION), $meta);
        // the answer can take minutes: made by its own queue worker
        \App\Jobs\AnswerAsfooraOnWhatsapp::dispatch($answer->id, $staff->id, $botId, $jid, $quote);

        return 'asked';
    }

    /** «؟؟»، «لسه؟»، «فينك» while an answer in this chat is still being made: what to tell him, or null */
    public static function busyWith(AsfooraChat $chat, string $text): ?string
    {
        $nudge = trim(preg_replace('/[\s\x{061F}?!.ـ]+/u', ' ', $text));
        if (mb_strlen($nudge) > 20 || ($nudge !== '' && ! preg_match('/^(لسه|لسا|فين|فينك|ها|هاه|ايه|إيه|يا ?عصفور[هة]|عصفور[هة]|برضو|برضه|بردو|خلصت|خلصتي|كده|\s)+$/u', $nudge))) {
            return null;
        }
        $pending = $chat->messages()->where('role', 'assistant')->where('created_at', '>', now()->subMinutes(AsfooraAgent::PENDING_MINUTES))
            ->latest('id')->get()->first(fn ($m) => $m->meta['pending'] ?? false);
        if (! $pending) {
            return null;
        }
        $asked = $chat->messages()->where('role', 'user')->where('id', '<', $pending->id)->latest('id')->value('content');
        $minutes = max(1, (int) $pending->created_at->diffInMinutes(now()));

        return "لسه شغالة على سؤالك «".mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $asked)), 0, 60)."» من {$minutes} دقيقة، أول ما يخلص هبعتهولك هنا.";
    }

    /** «نفّذ» / «الغي» on her latest prepared change; null = the message is not that */
    private static function confirm(AsfooraChat $chat, Staff $staff, int $botId, string $jid, ?string $quote, string $text): ?string
    {
        $action = AsfooraAction::where('asfoora_chat_id', $chat->id)->where('status', 'pending')->latest('id')->first();
        if (! $action) {
            return null;
        }
        if (self::isGo($text)) {
            if (! $staff->is_hitler) {
                self::send($botId, $jid, 'التنفيذ للملاك بس.', $quote, 'asf_notowner_'.md5($quote ?? $jid));

                return 'denied';
            }
            $r = self::as($staff, fn () => AsfooraTools::applyAction($action, $staff->id));
            $record = $action->kind === RecordChanges::KIND;
            self::send($botId, $jid, '✅ اتنفّذ: '.$r['done'].($record ? ' تغيير' : ' طلب اتغيرت حالته')
                .($r['skipped'] ? "\n".count($r['skipped']).' اتساب لأنه اتغير من ساعة المعاينة.' : '')
                .($r['failed'] ? "\n".count($r['failed']).' ما اتعملش (خطأ)'.($record ? ': '.implode(' | ', array_slice($r['failed'], 0, 3)) : '.') : ''), $quote, 'asf_apply_'.$action->id);

            return 'applied';
        }
        if (self::isStop($text)) {
            $action->update(['status' => 'cancelled']);
            self::send($botId, $jid, 'تمام، لغيتها ومفيش حاجة اتغيرت.', $quote, 'asf_cancel_'.$action->id);

            return 'cancelled';
        }

        return null;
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
        $media = (array) ($p['media'] ?? []);

        return self::receive([
            'bot_id' => $p['bot_id'] ?? null, 'chat_jid' => (string) ($p['chat_jid'] ?? ''), 'wa_message_id' => $p['wa_message_id'] ?? null,
            // live 2026-12-01: Baileys gives «201126655757:0@s.whatsapp.net» - the «:0» is the device, not the number
            'sender_phone' => $pn ? preg_replace('/:\d+$/', '', explode('@', $pn)[0]) : null, 'text' => $text, 'media' => $media,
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

    private static function isAudio(array $media): bool
    {
        return ($media['media_type'] ?? '') === 'audio' || str_starts_with((string) ($media['mime'] ?? ''), 'audio/');
    }

    /**
     * Photos and PDFs he sent, kept like the page's uploads (max 15 a message, 15 MB each); other files are skipped.
     *
     * @return list<\App\Models\MessageMedia>
     */
    private static function storeFiles(array $media, Staff $staff): array
    {
        $out = [];
        foreach (array_slice(array_values($media), 0, 15) as $item) {
            $mime = strtolower((string) ($item['mime'] ?? ''));
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$mime] ?? null;
            $bytes = base64_decode((string) ($item['base64'] ?? ''), true);
            if (! $ext || ! $bytes || strlen($bytes) > 15 * 1024 * 1024) {
                continue;
            }
            $path = 'asfoora-uploads/'.$staff->id.'/'.\Illuminate\Support\Str::random(32).'.'.$ext;
            \Illuminate\Support\Facades\Storage::disk(RequestDraft::DISK)->put($path, $bytes);
            $out[] = \App\Models\MessageMedia::create([
                'message_id' => null, 'media_type' => $ext === 'pdf' ? 'document' : 'image', 'mime' => $mime,
                'disk' => RequestDraft::DISK, 'path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
                'original_filename' => mb_substr((string) ($item['filename'] ?? ('واتساب.'.$ext)), 0, 200),
                'analysis' => ['source' => 'asfoora', 'staff_id' => $staff->id],
            ]);
        }

        return $out;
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

    /** a message of hers on her number, not a reply (a live alert) */
    public static function say(int $botId, string $jid, string $text, string $clientId): void
    {
        self::send($botId, $jid, $text, null, $clientId);
    }

    /** photos (or PDFs) to this chat; false when the worker did not take them */
    public static function sendMedia(int $botId, string $jid, array $items, string $clientId): bool
    {
        return self::post('/send-media-items', ['bot_id' => (string) $botId, 'jid' => $jid, 'media_items' => array_values($items), 'client_id' => $clientId]);
    }

    public static function send(int $botId, string $jid, string $text, ?string $quote, string $clientId): void
    {
        // instant: her number talks to the owners only, so the customer pacing does not apply
        self::post('/send-message', ['bot_id' => (string) $botId, 'jid' => $jid, 'message' => $text, 'quoted_message' => $quote, 'client_id' => $clientId, 'instant' => true]);
    }

    private static function post(string $endpoint, array $payload): bool
    {
        try {
            $response = Http::connectTimeout(10)->timeout(300)
                ->withHeaders(['X-BOT-TOKEN' => config('services.whatsapp.bot_token'), 'Accept' => 'application/json'])
                ->post(config('services.whatsapp.worker_url').$endpoint, $payload);
            if (! $response->successful() || ! $response->json('ok')) {
                Log::warning('Asfoora WhatsApp send failed', ['endpoint' => $endpoint, 'jid' => $payload['jid'], 'status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Asfoora WhatsApp send failed', ['endpoint' => $endpoint, 'jid' => $payload['jid'], 'error' => $e->getMessage()]);

            return false;
        }
    }
}
