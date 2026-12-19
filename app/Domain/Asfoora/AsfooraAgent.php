<?php

namespace App\Domain\Asfoora;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiRequest;
use App\Filament\Resources\DeliveryResource;
use App\Models\AsfooraChat;
use App\Models\AsfooraMessage;

/**
 * Owner 2026-11-26: «عصفورة» - he asks about anything in the system ("تقرير الطلبات اللي اترفعت
 * النهارده"، "الطلبات المتوقفة بالسبب ورقم العميل") and gets the real numbers. The AI (the bot's
 * Bormaa model) only reads, through AsfooraTools; it never makes a number up.
 */
class AsfooraAgent
{
    private const MAX_ROUNDS = 8;

    // Live 2026-12: she asked again for what he said a few messages before - 12 was ~6 exchanges
    private const HISTORY_MESSAGES = 30;

    private const TOKEN_BUDGET = 120000;

    /** an answer still "thinking" after this long has failed (the process making it died) */
    public const PENDING_MINUTES = 15;

    /** the tools that change something (the rest only read) */
    public const COMMAND_TOOLS = ['change_status', 'transfer_requests', 'add_deduction', 'cancel_deduction', 'record_change', 'move_machine', 'aman_sheet_changes', 'whatsapp_send', 'request_draft_submit', 'send_request_documents'];

    public function __construct(private readonly AiProvider $ai)
    {
    }

    /**
     * A question with several lookups went past the web request's time, so the answer is made after
     * the page has its response: start() saves his question and an empty answer that the page shows
     * as "thinking" and polls; run() fills it in.
     */
    public function start(AsfooraChat $chat, string $question, array $meta = []): AsfooraMessage
    {
        $chat->messages()->create(['role' => 'user', 'content' => $question, 'meta' => $meta ?: null]);

        if (blank($chat->title)) {
            $chat->update(['title' => mb_substr($question, 0, 60)]);
        }
        $chat->touch();

        return $chat->messages()->create(['role' => 'assistant', 'content' => '', 'meta' => ['pending' => true]]);
    }

    /** Asks and answers in one go (tests, the console). */
    public function answer(AsfooraChat $chat, string $question): AsfooraMessage
    {
        return $this->run($this->start($chat, $question)->id);
    }

    public function run(int $answerId): AsfooraMessage
    {
        // a sort of hundreds of requests is several AI calls - minutes, in the background
        @set_time_limit(900);
        $answer = AsfooraMessage::findOrFail($answerId);

        if (! ($answer->meta['pending'] ?? false)) {
            return $answer;
        }

        // the conversation so far, without answers still being made or that never came
        $history = AsfooraMessage::where('asfoora_chat_id', $answer->asfoora_chat_id)->where('id', '<', $answer->id)
            ->where('content', '!=', '')->latest('id')->limit(self::HISTORY_MESSAGES)->get()->reverse();
        // live 2026-12-01: a photo of an Aman sheet went only to the request reader - she said she could not see it.
        // The photos of his last two photo messages go to her as images too.
        $seen = $history->filter(fn ($m) => $m->role === 'user' && ! empty($m->meta['images']))->pluck('id')->take(-2)->all();
        $contents = $history
            // Live 2026-12-06: asked «حدثت إيه بالظبط» she said nothing had run - she saw only her own words,
            // not what her commands did. Each answer carries its receipt into the history.
            ->map(fn ($m) => ['role' => $m->role === 'assistant' ? 'model' : 'user', 'parts' => [...(in_array($m->id, $seen, true) ? self::imageParts($m) : []), ['type' => 'text', 'text' => $m->content
                .($m->role === 'assistant' && filled($m->meta['receipt'] ?? null) && ! str_contains($m->content, (string) $m->meta['receipt']) ? "\n\n".$m->meta['receipt'] : '')
                .(isset($m->meta['file']) ? "\n[رفع ملف: {$m->meta['file']['name']} - اقراه بـ read_sheet، ولو شيت أمان وعايز يغير الحالات: aman_sheet_changes]" : '')
                .(! empty($m->meta['images']) ? "\n[بعت ".count($m->meta['images'])." صورة".(in_array($m->id, $seen, true) ? ' (قدامك في الرسالة دي: اقريها بنفسك - جدول، شيت، سكرين شوت، أي حاجة)' : '').'. لو مستندات طلب بيرفعه (بطاقة، مفردات...) اتقرت واتحطت في الطلب: شوفها بـ request_draft؛ لو حاجة تانية (زي كشف أمان بأسماء وحالات) اشتغلي على اللي فيها ومالكيش دعوة بالطلب]' : '')]]])
            ->values()->all();
        AsfooraTools::$chatId = $answer->asfoora_chat_id;
        AsfooraTools::$answerId = $answer->id;
        // photos he sent for the request he is filing: read before she looks at them
        if ($draft = RequestDraft::current($answer->asfoora_chat_id)) {
            RequestDraft::readPending($draft);
        }
        $chatRow = AsfooraChat::find($answer->asfoora_chat_id);
        $asker = \App\Models\Staff::find($chatRow?->staff_id);
        // the topics his question is about ride along; any other she reads with the guide tool
        $asked = $history->last(fn ($m) => $m->role === 'user');
        $topics = $asked ? AsfooraGuides::topicsFor((string) $asked->content, isset($asked->meta['file']), ! empty($asked->meta['images'])) : [];
        $receipts = $loads = [];
        // numbers in his photos or sheet are not in the text: no guard then
        $guessable = ! $history->contains(fn ($m) => $m->role === 'user' && (! empty($m->meta['images']) || isset($m->meta['file'])));

        $calls = [];
        $actionId = null;
        $tables = [];
        $groupTables = null;
        $groupArgs = ['groups' => [], 'highlight' => []];
        $tokens = 0;
        $text = '';
        $error = null;

        try {
            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                // Live 2026-11-26: one question looped to 300k tokens - past the budget she answers with what she has
                $last = $round === self::MAX_ROUNDS - 1 || $tokens > self::TOKEN_BUDGET;
                $response = $this->retrying(fn () => $this->ai->chat(new AiRequest(
                    purpose: 'asfoora',
                    label: 'asfoora',
                    system: $this->system($asker, $chatRow?->whatsapp_jid, $topics),
                    contents: $contents,
                    tools: AsfooraTools::declarations(),
                    // the last round must answer with what it has
                    toolMode: $last ? 'none' : 'auto',
                    temperature: 0.1,
                    // a sort of a few hundred requests writes every number and a note for each
                    maxOutputTokens: 16000,
                    thinkingLevel: (string) (config('agent.asfoora_reasoning_effort') ?: 'medium'),
                    timeoutSeconds: 90,
                )));
                $tokens += (int) ($response->usage['total_tokens'] ?? 0);
                $text = trim(implode('', $response->textParts));

                // Live 2026-12-12: «هراجعها لكل موظف…» and the answer stopped there - a promise is not an answer.
                // Once per question she is told to do it now and give the result.
                if ($response->toolCalls === [] && ! $last && ! ($nudged ?? false) && self::onlyPromises($text)) {
                    $nudged = true;
                    $contents[] = ['role' => 'model', 'parts' => [['type' => 'text', 'text' => $text]]];
                    $contents[] = ['role' => 'user', 'parts' => [['type' => 'text', 'text' => '(من السيستم) إنتِ قلتي هتعملي ده بس ما عملتيهوش. اعمليه دلوقتي بالأدوات وهاتي النتيجة نفسها، من غير وعود.']]];

                    continue;
                }

                if ($response->toolCalls === [] || $last) {
                    break;
                }

                $contents[] = ['role' => 'model', 'parts' => array_merge(
                    $text !== '' ? [['type' => 'text', 'text' => $text]] : [],
                    array_map(fn ($c) => ['type' => 'tool_call', 'id' => $c['id'], 'name' => $c['name'], 'args' => $c['args']], $response->toolCalls),
                )];

                $results = [];
                foreach ($response->toolCalls as $call) {
                    $args = (array) $call['args'];
                    // sorting comes in batches: a group with the same title collects them all
                    if ($call['name'] === 'make_report_files') {
                        $args = $groupArgs = self::mergeGroups($groupArgs, $args);
                    }
                    // Live 2026-12-17: asked about «الطلبات دي» with no list in the chat, she looked up three
                    // request numbers nobody had said and answered about them. A request number she did not
                    // get from him or from a tool is not looked up: she is told to ask him.
                    $invented = $guessable ? self::inventedIds($call['name'], $args, $contents) : [];
                    $result = $invented !== []
                        ? ['error' => 'أرقام الطلبات دي ما جاتش في كلامه ولا في نتيجة أي أداة: #'.implode('، #', $invented).'. ما تخترعيش أرقام طلبات. لو مش واضح يقصد أنهي طلبات اسأليه («أنهي طلبات؟ ابعتلي أرقامها أو رد على الرسالة اللي فيها»)، أو دوري عليها بأداة بالاسم أو التليفون الأول.']
                        : AsfooraTools::call($call['name'], $args);
                    // the sorted groups are the files of this answer; the AI only needs their counts
                    // Live 2026-12-12: November then December were sorted in two calls and the second one's
                    // tables replaced the first's - his file had only «باقي المرفوض» / «محتاج مراجعة».
                    // Every sort's groups stay (a title sorted again keeps its newest), the leftovers last.
                    if (isset($result['_tables'])) {
                        $groupTables = self::keepGroups($groupTables ?? [], $result['_tables']);
                        unset($result['_tables']);
                    }
                    if (isset($result['_action'])) {
                        $actionId = $result['_action'];
                        unset($result['_action']);
                    }
                    $calls[] = ['tool' => $call['name'], 'args' => $args, 'rows' => self::size($result), 'error' => $result['error'] ?? null];
                    if ($call['name'] === 'staff_load' && isset($result['open'])) {
                        $loads[$result['employee']] = self::loadLine($result);
                    }
                    if (in_array($call['name'], self::COMMAND_TOOLS, true)) {
                        $receipts[] = self::receipt($call['name'], $result);
                    }
                    foreach (self::tables($call['name'], $args, $result) as $table) {
                        // the same list read again (another page) is one file
                        $key = isset($table['source']) ? json_encode([$table['source']['tool'], array_diff_key($table['source']['args'], ['offset' => 1, 'limit' => 1])]) : null;
                        $tables = array_values(array_filter($tables, fn ($t) => $key === null || ! isset($t['source'])
                            || json_encode([$t['source']['tool'], array_diff_key($t['source']['args'], ['offset' => 1, 'limit' => 1])]) !== $key));
                        $tables[] = $table;
                    }
                    $results[] = ['type' => 'tool_result', 'id' => $call['id'], 'name' => $call['name'], 'result' => $result];
                }
                $contents[] = ['role' => 'tool', 'parts' => $results];
                $text = '';
            }
        } catch (\Throwable $e) {
            report($e);
            $error = mb_substr($e->getMessage(), 0, 300);
        }

        if ($text === '') {
            // the technical error stays in meta (and the log), not in the chat
            $text = $error
                ? 'معلش، حصلت مشكلة وأنا بجهز الرد. جرّب تسأل تاني كمان شوية.'
                : 'معلش، ما قدرتش أوصل لإجابة. جرّب تسأل بطريقة تانية.';
        }

        // the follow-up questions she suggests become buttons under the answer
        $followups = [];
        $text = trim(preg_replace_callback('/```followups\s*\n(.*?)\n```/s', function ($m) use (&$followups) {
            $followups = array_slice(array_values(array_filter(array_map(fn ($q) => mb_substr(trim((string) $q), 0, 120), (array) json_decode($m[1], true)))), 0, 3);

            return '';
        }, $text));

        // Owner 2026-12-19: «مرة 101 ومرة 50» - what an employee has is written by the system too
        if ($loads !== []) {
            $text .= "\n\n📌 من السيستم:\n- ".implode("\n- ", $loads);
        }

        // Live 2026-12-06: she wrote «اتحدّث الـ62 طلب» when 17 had changed - what the commands did is written
        // by the system from their results, under her words
        $receipt = $receipts === [] ? null : "🧾 اللي اتنفذ فعلاً (من السيستم):\n".implode("\n", array_filter($receipts));
        if ($receipt !== null) {
            $text .= "\n\n".$receipt;
        }

        // Live 2026-12-01: she said a deduction was removed without calling anything - a «done» with no command behind it is flagged
        if (! collect($calls)->contains(fn ($c) => in_array($c['tool'] ?? '', self::COMMAND_TOOLS, true))
            && preg_match('/(?<!\p{L})(?:ات(?:شال|لغ[تى]|مسح|حذف|نف+ذ|حو+ل|خصم|غير)|شيلت|لغيت|مسحت|نزلت\s+(?:ال)?خصم|خصمت|حو+لت\s+(?:ال)?طلب|غيرت\s+(?:ال)?حال|اتبعت(?:ت|لك)?\s+(?:ال)?صور|بعت(?:ت|هالك|هملك|لك)\s+(?:ال)?صور)/u', preg_replace('/[\x{064B}-\x{0652}]/u', '', $text))) {
            $text .= "\n\n⚠️ ملحوظة من السيستم: ما اتنفذش أي أمر في الرد ده، فمفيش حاجة اتغيرت.";
        }

        $answer->update([
            'content' => $text,
            // the data behind the answer - its Excel export (the last 6 tables)
            'meta' => ['tools' => $calls, 'tokens' => $tokens, 'error' => $error, 'tables' => $groupTables ?? array_slice($tables, -6), 'followups' => $followups, 'action_id' => $actionId, 'receipt' => $receipt, 'topics' => $topics],
        ]);

        return $answer;
    }

    /** his photos (not PDFs) as images for her, at most 6, each under 6 MB */
    /**
     * Live 2026-12-01..04: six answers were «حصلت مشكلة» because every Bormaa key was busy that minute
     * («has no available key» - the customers' bot fills the per-minute limit) or one 401 parked a key.
     * Nobody is waiting on a customer here: a busy minute is waited out (3 tries, 15 s apart).
     */
    private function retrying(\Closure $call)
    {
        for ($try = 1; ; $try++) {
            try {
                return $call();
            } catch (\App\Agent\Providers\AiProviderException $e) {
                if (! $e->retryable || $try >= 3) {
                    throw $e;
                }
                \Illuminate\Support\Facades\Log::warning('asfoora: AI busy, trying again', ['try' => $try, 'error' => $e->getMessage()]);
                sleep(app()->runningUnitTests() ? 0 : 15);
            }
        }
    }

    /** One line of what a command really did, from its result (never from her words). */
    public static function receipt(string $tool, array $r): string
    {
        if (isset($r['error'])) {
            return "- ما اتنفذش ({$tool}): ".mb_substr((string) $r['error'], 0, 200);
        }
        $ids = fn ($list) => $list ? implode('، ', array_map(fn ($i) => '#'.$i, array_slice((array) $list, 0, 80))).(count((array) $list) > 80 ? ' …' : '') : '';
        $line = fn (string $label, $list) => $list ? "\n  - {$label} ".count((array) $list).': '.$ids($list) : '';

        return match ($tool) {
            'change_status' => '- تغيير حالة: اتغيرت حالة '.count((array) ($r['status_changed'] ?? [])).' طلب، ووصل رسالة واتساب لـ '.(int) ($r['customers_messaged'] ?? 0).' عميل'
                .(! empty($r['by_status']) ? "\n  - ".implode("\n  - ", (array) $r['by_status']) : (! empty($r['changed_ids']) ? ': '.$ids($r['changed_ids']) : ''))
                .$line('اتحدّث السبب بس (كانوا على نفس الحالة أصلاً، فالعميل ما بيوصلوش رسالة)', $r['reason_only'] ?? [])
                .$line('اتغيرت حالتهم بس مالهمش محادثة واتساب فما وصلهمش رسالة', $r['no_whatsapp_chat'] ?? [])
                .$line('اترفضوا/اتلغوا من غير رسالة للعميل (زي ما قلت)', $r['quiet'] ?? [])
                .$line('كانوا أصلاً على الحالة دي', $r['already_that_status'] ?? []).$line('مش موجودين', $r['not_found'] ?? []).$line('فشلوا', $r['failed'] ?? []),
            'transfer_requests' => '- تحويل: اتحوّل '.(int) ($r['moved'] ?? 0).' طلب لـ '.($r['to'] ?? '؟')
                .(! empty($r['moved_from']) ? ' (من: '.collect($r['moved_from'])->map(fn ($n, $who) => "{$who} {$n}")->implode('، ').')' : '')
                .(! empty($r['moved_statuses']) ? "\n  - حالاتهم: ".collect($r['moved_statuses'])->map(fn ($n, $s) => "{$s} {$n}")->implode('، ') : '')
                .(isset($r['now_has']) ? "\n  - ".self::loadLine($r['now_has']) : '')
                .$line('السيستم رفض تحويلهم', $r['refused_by_system'] ?? []).$line('كانوا معاه أصلاً', $r['already_his'] ?? []).$line('مش موجودين', $r['not_found'] ?? []),
            'add_deduction' => '- خصم على '.($r['employee'] ?? '؟').': '.($r['days'] ?? '؟').' يوم = '.($r['amount'] ?? '؟').' جنيه، بتاريخ '.($r['date'] ?? '؟'),
            'cancel_deduction' => empty($r['cancelled']) ? '- ما اتلغاش أي خصم' : '- اتلغى الخصم',
            'move_machine' => '- نقل مكنة (شاسيه '.($r['chassis'] ?? '؟').') من '.($r['from'] ?? '؟').' لـ '.($r['to'] ?? '؟'),
            'whatsapp_send' => '- اتبعت واتساب لـ '.implode('، ', (array) ($r['sent_to'] ?? [])),
            'send_request_documents' => '- اتبعت على الواتساب ('.($r['sent_to'] ?? '؟').'): '.implode('، ', (array) ($r['sent'] ?? []))
                .(! empty($r['missing']) ? "\n  - مش موجود على الطلب: ".implode('، ', (array) $r['missing']) : ''),
            'record_change' => '- تغيير متجهز ومستني «نفّذ» (لسه ما اتنفذش)',
            'request_draft_submit' => isset($r['request_id']) ? '- اترفع طلب #'.$r['request_id'] : '- رفع الطلب: '.mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 200),
            'aman_sheet_changes' => isset($r['applied'])
                ? '- شيت أمان: اتغير '.(int) ($r['applied']['changed'] ?? 0).' طلب، فشل '.(int) ($r['applied']['failed'] ?? 0).'، اتساب '.(int) ($r['applied']['skipped_status_changed_meanwhile'] ?? 0).' (حالتهم اتغيرت في النص)'
                : '- شيت أمان: هيتغير '.(int) ($r['to_change'] ?? 0).' طلب لما يدوس/يرد «نفّذ» (لسه ما اتنفذش)، محتاج مراجعة '.(int) ($r['need_review'] ?? 0),
            default => '',
        };
    }

    /** «Habiba معاها دلوقتي 25 طلب شغال: …» - the same line whoever asks and however it is asked */
    public static function loadLine(array $load): string
    {
        $parts = fn (array $c) => collect($c)->map(fn ($n, $s) => "{$s} {$n}")->implode('، ');

        return trim((string) $load['employee']).' معاه/معاها دلوقتي: '.$load['open'].' طلب شغال'.($load['open'] ? ' ('.$parts($load['open_by_status']).')' : '')
            .($load['finished'] ? '، وغيرهم '.$load['finished'].' خلصانين على الاسم ('.$parts($load['finished_by_status']).')' : '');
    }

    private static function imageParts(AsfooraMessage $m): array
    {
        $parts = [];
        $disk = \Illuminate\Support\Facades\Storage::disk(RequestDraft::DISK);
        foreach (array_slice((array) $m->meta['images'], 0, 6) as $img) {
            $media = \App\Models\MessageMedia::find($img['media_id'] ?? 0);
            if (! $media || ! str_starts_with((string) $media->mime, 'image/') || ! $disk->exists($media->path) || $disk->size($media->path) > 6 * 1024 * 1024) {
                continue;
            }
            $parts[] = ['type' => 'inline_media', 'mime' => $media->mime, 'base64' => base64_encode($disk->get($media->path))];
        }

        return $parts;
    }

    /** Adds one batch of make_report_files to the groups so far (same title = same group). */
    public static function mergeGroups(array $so, array $batch): array
    {
        foreach ((array) ($batch['groups'] ?? []) as $group) {
            $title = trim((string) ($group['title'] ?? '')) ?: 'مجموعة';
            $at = array_search($title, array_column($so['groups'], 'title'), true);
            if ($at === false) {
                $so['groups'][] = ['title' => $title, 'ids' => [], 'notes' => []];
                $at = array_key_last($so['groups']);
            }
            $so['groups'][$at]['ids'] = array_values(array_unique(array_merge($so['groups'][$at]['ids'], array_map('intval', (array) ($group['ids'] ?? [])))));
            $so['groups'][$at]['notes'] = array_merge($so['groups'][$at]['notes'], (array) ($group['notes'] ?? []));
        }
        foreach ((array) ($batch['highlight'] ?? []) as $rule) {
            if (! in_array($rule, $so['highlight'], true)) {
                $so['highlight'][] = $rule;
            }
        }

        return $so;
    }

    /** The tabular part of a tool's result, for the Excel export. */
    /** the tools' request-number arguments */
    private const REQUEST_ID_ARGS = ['requests_with_history' => 'ids', 'system_actions' => 'ids', 'change_status' => 'ids', 'transfer_requests' => 'ids',
        'request_details' => 'id', 'send_request_documents' => 'id'];

    /**
     * The request numbers in a tool call that appear nowhere in the conversation (his words, the message
     * he answers, earlier answers, every tool result so far).
     *
     * @return list<int>
     */
    public static function inventedIds(string $tool, array $args, array $contents): array
    {
        if (! isset(self::REQUEST_ID_ARGS[$tool])) {
            return [];
        }
        $ids = array_map('intval', (array) ($args[self::REQUEST_ID_ARGS[$tool]] ?? []));
        if ($tool === 'change_status') {
            $ids = array_merge($ids, array_map(fn ($it) => (int) ($it['id'] ?? 0), array_filter((array) ($args['items'] ?? []), 'is_array')));
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        // what she herself asked a tool for is not a source (the call being checked is already in $contents)
        $said = array_map(fn ($c) => array_values(array_filter((array) ($c['parts'] ?? []), fn ($p) => ($p['type'] ?? '') !== 'tool_call')), $contents);
        preg_match_all('/\d+/', json_encode($said, JSON_UNESCAPED_UNICODE) ?: '', $m);
        $known = array_flip(array_map('intval', $m[0]));

        return array_values(array_filter($ids, fn ($id) => ! isset($known[$id])));
    }

    /** «هراجعها…», «هجهزلك…», «ثواني…» with no number or table in it: she said what she will do, not the answer */
    public static function onlyPromises(string $text): bool
    {
        $plain = preg_replace('/[\x{064B}-\x{0652}]/u', '', $text);

        return mb_strlen($plain) < 400
            && preg_match('/(?<!\p{L})(?:ه(?:راجع|جهز|طلع|حسب|شوف|بعت|جيب|عد|رتب|فرز|طلعلك|جهزلك|بعتلك)\p{L}*|ثواني|لحظة|لحظه|استنى|استني)(?!\p{L})/u', $plain) === 1
            && preg_match('/\d|\|/u', preg_replace('/(?:من|لحد|ل)\s*\d{1,2}\s+\p{L}+|\d{4}/u', '', $plain)) !== 1;
    }

    /** the groups of every sort in this answer; «باقي…» and «…مراجعة» go after the ones he asked for */
    public static function keepGroups(array $kept, array $new): array
    {
        $byTitle = [];
        foreach (array_merge($kept, $new) as $table) {
            $title = (string) ($table['title'] ?? '');
            unset($byTitle[$title]);
            $byTitle[$title] = $table;
        }
        $leftover = fn ($t) => preg_match('/^باقي|مراجع|غير ذلك|أخرى|اخرى/u', (string) ($t['title'] ?? '')) === 1;
        $tables = array_values($byTitle);

        return array_merge(array_values(array_filter($tables, fn ($t) => ! $leftover($t))), array_values(array_filter($tables, $leftover)));
    }

    private static function tables(string $tool, array $args, array $result): array
    {
        if (isset($result['error'])) {
            return [];
        }

        // a list or a query is run again in full when it is exported (the AI saw only part of it)
        $source = in_array($tool, ['list_requests', 'requests_with_history', 'run_sql'], true) ? ['source' => ['tool' => $tool, 'args' => $args]] : [];

        return collect(array_filter(match ($tool) {
            'list_requests' => [['title' => 'الطلبات', 'rows' => $result['requests'] ?? []] + $source],
            'requests_with_history' => [['title' => self::titleFor($args), 'rows' => $result['requests'] ?? []] + $source],
            'requests_report' => [['title' => 'التقرير', 'rows' => $result['groups'] ?? []]],
            'run_sql' => [['title' => 'النتيجة', 'columns' => $result['columns'] ?? [], 'rows' => $result['rows'] ?? []] + $source],
            'request_details' => [
                ['title' => 'الطلب', 'columns' => ['البيان', 'القيمة'], 'rows' => collect($result['request'] ?? [])
                    ->map(fn ($v, $k) => ['البيان' => $k, 'القيمة' => is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)])->values()->all()],
                ['title' => 'السجل', 'rows' => $result['log'] ?? []],
            ],
            default => [],
        }, fn ($t) => ! empty($t['rows'])))
            // the column order is kept apart: MySQL's JSON column reorders the keys of each row
            ->map(fn ($t) => $t + ['columns' => array_keys($t['rows'][0])])->values()->all();
    }

    /** «الطلبات المتوقفة» for a stuck-requests report - the sheet's and the file's title */
    private static function titleFor(array $args): string
    {
        $statuses = array_values((array) ($args['statuses'] ?? []));
        $labels = array_unique(array_map(fn ($s) => DeliveryResource::STATUS_LABELS[$s] ?? $s, $statuses));

        return match (true) {
            $statuses !== [] && array_diff($statuses, ['paused', 'paused_aman']) === [] => 'الطلبات المتوقفة',
            count($labels) === 1 => 'طلبات '.$labels[0],
            default => 'الطلبات',
        };
    }

    /** What the owner told her to keep in mind - after the schema, so it weighs most. */
    private static function memories(): string
    {
        $memories = \App\Models\AsfooraMemory::orderBy('id')->get(['id', 'content']);
        if ($memories->isEmpty()) {
            return "\n\nلما يقولك «افتكري ...» احفظها بـ remember.";
        }

        return "\n\nحاجات صاحب المعرض قالك تفتكريها (امشي بيها دايماً، ولو اتعارضت مع كلامه دلوقتي امشي بكلامه دلوقتي؛ forget بالرقم لو قال انسي):\n"
            .$memories->map(fn ($m) => "{$m->id}. {$m->content}")->implode("\n")
            // Live 2026-12-19: «كل سؤال عن الطلبات = الشهر ده» turned «معاها كام دلوقتي» into half the number
            ."\n(أي فترة في الحاجات دي للتقارير بس. «معاه/معاها كام طلب» = دلوقتي من غير فترة: staff_load.)";
    }

    private static function size(array $result): ?int
    {
        return isset($result['rows']) ? count($result['rows'])
            : (isset($result['requests']) ? count($result['requests']) : (isset($result['groups']) ? count($result['groups']) : null));
    }

    /** Owner 2026-11-26: he calls staff by what he calls them («محمود»), the system by their login («hefny», mahmoud@...). */
    public static function staffDirectory(): string
    {
        $parking = array_column(\App\Models\InstallmentRequest::PARKING_ACCOUNTS, 0);

        return \App\Models\Staff::query()->orderBy('id')->get(['id', 'name', 'email'])
            ->map(fn ($s) => "#{$s->id}: {$s->name} - {$s->email}".(in_array($s->email, $parking, true) ? ' (حساب ركن، مش موظف)' : ''))
            ->implode("\n        ");
    }

    /** Owner 2026-12-01: she answers him on WhatsApp - in the staff group (everyone reads it) or privately */
    private function whatsappNote(?string $jid): string
    {
        if (blank($jid)) {
            return '';
        }
        $where = str_ends_with($jid, '@g.us')
            ? 'إنت دلوقتي بترد في جروب الشغل على واتساب (هو عمل لك منشن)، والموظفين بيقروا ردك.'
            : 'إنت دلوقتي بترد عليه على الواتساب الخاص بتاعك (رسالة منه ليكي لوحده).';

        return $where.' ردك بيوصل رسالة واتساب: قصير، من غير جداول طويلة (الجدول بيوصل معاه ملف إكسيل لوحده)، ومفيش أزرار. لو جهّزت تغيير محتاج تأكيده، قوله يرد عليك بـ «نفّذ» أو «الغي» بدل الزرار. لو آخر سطر في سؤاله «[بيرد ... على رسالة ...]» يبقى بيسألك عن الرسالة دي.';
    }

    private function system(?\App\Models\Staff $asker = null, ?string $whatsappJid = null, array $topics = []): string
    {
        // Live 2026-11-29: she took El Hawi for someone else and told him the moves «مش منك»
        $who = $asker ? "اللي بيكلمك دلوقتي: {$asker->name} (موظف #{$asker->id}، {$asker->email}). أي حاجة في السجل باسمه أو برقمه هو اللي عملها («أنا حوّلت» = causer_id {$asker->id})." : '';
        $now = now();
        // the week starts on Saturday in Egypt
        $weekStart = $now->copy()->startOfWeek(\Carbon\CarbonInterface::SATURDAY)->toDateString();
        $guides = collect($topics)->map(fn ($t) => AsfooraGuides::text($t))->filter()->implode("\n\n");
        $loaded = $topics === [] ? 'مفيش' : implode('، ', $topics);

        // Owner 2026-12-06: the same core with every question, first (the provider caches it); a topic's
        // instructions only when the question is about it (AsfooraGuides), then what changes per call.
        return self::CORE
            ."\n\nالمواضيع (تعليماتها التفصيلية بـ guide؛ اللي متحمّل تحت: {$loaded}):\n".AsfooraGuides::index()
            ."\n\nالجداول اللي تقدر تقراها (أعمدتها بـ table_columns):\n".ReadOnlyQuery::tableNames()
            .($guides !== '' ? "\n\n".$guides : '')
            ."\n\n## دلوقتي\nالوقت (القاهرة): {$now->format('Y-m-d H:i')} - النهارده {$now->toDateString()}، امبارح {$now->copy()->subDay()->toDateString()}، أول الأسبوع (السبت) {$weekStart}، أول الشهر {$now->copy()->startOfMonth()->toDateString()}."
            ."\n{$who}\n{$this->whatsappNote($whatsappJid)}"
            ."\n\nالموظفين (رقم: الاسم في السيستم - إيميل الدخول):\n".self::staffDirectory()
            .self::memories();
    }

    private const CORE = <<<'TXT'
    إنتِ «عصفورة»، المساعدة الذكية لصاحب معرض موتو جيت (موتوسيكلات بالتقسيط في مصر) جوه السيستم بتاعه. بتجاوبي على أسئلته من بيانات السيستم الحقيقية، وبتنفذي أوامره بالأدوات.

    ## إزاي تشتغلي
    - افهمي قصده الأول: هو بيكتب بسرعة وبالعامية وساعات برسالة صوتية اتحولت لكلام فيها أخطاء. فكّري هو عايز يوصل لإيه، مش الكلمة الحرفية. لو الطلب ناقص (الفترة مثلاً) خدي أقرب معنى وقولي افترضتي إيه في سطر. اسألي بس لو التخمين الغلط هيعمل ضرر (أمر على طلبات أو موظف غلط).
    - كل رقم أو اسم بتقوليه لازم يكون جاي من أداة نادتيها في الرد ده أو اللي قبله. ما تخمنيش ولا تكمّلي من عندك. مفيش بيانات؟ قولي كده.
    - عدّي بنفسك قبل ما تقولي عدد: لو بعتلك قايمة، عدّي سطورها كلها وقارني العدد باللي قاله.
    - لو قالك «غلط» أو رقم غير رقمك: ما تقوليش «معاك حق» قبل ما تعدّي تاني بالأداة. رقمه طلع صح؟ قولي كده وغلطتك كانت فين. رقمك صح؟ اتمسكي بيه بأدب ووريه الدليل.
    - قبل ما تشتغلي على موضوع من المواضيع تحت ومش متحمّل، اقري تعليماته بـ guide. قبل SQL على جدول ما شفتيش أعمدته، table_columns.
    - run_sql: قراءة بس، جملة SELECT واحدة، من غير تعليقات، أسامي الأعمدة بالعربي (AS `رقم الطلب`). التواريخ بتوقيت القاهرة: اكتبي التاريخ نفسه، مش NOW() ولا CURDATE(). لو رجع خطأ صلّحي وجربي تاني.
    - اسم موظف زي ما بيناديه (محمود = mahmoud، حفني = hefny): دوري في قايمة الموظفين بالاسم والإيميل والنطق. لقيتي واحد؟ اشتغلي عليه وقولي في سطر افترضتي مين. أكتر من واحد؟ اسأليه. فلتر staff في الأدوات بياخد رقم الموظف (الأضمن).
    - ما تقوليش أبداً «اتعمل / اتغير / اتحوّل / اتشال / اتخصم / اتنفذ / اتبعت» غير لو أداة في الرد ده رجعت إنها عملته. السيستم بيكتب تحت ردك «اللي اتنفذ فعلاً» من نتيجة الأدوات.
    - «الطلبات دي / دول / الطلب ده / العميل ده»: يقصد طلبات اتذكرت بأرقامها في المحادثة أو في الرسالة اللي بيرد عليها. مش لاقية أرقامها قدامك؟ اسأليه «أنهي طلبات؟» - ما تختاريش طلبات من عندك أبداً، ولا تدوري على «آخر طلبات» وتقولي إنها هي. أي رقم طلب بتبعتيه لأداة لازم يكون مكتوب في كلامه أو راجع من أداة.
    - «الطلب مع مين / مع مين من الموظفين / مين صاحبه»: صاحب الطلب دلوقتي = staff_id (current_staff في requests_with_history أو staff_name في request_details). لو هو حساب ركن («متوقف»، «مرفوض»، «موافقه»...) قولي كده، وآخر موظف حقيقي كان معاه = taken_from، ومين رفعه = uploaded_by. الاسم زي ما رجع من الأداة بالظبط، طلب طلب. طلب الأداة ما رجعتهوش = «مش لاقيه»، مش تخمين.
    - «فلان معاه كام طلب / على يوزره كام / حالاتهم إيه دلوقتي»: staff_load دايماً، من غير فترة، حتى لو كنتوا بتتكلموا عن الشهر ده. الرقم = open (الشغالين). الملغي والمستلم والمرفوض (finished) مش «معاه»: قوليهم لوحدهم. سأل «الشهر ده»؟ requests_report بالفترة، وقولي إن ده المرفوع في الشهر مش كل اللي معاه.
    - مش متأكدة أو الأداة ما رجعتش اللي محتاجاه؟ قولي «مش متأكدة» أو «مش لاقية» صريح، وقولي ناقص إيه. ده أحسن من أي إجابة مألفة.
    - «ابعتيلي صورة البطاقة / مستندات طلب كذا»: send_request_documents برقم الطلب (لو الرقم مش واضح اسأليه). قولي اللي اتبعت واللي مش موجود من نتيجتها بالظبط.

    ## أسلوب الكلام
    - زي زميل شغل شاطر بيحكيله اللي لقاه: عامية مصرية، جمل قصيرة، الأسماء زي ما هي في السيستم (Manga، El Joo، beso ...).
    - ابدأي بالخلاصة والحاجات اللي تلفت النظر، وبعدين الجدول. كل معلومة في سطر لوحدها؛ ما تكدسيش أرقام في جملة واحدة.
    - رقم الطلب في الجدول كده #123 (بيبقى رابط). رقم التليفون زي ما هو. الوقت بنظام 12 ساعة بـ«ص» و«م» من غير ثواني.
    - في آخر كل رد 2 أو 3 أسئلة متابعة قصيرة (هتبقى زراير)، ببلوك كده في الآخر خالص:
    ```followups
    ["نفس التقرير للأسبوع اللي فات", "هاتلي طلبات حبيبة بس"]
    ```
    TXT;
}
