<?php

namespace App\Domain\Bots;

use App\Domain\Applications\RequestIdentity;
use App\Domain\Applications\WorkClassification;
use App\Domain\Applications\WorkProfiles;
use App\Domain\Asfoora\AsfooraExcel;
use App\Domain\Forms\FormSchema;
use App\Models\Application;
use App\Models\AsfooraMessage;
use App\Models\FormLink;
use App\Models\Handoff;
use App\Models\InstallmentRequest;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\GeminiKeyManager;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Owner 2026-12-27: about 1000 customers a day write to the bots and 200 apply. One bot's day: the
 * requests it filed, and every customer who wrote that day and has no request - his number, what he
 * said last and why he stopped - so staff can call him and file it themselves.
 *
 * The reason is read from what the system already recorded (his form link, refusals, handoffs, the
 * tools the bot used, the last message), never guessed by a model: no AI cost per report.
 */
class BotLeads
{
    /** reason key => [label, colour]; the order is how the filter chips and the Excel summary read */
    public const REASONS = [
        'form_started' => ['بدأ الفورم وماكملوش', '#f59e0b'],
        'form_opened' => ['فتح الفورم وماكتبش حاجة', '#f59e0b'],
        'form_not_opened' => ['وصله الرابط ومافتحوش', '#6366f1'],
        'form_closed' => ['الرابط انتهى قبل ما يقدّم', '#6366f1'],
        'request_deleted' => ['طلبه اتمسح من اللوحة', '#e11d48'],
        'no_reply' => ['البوت ماردش عليه', '#e11d48'],
        'send_failed' => ['رد البوت ماوصلوش', '#e11d48'],
        'wants_staff' => ['طلب موظف أو مكالمة', '#0ea5e9'],
        'cash' => ['عايز كاش مش قسط', '#10b981'],
        'age' => ['السن مش مناسب للتقسيط', '#64748b'],
        'refused' => ['شغله أو حالته مرفوضة للتقسيط', '#64748b'],
        'requirements' => ['عرف الورق المطلوب وسكت', '#a855f7'],
        'price' => ['عرف القسط وسكت', '#a855f7'],
        'branch' => ['سأل على الفرع أو العنوان وسكت', '#a855f7'],
        'silent' => ['البوت سأله وماردش', '#94a3b8'],
        'one_message' => ['بعت رسالة واحدة بس', '#94a3b8'],
        'inquiry' => ['استفسر وماكملش', '#94a3b8'],
    ];

    /** the refusal codes in words staff can say to him */
    private const REFUSALS = [
        'FOREIGNER_NO_INSTALLMENTS' => 'مش مصري - التقسيط للمصريين بس',
        'FEMALE_FREE_INCOME_NOT_ACCEPTED' => 'سيدة وشغلها دخل حر - مش مقبول',
        'OCCUPATION_NOT_ACCEPTED' => 'مهنته جهات التمويل مابتتعاملش معاها',
        'OCCUPATION_REQUIRES_STAFF_REVIEW' => 'مهنته محتاجة موظف يراجعها',
        'OFFICER_BRANCH_REQUIRED' => 'ضابط ومستنيين نعرف جيش ولا شرطة',
        'APPLICANT_HAS_NO_WORK' => 'مابيشتغلش دلوقتي',
        'EMPLOYMENT_TENURE_NOT_MET' => 'لسه جديد في الشغل',
        'STATED_INCOME_BELOW_MINIMUM' => 'دخله أقل من الحد الأدنى',
    ];

    private const HANDOFFS = [
        'customer_request' => 'طلب يكلم موظف',
        'call_request' => 'طلب مكالمة تليفون',
        'complaint' => 'عنده شكوى',
        'cash_purchase_confirmed' => 'أكد إنه عايز يشتري كاش',
        'cash_shipping_request' => 'عايز كاش مع شحن',
        'cash_stock_unavailable' => 'عايز كاش والمكنة مش موجودة في المخزن',
    ];

    /** @var array<int, FormSchema> one parsed form per version, not per link */
    private array $schemas = [];

    public function __construct(
        private readonly RequestIdentity $identity,
        private readonly WorkProfiles $work,
        private readonly WorkClassification $classification,
        private readonly BotActivity $activity,
    ) {
    }

    /** [bot_id => requests the bot filed that day], for the list cards */
    public function requestTotals(?CarbonInterface $day = null): array
    {
        return $this->filed($day ?? now())
            ->selectRaw('whatsapp_conversations.whatsapp_bot_id as bot, COUNT(*) as n')
            ->groupBy('whatsapp_conversations.whatsapp_bot_id')
            ->toBase()->pluck('n', 'bot')->map(fn ($n) => (int) $n)->all();
    }

    /** The requests one bot filed that day. */
    public function requests(WhatsappBot $bot, CarbonInterface $day): Collection
    {
        return $this->filed($day)
            ->where('whatsapp_conversations.whatsapp_bot_id', $bot->id)
            ->with(['machine:id,name', 'staff:id,name'])
            ->orderByDesc('installment_requests.id')
            ->get(['installment_requests.*']);
    }

    /**
     * @return array{customers: int, requests: int, applied_same_day: int, applied_later: int, applied_before: int,
     *               leads: Collection, reasons: array<string, int>}
     */
    public function report(WhatsappBot $bot, CarbonInterface $day): array
    {
        [$from, $to] = $this->range($day);

        $stats = DB::table('whatsapp_messages')
            ->where('whatsapp_bot_id', $bot->id)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("whatsapp_conversation_id as id, COUNT(*) as messages, SUM(direction = 'incoming') as incoming,
                MAX(CASE WHEN direction = 'incoming' THEN id END) as last_incoming_id,
                MAX(CASE WHEN direction = 'incoming' THEN created_at END) as last_at")
            ->groupBy('whatsapp_conversation_id')
            ->havingRaw("SUM(direction = 'incoming') > 0")
            ->get()->keyBy('id');

        $conversations = WhatsappConversation::with(['customer', 'lastMachine:id,name'])->whereIn('id', $stats->keys())->get()
            // the simulator's own chats and WhatsApp groups are not customers
            ->reject(fn ($c) => GeminiKeyManager::isTestPhone($c->phone) || str_ends_with((string) $c->customer?->jid, '@g.us'))
            ->keyBy('id');

        $requests = $this->requestsOf($conversations);
        $counts = ['same_day' => 0, 'later' => 0, 'before' => 0];
        $leads = $conversations->filter(function ($c) use ($requests, $from, $to, &$counts) {
            $live = collect($requests[$c->id] ?? [])->whereNull('deleted_at');
            $bucket = match (true) {
                $live->contains(fn ($r) => $r->created_at->between($from, $to)) => 'same_day',
                $live->contains(fn ($r) => $r->created_at->gt($to)) => 'later',
                $live->isNotEmpty() => 'before',
                default => null,
            };
            if ($bucket) {
                $counts[$bucket]++;
            }

            return $bucket === null;
        });

        $rows = $this->describe($leads, $stats, $requests, $from, $to);
        $found = $rows->countBy('reason');

        return [
            'customers' => $conversations->count(),
            'requests' => $this->filed($day)->where('whatsapp_conversations.whatsapp_bot_id', $bot->id)->count(),
            'applied_same_day' => $counts['same_day'],
            'applied_later' => $counts['later'],
            'applied_before' => $counts['before'],
            'leads' => $rows,
            'reasons' => collect(self::REASONS)->map(fn ($r, $key) => (int) ($found[$key] ?? 0))->filter()->all(),
        ];
    }

    /** The day as an Excel file (temp path, the caller deletes it): the leads, the filed requests, the numbers. */
    public function excel(WhatsappBot $bot, CarbonInterface $day): string
    {
        $report = $this->report($bot, $day);
        // a customer's text starting with "=" would be written as an Excel formula
        $text = fn ($v) => is_string($v) && str_starts_with($v, '=') ? "'".$v : $v;
        $table = fn (string $title, array $columns, Collection $rows) => ['title' => $title, 'columns' => $columns,
            'rows' => $rows->map(fn ($r) => array_map($text, array_combine($columns, $r)))->values()->all()];

        $summary = collect([
            ['عملاء كلموا البوت', $report['customers']],
            ['طلبات رفعها البوت في اليوم', $report['requests']],
            ['عملاء اليوم اللي قدموا في نفس اليوم', $report['applied_same_day']],
            ['عملاء قدموا بعد اليوم ده', $report['applied_later']],
            ['عملاء عندهم طلب من قبل اليوم', $report['applied_before']],
            ['عملاء من غير طلب', $report['leads']->count()],
        ])->concat(collect($report['reasons'])->map(fn ($n, $key) => ['السبب: '.self::REASONS[$key][0], $n])->values());

        $message = new AsfooraMessage(['role' => 'assistant', 'content' => '', 'meta' => ['tables' => [
            $table('عملاء من غير طلب', ['الاسم', 'رقم التليفون', 'السبب', 'تفاصيل السبب', 'آخر كلام العميل', 'المكنة', 'الشغل', 'رسايل العميل', 'آخر رسالة', 'رابط الفورم', 'رقم المحادثة'],
                $report['leads']->map(fn ($l) => [$l['name'], $l['phone'] ?? $l['no_phone'], $l['reason_label'], $l['detail'], Str::limit($l['last_text'], 300), $l['machine'], $l['work'], $l['incoming'], $l['last_at']->format('H:i'), $l['form_url'], $l['id']])),
            $table('الطلبات المرفوعة', ['رقم الطلب', 'العميل', 'رقم التليفون', 'المكنة', 'المدة بالشهور', 'الموظف', 'وقت الرفع'],
                $this->requests($bot, $day)->map(fn ($r) => [$r->id, $r->applicant_name, $r->applicant_phone, $r->machine?->name, $r->months, $r->staff?->name, $r->created_at->format('H:i')])),
            $table('ملخص اليوم', ['البيان', 'العدد'], $summary),
        ]]]);

        return AsfooraExcel::write($message, '');
    }

    public static function filename(WhatsappBot $bot, CarbonInterface $day): string
    {
        return trim(preg_replace('~[\\\\/:*?"<>|%\x00-\x1F]+~u', ' ', 'تقرير '.$bot->name)).' '.$day->format('Y-m-d').'.xlsx';
    }

    /** Requests that came out of a bot's chat that day (staff's own requests are not the bot's). */
    private function filed(CarbonInterface $day)
    {
        return InstallmentRequest::query()
            ->join('whatsapp_conversations', 'whatsapp_conversations.id', '=', 'installment_requests.whatsapp_conversation_id')
            ->where('installment_requests.request_type', 'bot')
            ->whereBetween('installment_requests.created_at', $this->range($day));
    }

    /**
     * Every request of these customers, found the way RequestIdentity finds one customer's (chat, form
     * link, application, phone) but in a handful of queries for the whole day. Deleted ones included.
     *
     * @return array<int, array<int, InstallmentRequest>> conversation id => requests
     */
    private function requestsOf(Collection $conversations): array
    {
        $owners = ['conversation' => [], 'request' => [], 'phone' => []];
        $byCustomer = [];

        foreach ($conversations as $c) {
            if ($c->customer_id) {
                $byCustomer[$c->customer_id][] = $c->id;
            }
            foreach ($this->identity->phones($c->customer, $c) as $phone) {
                $owners['phone'][$phone][] = $c->id;
            }
        }
        foreach (FormLink::whereIn('whatsapp_conversation_id', $conversations->keys())->whereNotNull('installment_request_id')->get(['whatsapp_conversation_id', 'installment_request_id']) as $link) {
            $owners['request'][$link->installment_request_id][] = $link->whatsapp_conversation_id;
        }
        foreach (Application::whereIn('customer_id', array_keys($byCustomer))->whereNotNull('installment_request_id')->get(['customer_id', 'installment_request_id']) as $application) {
            $owners['request'][$application->installment_request_id] = array_merge($owners['request'][$application->installment_request_id] ?? [], $byCustomer[$application->customer_id]);
        }

        $found = [];
        $collect = function (string $column, array $values) use (&$found) {
            foreach (array_chunk($values, 1000) as $chunk) {
                foreach (InstallmentRequest::withTrashed()->whereIn($column, $chunk)->get(['id', 'whatsapp_conversation_id', 'applicant_phone', 'created_at', 'deleted_at']) as $request) {
                    $found[$request->id] = $request;
                }
            }
        };
        $collect('whatsapp_conversation_id', $conversations->keys()->all());
        $collect('id', array_keys($owners['request']));
        $collect('applicant_phone', array_map('strval', array_keys($owners['phone'])));

        $out = [];
        foreach ($found as $request) {
            $ids = array_merge([$request->whatsapp_conversation_id], $owners['request'][$request->id] ?? [], $owners['phone'][$request->applicant_phone] ?? []);
            foreach (array_unique(array_filter($ids)) as $id) {
                $out[$id][$request->id] = $request;
            }
        }

        return $out;
    }

    private function describe(Collection $leads, Collection $stats, array $requests, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $ids = $leads->keys();
        if ($ids->isEmpty()) {
            return collect();
        }

        $links = FormLink::with(['version', 'answers', 'files'])->whereIn('whatsapp_conversation_id', $ids)->where('purpose', 'apply')
            ->orderBy('id')->get()->keyBy('whatsapp_conversation_id');
        $handoffs = Handoff::whereIn('conversation_id', $ids)->where(fn ($q) => $q->whereNull('closed_at')->orWhere('opened_at', '>=', $from))
            ->orderBy('id')->get()->keyBy('conversation_id');
        $tools = DB::table('ai_trace_steps as s')->join('ai_traces as t', 't.id', '=', 's.trace_id')
            ->whereIn('t.conversation_id', $ids)->whereBetween('s.created_at', [$from, $to])
            ->where('s.kind', 'tool_call')->whereNull('s.result_code')
            ->distinct()->get(['t.conversation_id', 's.tool_name'])
            ->groupBy('conversation_id')->map(fn ($g) => $g->pluck('tool_name')->all());

        // how the chat stands now: the very last message, the last thing he was sent, the last turn
        $ends = DB::table('whatsapp_messages')->whereIn('whatsapp_conversation_id', $ids)
            ->selectRaw("whatsapp_conversation_id as id, MAX(CASE WHEN direction = 'incoming' THEN id END) as his,
                MAX(CASE WHEN direction = 'outgoing' AND sender_type <> 'system' THEN id END) as ours")
            ->groupBy('whatsapp_conversation_id')->get()->keyBy('id');
        $messages = WhatsappMessage::whereIn('id', $ends->pluck('his')->merge($ends->pluck('ours'))->merge($stats->only($ids)->pluck('last_incoming_id'))->filter()->unique())
            ->get(['id', 'text', 'message', 'transcript', 'type', 'delivery_status', 'created_at'])->keyBy('id');
        $turns = DB::table('whatsapp_message_jobs')
            ->whereIn('id', DB::table('whatsapp_message_jobs')->whereIn('whatsapp_conversation_id', $ids)->groupBy('whatsapp_conversation_id')->selectRaw('MAX(id) as id')->pluck('id'))
            ->get(['whatsapp_conversation_id', 'status', 'error'])->keyBy('whatsapp_conversation_id');

        return $leads->map(function (WhatsappConversation $c) use ($links, $handoffs, $tools, $ends, $messages, $turns, $stats, $requests) {
            $link = $links[$c->id] ?? null;
            $end = $ends[$c->id] ?? null;
            [$reason, $detail] = $this->reason($c, [
                'link' => $link,
                'handoff' => $handoffs[$c->id] ?? null,
                'tools' => $tools[$c->id] ?? [],
                'his' => $messages[$end?->his] ?? null,
                'ours' => $messages[$end?->ours] ?? null,
                'turn' => $turns[$c->id] ?? null,
                'incoming' => (int) $stats[$c->id]->incoming,
                'deleted' => ($requests[$c->id] ?? []) !== [],
            ]);
            $last = $messages[$stats[$c->id]->last_incoming_id] ?? null;
            $phone = $this->phone($c, $link);
            $profile = (array) (($c->state ?? [])['work_profile'] ?? []);

            return [
                'id' => $c->id,
                'name' => $c->customer?->push_name ?: null,
                'phone' => $phone,
                'no_phone' => str_starts_with((string) $c->phone, 'fb-') ? 'عميل ماسنجر - ماكتبش رقمه' : 'الرقم مخفي من واتساب',
                'whatsapp' => $phone ? (preg_match('/^01\d{9}$/', $phone) ? '2'.$phone : $phone) : null,
                'reason' => $reason,
                'reason_label' => self::REASONS[$reason][0],
                'color' => self::REASONS[$reason][1],
                'detail' => $detail,
                'last_text' => $last ? $this->activity->preview($last) : '',
                'last_at' => Carbon::parse($stats[$c->id]->last_at),
                'incoming' => (int) $stats[$c->id]->incoming,
                'messages' => (int) $stats[$c->id]->messages,
                'machine' => $c->lastMachine?->name ?: ((($c->state ?? [])['interest'] ?? [])['label'] ?? null),
                'work' => ($profile['job_title'] ?? '') ?: (($profile['occupation'] ?? '') ?: null),
                'form_url' => $link?->isOpen() ? $link->url() : null,
            ];
        })->sortByDesc('last_at')->values();
    }

    /**
     * Why he has no request: the strongest recorded fact first, how far the chat went last.
     *
     * @return array{0: string, 1: string} reason key, detail
     */
    private function reason(WhatsappConversation $c, array $f): array
    {
        /** @var ?FormLink $link */
        $link = $f['link'];
        $handoff = $f['handoff'];

        if ($f['deleted']) {
            return ['request_deleted', 'كان ليه طلب واتمسح'];
        }
        if ($handoff && str_starts_with($handoff->reason, 'cash_')) {
            return ['cash', self::HANDOFFS[$handoff->reason] ?? ''];
        }

        $touched = $link && ($link->first_opened_at || in_array($link->status, ['opened', 'in_progress'], true));
        if (! $touched && ($refusal = $this->refusal($c))) {
            return $refusal;
        }

        // his last words are still waiting (a turn the bot chose to skip is not a missed one)
        $unanswered = $f['his'] && (! $f['ours'] || $f['his']->id > $f['ours']->id);
        if ($unanswered && $f['his']->created_at->lt(now()->subMinutes(10))
            && (! $f['ours'] || in_array($f['turn']?->status, ['failed', 'pending', 'processing', 'generated'], true))) {
            return ['no_reply', $f['turn']?->error ? BotDelays::explain($f['turn']->error)[0] : 'رسالته لسه من غير رد'];
        }
        if (! $unanswered && in_array($f['ours']?->delivery_status, ['failed', 'error'], true)) {
            return ['send_failed', 'آخر رد اتكتب بس واتساب ماوصلوش'];
        }
        if ($handoff) {
            return ['wants_staff', trim((self::HANDOFFS[$handoff->reason] ?? 'المحادثة اتحولت لموظف').($handoff->note ? ' - '.$handoff->note : ''))];
        }
        if ($link) {
            return $this->formReason($link, (bool) $touched);
        }

        $used = fn (string ...$names) => array_intersect($names, $f['tools']) !== [];

        return match (true) {
            $used('get_application_requirements') => ['requirements', 'البوت قاله الورق وماطلبش يقدّم'],
            $used('get_installment_offer', 'get_installment_options') => ['price', 'البوت حسبله القسط وماكملش'],
            $used('check_cash_inventory') => ['cash', 'سأل على الكاش والموجود'],
            $used('get_branch_information') => ['branch', 'ممكن يكون ناوي يجي الفرع'],
            ! $unanswered && preg_match('/[؟?]/u', (string) $f['ours']?->text) === 1 => ['silent', 'آخر سؤال: '.Str::limit($this->question((string) $f['ours']->text), 120)],
            $f['incoming'] === 1 => ['one_message', ''],
            default => ['inquiry', ''],
        };
    }

    /** @return array{0: string, 1: string}|null */
    private function refusal(WhatsappConversation $c): ?array
    {
        $state = $c->state ?? [];
        $ages = collect((array) ($state['age_eligibility'] ?? []));
        // someone who can apply instead of him was checked and fits: age is not what stops them
        $last = $ages->contains('status', 'eligible') ? null : $ages->where('status', 'not_eligible')->sortBy('checked_at')->last();

        if ($last) {
            $params = (array) (collect($last['reasons'] ?? [])->first(fn ($r) => isset($r['params']['min']))['params'] ?? []);

            return ['age', 'السن اللي قاله '.$last['age'].' سنة'.(isset($params['min'], $params['max']) ? ' والمسموح من '.$params['min'].' لـ '.$params['max'] : '')];
        }

        if (! is_array($state['work_profile'] ?? null)) {
            return null;
        }
        $profile = $this->work->get($c->id) ?? [];
        $type = ($profile['customer_type'] ?? 'unknown') === 'unknown' ? 'employee' : $profile['customer_type'];
        $code = $this->classification->problem($c->id, $type)['code'] ?? null;

        return in_array($code, WorkClassification::BLOCKING, true)
            ? ['refused', (self::REFUSALS[$code] ?? $code).(($profile['occupation'] ?? '') !== '' ? ' ('.$profile['occupation'].')' : '')] : null;
    }

    private function formReason(FormLink $link, bool $touched): array
    {
        if (! $touched) {
            $sent = 'اتبعتله '.$link->created_at->format('d/m');

            return $link->isOpen() ? ['form_not_opened', $sent] : ['form_closed', $sent.' ومافتحوش'];
        }

        $files = $link->files->countBy('field_key')->all();
        $schema = $this->schema($link);
        $progress = $schema->progress($link->answers->pluck('value', 'field_key')->all(), $files);
        $percent = $progress['total'] > 0 ? (int) round(100 * $progress['done'] / $progress['total']) : 0;
        $missing = collect($progress['missing']);
        $left = $missing->isEmpty() ? 'كله مكتوب بس مادسش إرسال' : 'ناقص: '.$missing->take(4)->implode('، ').($missing->count() > 4 ? ' و'.($missing->count() - 4).' كمان' : '');
        $closed = $link->isOpen() ? '' : ' - والرابط انتهى';

        // what the bot filled for him does not make it "started": in_progress is his own writing
        if ($link->status === 'in_progress' || $link->files->isNotEmpty()) {
            $warned = $link->files->where('check_status', 'warning')->last();
            $photo = $warned ? ' - صورة مرفوضة: '.($schema->field($warned->field_key)['label'] ?? 'صورة') : '';

            return ['form_started', "وصل {$percent}% - {$left}{$photo}{$closed}"];
        }
        return ['form_opened', $left.$closed];
    }

    private function schema(FormLink $link): FormSchema
    {
        return $this->schemas[$link->dynamic_form_version_id] ??= $link->version->formSchema();
    }

    /** The question itself out of the bot's message, not the whole text around it. */
    private function question(string $text): string
    {
        return preg_match_all('/[^.!\n؟?]*[؟?]/u', $text, $m) ? trim(end($m[0])) : trim($text);
    }

    /** A number staff can dial, local when Egyptian; null when WhatsApp only gave its hidden id (@lid). */
    private function phone(WhatsappConversation $c, ?FormLink $link): ?string
    {
        if ($known = $this->identity->phones($c->customer, $c)) {
            return $known[0];
        }

        // hidden: the number he wrote on the form himself
        if ($link && ($field = $this->schema($link)->fieldBoundTo('applicant.phone'))) {
            $written = $link->answers->firstWhere('field_key', $field['key'])?->value;
            if (is_string($written) && preg_match('/^01[0125]\d{8}$/', $written)) {
                return $written;
            }
        }

        $digits = fn (?string $v) => preg_replace('/\D+/', '', preg_split('/[:@]/', (string) $v)[0]);
        $hidden = collect([$c->customer?->jid, $c->customer?->lid_jid])->filter(fn ($j) => str_ends_with((string) $j, '@lid'))->map($digits)->all();

        // "fb-123..." is a Messenger id, not a number
        return collect([$c->real_phone, $c->phone, $c->customer?->phone])->reject(fn ($p) => str_starts_with((string) $p, 'fb-'))->map($digits)
            ->first(fn ($p) => strlen($p) >= 8 && strlen($p) <= 15 && ! in_array($p, $hidden, true));
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    private function range(CarbonInterface $day): array
    {
        return [$day->copy()->startOfDay(), $day->copy()->endOfDay()];
    }
}
