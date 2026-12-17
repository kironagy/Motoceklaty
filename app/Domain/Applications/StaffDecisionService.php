<?php

namespace App\Domain\Applications;

use App\Domain\Documents\DocumentLifecycle;
use App\Models\Application;
use App\Models\ApplicationData;
use App\Models\ApplicationDocument;
use App\Models\ApplicationEvent;
use App\Models\CustomerAttribute;
use App\Models\DocumentType;
use App\Models\Handoff;
use App\Models\InstallmentRequest;

/**
 * What happens to the customer when staff change a bot request's status in
 * the deliveries page: he is told right away (approved / paused and why /
 * rejected / canceled), and when staff need something from him - a clearer
 * ID photo, corrected data - the bot asks for exactly that, then puts the
 * same request back in the staff queue. No second request, no second review.
 */
class StaffDecisionService
{
    public const ACTION_DATA = 'data';

    public const ACTION_BRANCH = 'visit_branch';

    public function __construct(
        private readonly DocumentLifecycle $lifecycle,
        private readonly LegacyRequestProjector $projector,
        private readonly ApplicationStateMachine $stateMachine,
    ) {
    }

    /** Options for "المطلوب من العميل" in the deliveries form. */
    public static function actionOptions(): array
    {
        $documents = DocumentType::where('is_active', true)->orderBy('id')->get()
            ->mapWithKeys(fn (DocumentType $t) => [$t->key => 'يبعت '.$t->label.' تاني'])
            ->all();

        return $documents + [
            self::ACTION_DATA => 'يصحح بيانات (اكتب إيه في السبب)',
            self::ACTION_BRANCH => 'ييجي الفرع',
        ];
    }

    /**
     * Staff paused the request asking for a document or a data fix: the
     * application waits for exactly that, and the conversation goes back to
     * the bot so the customer's reply is handled.
     */
    public function requestFromCustomer(InstallmentRequest $request, ?string $reason, ?string $previousStatus): void
    {
        $application = $request->application;
        $action = (string) $request->customer_action;
        $documentType = $action !== '' ? DocumentType::where('key', $action)->first() : null;

        // No specific action picked: staff wrote only the reason ("ضهر
        // البطاقه", "مطلوب مفردات مرتب"). The bot reads it with the customer
        // and gets him to send what it names. A branch visit needs no bot.
        if (! $application || $action === self::ACTION_BRANCH || (! $documentType && $action !== self::ACTION_DATA && trim((string) $reason) === '')) {
            return;
        }

        // The copy staff rejected stops counting, so the bot asks for it.
        if ($documentType) {
            ApplicationDocument::where('application_id', $application->id)
                ->where('document_type_id', $documentType->id)
                ->where('status', 'accepted')
                ->get()
                ->each(fn (ApplicationDocument $d) => $this->lifecycle->supersede($d, 'staff_requested_again'));
        }

        if ($application->status !== 'needs_more_info' && $this->stateMachine->canTransition($application, 'needs_more_info')) {
            $this->stateMachine->transition($application, 'needs_more_info', 'staff_requested_from_customer', 'staff', [
                'installment_request_id' => $request->id, 'action' => $action,
            ]);
        }

        $application->update(['staff_request' => [
            'type' => $documentType ? 'document' : ($action === self::ACTION_DATA ? 'data' : 'reason'),
            'document' => $documentType?->key,
            'label' => $documentType?->label,
            'reason' => $reason,
            'requested_at' => now()->toIso8601String(),
            'previous_status' => $previousStatus,
            'installment_request_id' => $request->id,
        ]]);

        // Dynamic Links: a request that came from the form gets its data fixed on the form - the
        // same answers reopened with the staff's reason on top (a document is still asked in the chat).
        // Owner 2026-12-14: no more - the customer does not edit a request he sent («مش عايز العميل
        // يعدل ع الطلب تاني بعد اما يقدم»); the pause message tells him what is wrong instead.
        if (false && ! $documentType && $action !== self::ACTION_BRANCH && \App\Domain\Forms\FormLinkService::formsMode()
            && ($submitted = \App\Models\FormLink::where('application_id', $application->id)->where('status', 'submitted')->latest('id')->first())) {
            app(\App\Domain\Forms\FormLinkService::class)->reopenForFix($submitted, trim((string) $reason) ?: 'تصحيح البيانات');
        }

        $conversation = $request->whatsappConversation;

        if ($conversation && $conversation->status === 'awaiting_agent') {
            $conversation->update(['status' => 'open']);
            Handoff::where('conversation_id', $conversation->id)->whereNull('closed_at')->update(['closed_at' => now()]);
        }
    }

    /** Whether what staff asked for has come in since they asked. */
    public function resolved(Application $application): bool
    {
        $staffRequest = $application->staff_request;

        if (! is_array($staffRequest)) {
            return false;
        }

        $since = \Illuminate\Support\Carbon::parse($staffRequest['requested_at'] ?? now());

        if (($staffRequest['type'] ?? null) === 'document') {
            return ApplicationDocument::where('application_id', $application->id)
                ->where('status', 'accepted')
                ->whereHas('documentType', fn ($q) => $q->where('key', $staffRequest['document']))
                ->where('created_at', '>=', $since)
                ->exists();
        }

        $dataChanged = ApplicationData::where('application_id', $application->id)->where('updated_at', '>=', $since)->exists()
            || CustomerAttribute::where('customer_id', $application->customer_id)->where('updated_at', '>=', $since)->exists();

        if (($staffRequest['type'] ?? null) === 'reason') {
            return $dataChanged || ApplicationDocument::where('application_id', $application->id)
                ->where('status', 'accepted')->where('created_at', '>=', $since)->exists();
        }

        return $dataChanged;
    }

    /**
     * Sends the fix to the same request and back to where staff had it.
     *
     * @return array{submitted: true, resubmitted: true, reference: array}
     *
     * @throws SubmissionException NOT_READY while the requested thing is missing
     */
    public function resubmit(Application $application): array
    {
        $staffRequest = (array) $application->staff_request;

        if (! $this->resolved($application)) {
            throw new SubmissionException('NOT_READY', json_encode(['blockers' => [[
                'type' => 'staff_request', 'key' => $staffRequest['document'] ?? 'data', 'code' => 'PENDING', 'reason' => $staffRequest['reason'] ?? null,
            ]]], JSON_UNESCAPED_UNICODE));
        }

        $request = InstallmentRequest::find($application->installment_request_id);

        if ($request) {
            // APP-006: resubmitted from the chat - no AI call on this path either
            $attributes = $this->projector->attributes($application, $request->work_status ?: (string) $application->customerType?->legacy_work_status, aiAddressSplit: false);
            $type = $staffRequest['type'] ?? null;
            $dataColumns = array_filter($attributes, fn ($value, $column) => preg_match('/^(applicant|work|guarantor|free_work)_/', $column)
                && ! str_ends_with($column, '_image') && $value !== null && $value !== '', ARRAY_FILTER_USE_BOTH);
            $since = \Illuminate\Support\Carbon::parse($staffRequest['requested_at'] ?? now());
            $newDocumentColumns = $type === 'reason'
                ? ApplicationDocument::where('application_id', $application->id)->where('status', 'accepted')
                    ->where('created_at', '>=', $since)->with('documentType')->get()
                    ->flatMap(fn (ApplicationDocument $d) => $this->projector->documentColumns((string) $d->documentType?->key))
                    ->all()
                : [];

            $columns = match ($type) {
                'document' => array_intersect_key($attributes, array_flip($this->projector->documentColumns((string) $staffRequest['document']))),
                'reason' => array_intersect_key($attributes, array_flip($newDocumentColumns)) + $dataColumns,
                default => $dataColumns,
            };

            $what = match ($type) {
                'document' => $staffRequest['label'] ?? $staffRequest['document'],
                'reason' => 'المطلوب: '.($staffRequest['reason'] ?? ''),
                default => 'تصحيح البيانات',
            };

            $before = $request->getAttributes();

            // Owner 2026-12-07: «تعديل العميل ميرجعش الطلب جديد» - what he sent is saved and logged,
            // the status stays where staff left it until staff move it.
            $request->forceFill($columns + [
                'customer_action' => null,
            ])->saveQuietly();

            // Owner 2026-11-13: staff see exactly what he changed, not just "he sent it".
            $changed = \App\Domain\Requests\CustomerEditLog::record($request, $before, 'customer_chat', $application->customer);
            $request->forceFill(['notes' => trim((string) $request->notes."\n".'العميل بعت المطلوب ('.$what.') على الواتساب'
                .($changed ? ' - عدّل ('.count($changed).'): '.implode('، ', $changed) : '').' - '.now()->format('Y-m-d H:i'))])->saveQuietly();

            if ($type !== 'document') {
                \App\Jobs\SplitRequestAddresses::dispatch($request->id)->afterCommit();
            }
        }

        foreach (['collecting', 'submitted'] as $status) {
            if ($this->stateMachine->canTransition($application, $status)) {
                $this->stateMachine->transition($application, $status, 'resubmitted_after_staff_request', 'ai', [
                    'installment_request_id' => $application->installment_request_id,
                ]);
            }
        }

        $application->update(['staff_request' => null]);

        return ['submitted' => true, 'resubmitted' => true, 'reference' => ['installment_request_id' => $application->installment_request_id]];
    }

    /** The WhatsApp message for a status staff just set, or null for none. */
    public function message(InstallmentRequest $request, string $status, ?string $reason): ?string
    {
        // Staff sign-offs ("وشكرا") are for each other, not the customer.
        $reason = trim((string) preg_replace('/[\s.،,]*(و\s*)?شكر[اًا]?[\s.!]*$/u', '', trim((string) $reason)));
        // Live 2026-10-04: "عبد الرحمن جمال" was greeted "يا عبد" - a compound first name keeps its second word.
        $words = preg_split('/\s+/u', trim((string) $request->applicant_name), -1, PREG_SPLIT_NO_EMPTY);
        $name = isset($words[1]) && in_array($words[0], ['عبد', 'ابو', 'أبو', 'ام', 'أم'], true) ? $words[0].' '.$words[1] : ($words[0] ?? '');
        $name = $name !== '' ? $name : 'يا فندم';
        $to = $name === 'يا فندم' ? $name : "يا {$name}";
        $action = (string) $request->customer_action;
        // Owner 2026-12-17: «تيكت» / «لم يستدل عليه» / «حالة ائتمانية مرفوضة» are our names for a reject; he hears the reject
        $status = in_array($status, \App\Models\InstallmentRequest::REJECTED_STATUSES, true) ? 'rejected' : $status;
        $documentType = $action !== '' ? DocumentType::where('key', $action)->first() : null;

        $machine = trim((string) $request->machine?->name) ?: null;
        $on = $machine ? " على {$machine}" : '';

        // Dynamic Links: a data fix asked on a form request is done on the reopened form
        if ($status === 'paused' && $documentType === null && $action !== self::ACTION_BRANCH && $request->application_id
            && ($fix = \App\Models\FormLink::where('application_id', $request->application_id)->where('purpose', 'fix')
                ->whereIn('status', \App\Models\FormLink::OPEN_STATUSES)->latest('id')->first())) {
            return "{$to}، ".strtr((string) config('agent.form_links.fix_message'), [
                '{reason}' => $reason !== '' ? $reason : 'تصحيح في البيانات',
                '{url}' => $fix->url(),
            ]);
        }

        return match ($status) {
            'approved' => "ألف مبروك {$to} 🎉\nطلب التقسيط بتاعك رقم #{$request->id}{$on} اتوافق عليه.\n"
                .'شرّفنا في المعرض عشان تمضي العقد وتستلم مكنتك. لو محتاج عنوان المعرض قولي وأنا أبعتهولك.',
            'paused' => match (true) {
                $documentType !== null => "{$to}، طلبك رقم #{$request->id} واقف على حاجة بسيطة: "
                    .($reason !== '' ? $reason : $documentType->label.' مش واضحة').".\n"
                    ."ابعتلي {$documentType->label} تاني هنا، بصورة واضحة في نور كويس ومن غير انعكاس، وأنا أكمّل الطلب على طول.",
                $action === self::ACTION_DATA => "{$to}، طلبك رقم #{$request->id} محتاج تصحيح في البيانات"
                    .($reason !== '' ? ": {$reason}" : '').".\nابعتلي البيانات الصح هنا وأنا أعدّلها وأكمّل الطلب.",
                $action === self::ACTION_BRANCH => "{$to}، طلبك رقم #{$request->id} محتاج تشرّفنا في المعرض"
                    .($reason !== '' ? ": {$reason}" : '').".\nلو محتاج عنوان المعرض قولي.",
                $reason !== '' => "{$to}، طلبك رقم #{$request->id} واقف على حاجة ناقصة: {$reason}.\n"
                    .'ابعتلي المطلوب هنا وأنا أكمّل الطلب على طول، ولو مش فاهم المطلوب قولي وأنا أوضحلك.',
                default => "{$to}، طلبك رقم #{$request->id} متوقف مؤقتًا.\nلو عندك أي سؤال ابعتلي هنا.",
            },
            // Owner 2026-11-27: Aman stopped it on something - he hears what, and sends it here
            'paused_aman' => $reason !== ''
                ? "{$to}، طلبك رقم #{$request->id} واقف عند جهة التمويل على: {$reason}.\n"
                    .'ابعتلي المطلوب هنا وأنا أكمّل الطلب على طول، ولو مش فاهم المطلوب قولي وأنا أوضحلك.'
                : "{$to}، طلبك رقم #{$request->id} واقف مؤقتًا عند جهة التمويل.\nأول ما يتحرك هبلغك هنا، ولو عندك أي سؤال ابعتلي.",
            // Owner 2026-10-04: a credit (I-Score) refusal is final - no
            // next steps, no "let's find another way".
            'rejected' => self::isCreditRejection($reason)
                ? "للأسف {$to}، طلب التقسيط رقم #{$request->id} اترفض من جهة التمويل بسبب الاستعلام الائتماني (I-Score).\n"
                    .'ده قرار نهائي من جهة التمويل ومفيش خطوات تانية على الطلب ده.'
                : "للأسف {$to}، جهة التمويل ما وافقتش على طلب التقسيط رقم #{$request->id}"
                    .($reason !== '' ? ".\nالسبب: {$reason}" : '').".\nلو عندك أي سؤال أنا موجود معاك.",
            // Owner 2026-12-06: a request the showroom cancels is the end - he hears why, and that he
            // can't apply with us again (the bot sends him no new link: SendApplicationLinkTool).
            'canceled' => "{$to}، طلب التقسيط رقم #{$request->id} اتلغى"
                .($reason !== '' ? ".\nالسبب: {$reason}" : '').".\nوللأسف مش هينفع تقدّم طلب تقسيط تاني معانا.",
            'pending' => "{$to}، طلبك رقم #{$request->id}{$on} دخل مرحلة الاستعلام دلوقتي.\nأول ما يطلع الرد هبلغك هنا على طول.",
            'work_check' => "{$to}، طلبك رقم #{$request->id} في مرحلة الاستعلام عن الشغل دلوقتي.\nأول ما يطلع الرد هبلغك هنا على طول.",
            'delivered' => "مبروك عليك المكنة {$to} 🏍️\nربنا يجعلها فاتحة خير عليك، ولو احتجت أي حاجة أنا موجود.",
            default => null,
        };
    }

    /** "مرفوض قبل كدا ايسكور", "حاله ائتمانيه مرفوضه" - a credit-bureau refusal. */
    public static function isCreditRejection(?string $reason): bool
    {
        return (bool) preg_match('/(اي|أي|إي|ا)\s*-?\s*سكور|i\s*-?\s*score|ائتمان|إئتمان|ايتمان/iu', (string) $reason);
    }

    public function logDecision(InstallmentRequest $request, string $status, ?string $reason): void
    {
        if (! $request->application_id) {
            return;
        }

        ApplicationEvent::create([
            'application_id' => $request->application_id,
            'type' => 'staff_decision_notified',
            'from_status' => $request->application?->status,
            'to_status' => $request->application?->status,
            'actor' => 'staff',
            'data' => ['legacy_status' => $status, 'reason' => $reason, 'customer_action' => $request->customer_action],
        ]);
    }
}
