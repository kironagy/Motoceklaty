<?php

namespace App\Domain\Asfoora;

use App\Domain\Applications\RequirementService;
use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DocumentRules\DocumentRuleRegistry;
use App\Filament\Resources\DeliveryResource;
use App\Models\Application;
use App\Models\AsfooraDraft;
use App\Models\CustomerType;
use App\Models\DocumentType;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\MessageMedia;
use App\Models\Staff;
use App\Support\EgyptianNationalId;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Owner 2026-11-30: he files a request through «عصفورة» - he tells her the details and sends the
 * photos, she reads each photo with the bot's own document reader, says what is missing or wrong,
 * shows the whole request, and files it (as if he filed it from the requests page) only after he
 * confirms that summary in a later message.
 */
class RequestDraft
{
    public const DISK = 'public';

    /** the request columns she fills, and what she calls them */
    public const FIELDS = [
        'applicant_name' => 'اسم العميل',
        'applicant_phone' => 'رقم التليفون',
        'applicant_phone_2' => 'رقم تليفون تاني',
        'applicant_national_id' => 'الرقم القومي',
        'installment_type' => 'نظام التقسيط',
        'machine_id' => 'المكنة',
        'months' => 'عدد الشهور',
        'deposit' => 'المقدم',
        'machine_installment_price' => 'سعر المكنة بالتقسيط',
        'work_status' => 'الحالة الوظيفية',
        'applicant_building_number' => 'رقم العقار',
        'applicant_street' => 'اسم الشارع',
        'applicant_branch_street' => 'الشارع المتفرع منه',
        'applicant_governorate' => 'المحافظة',
        'applicant_area' => 'المنطقة',
        'applicant_landmark' => 'العلامة المميزة',
        'applicant_floor' => 'الدور',
        'applicant_apartment' => 'الشقة',
        'work_building_number' => 'رقم عقار الشغل',
        'work_street' => 'شارع الشغل',
        'work_branch_street' => 'الشارع المتفرع منه (الشغل)',
        'work_governorate' => 'محافظة الشغل',
        'work_area' => 'منطقة الشغل',
        'work_landmark' => 'علامة مميزة للشغل',
        'work_floor' => 'دور الشغل',
        'work_apartment' => 'شقة / مكتب الشغل',
        'free_work_name' => 'اسم جهة العمل / النشاط',
        'free_work_address' => 'عنوان مكان العمل',
        'guarantor_name' => 'اسم الضامن',
        'guarantor_phone' => 'تليفون الضامن',
        'guarantor_national_id' => 'الرقم القومي للضامن',
        'notes' => 'ملاحظات',
    ];

    /** photo slots: label, many files, the folder the requests page keeps them in */
    public const SLOTS = [
        'applicant_id_image' => ['البطاقة (وش)', false, 'installments/applicants'],
        'applicant_id_back_image' => ['البطاقة (ضهر)', false, 'installments/applicants'],
        'salary_slip_file' => ['مفردات المرتب', false, 'installments/salary_slips'],
        'pension_statement_file' => ['بيان المعاش', false, 'installments/pension'],
        'commercial_reg_file' => ['السجل التجاري', false, 'installments/business'],
        'tax_card_file' => ['البطاقة الضريبية', false, 'installments/business'],
        'place_video' => ['صور مكان النشاط', true, 'installments/business'],
        'free_income_proof_images' => ['إثبات الدخل الحر', true, 'installments/free_income_proofs'],
        'guarantor_id_image' => ['بطاقة الضامن (وش)', false, 'installments/guarantors'],
        'guarantor_id_back_image' => ['بطاقة الضامن (ضهر)', false, 'installments/guarantors'],
        'medical_card_image' => ['كارت الميديكال', false, 'installments/medical_cards'],
        'price_offer_image' => ['عرض السعر', false, 'installments/price_offers'],
    ];

    public const WORK = ['employee' => 'موظف', 'pension' => 'صاحب معاش', 'self_employed' => 'صاحب نشاط', 'no_income_proof' => 'دخل حر'];

    /** the bot's customer type whose documents the owner set, per work status of the requests page */
    private const CUSTOMER_TYPE = ['employee' => 'employee', 'pension' => 'pension', 'self_employed' => 'business_owner', 'no_income_proof' => 'self_employed'];

    /** a document the reader recognised -> its slot */
    private const TYPE_SLOT = [
        'national_id_front' => 'applicant_id_image',
        'national_id_back' => 'applicant_id_back_image',
        'salary_slip' => 'salary_slip_file',
        'pension_statement' => 'pension_statement_file',
        'tax_card' => 'tax_card_file',
        'business_place_photo' => 'place_video',
        'business_place_inside_photo' => 'place_video',
        'self_employed_income_proof' => 'free_income_proof_images',
        'delivery_app_earnings' => 'free_income_proof_images',
        'delivery_app_profile' => 'free_income_proof_images',
    ];

    private const ADDRESS = ['applicant_building_number', 'applicant_street', 'applicant_branch_street', 'applicant_governorate', 'applicant_area', 'applicant_landmark', 'applicant_floor', 'applicant_apartment'];

    private const WORK_ADDRESS = ['work_building_number', 'work_street', 'work_branch_street', 'work_governorate', 'work_area', 'work_landmark', 'work_floor', 'work_apartment'];

    private const ISSUES = [
        'UNREADABLE' => 'الصورة مش واضحة',
        'BLURRY_DOCUMENT' => 'الصورة مش واضحة كفاية',
        'MISSING_DATA' => 'مش باين كل البيانات في الصورة',
        'EXPIRED_DOCUMENT' => 'المستند قديم أو منتهي',
        'NATIONAL_ID_MISMATCH' => 'الرقم القومي اللي على البطاقة مش زي اللي في الطلب',
        'NOT_A_DOCUMENT' => 'مش عارفة أتعرف على المستند في الصورة',
        'READ_FAILED' => 'ما قدرتش أقرا الصورة',
    ];

    public static function current(int $chatId): ?AsfooraDraft
    {
        return AsfooraDraft::where('asfoora_chat_id', $chatId)->where('status', 'open')->latest('id')->first();
    }

    public static function open(int $chatId, ?int $staffId): AsfooraDraft
    {
        return self::current($chatId) ?? AsfooraDraft::create(['asfoora_chat_id' => $chatId, 'staff_id' => $staffId, 'data' => [], 'files' => []]);
    }

    /** Photos he sent in the chat: kept on the draft, read before she answers. */
    public static function addMedia(AsfooraDraft $draft, array $medias): void
    {
        $files = $draft->files ?? [];
        foreach ($medias as $media) {
            $files[] = ['media_id' => $media->id, 'name' => (string) $media->original_filename, 'read' => false, 'slot' => null];
        }
        $draft->update(['files' => $files, 'reviewed_hash' => null]);
    }

    /** Reads every photo not read yet, puts it in its place, and takes the name and number off the card. */
    public static function readPending(AsfooraDraft $draft): void
    {
        $files = $draft->files ?? [];
        $data = $draft->data ?? [];
        $ids = app(EgyptianNationalId::class);

        foreach ($files as $i => $file) {
            if ($file['read'] ?? false) {
                continue;
            }
            $media = MessageMedia::find($file['media_id']);
            $files[$i]['read'] = true;
            if (! $media || ! (str_starts_with((string) $media->mime, 'image/') || $media->mime === 'application/pdf')) {
                continue;
            }

            try {
                $reading = app(DocumentPipeline::class)->readForForm($media, null);
            } catch (\Throwable $e) {
                Log::warning('Asfoora draft read failed', ['media_id' => $media->id, 'error' => $e->getMessage()]);
                $reading = null;
            }
            if (! $reading) {
                $files[$i]['issues'] = ['READ_FAILED'];

                continue;
            }

            $files[$i]['type'] = $reading['type'];
            $files[$i]['legibility'] = $reading['legibility'];
            $files[$i]['fields'] = $reading['fields'];
            $files[$i]['issues'] = self::readingIssues($reading);

            $onCard = $ids->normalizeDigits((string) ($reading['fields']['national_id'] ?? ''));
            $slot = self::TYPE_SLOT[$reading['type']] ?? null;
            // a second card that is not the customer's is the guarantor's
            if (in_array($slot, ['applicant_id_image', 'applicant_id_back_image'], true)) {
                $customer = $ids->normalizeDigits((string) ($data['applicant_national_id'] ?? ''));
                $taken = collect($files)->contains(fn ($f, $k) => $k !== $i && ($f['slot'] ?? null) === $slot);
                if (($customer !== '' && strlen($onCard) === 14 && $onCard !== $customer) || $taken) {
                    $slot = $slot === 'applicant_id_image' ? 'guarantor_id_image' : 'guarantor_id_back_image';
                }
            }
            if ($slot && ! self::SLOTS[$slot][1]) {
                // one file there: the newer photo takes the place
                foreach ($files as $k => $other) {
                    if ($k !== $i && ($other['slot'] ?? null) === $slot) {
                        $files[$k]['slot'] = null;
                    }
                }
            }
            $files[$i]['slot'] = $slot;

            if ($slot === 'applicant_id_image') {
                if (blank($data['applicant_name'] ?? null) && filled($reading['fields']['full_name'] ?? null)) {
                    $data['applicant_name'] = trim((string) $reading['fields']['full_name']);
                }
                if (blank($data['applicant_national_id'] ?? null) && $ids->parse($onCard)['valid']) {
                    $data['applicant_national_id'] = $onCard;
                }
            }
            if ($slot === 'guarantor_id_image') {
                if (blank($data['guarantor_name'] ?? null) && filled($reading['fields']['full_name'] ?? null)) {
                    $data['guarantor_name'] = trim((string) $reading['fields']['full_name']);
                }
                if (blank($data['guarantor_national_id'] ?? null) && $ids->parse($onCard)['valid']) {
                    $data['guarantor_national_id'] = $onCard;
                }
            }
        }

        $draft->update(['files' => $files, 'data' => $data]);
    }

    /** the reader's verdict on one photo: legibility, the fields its type must show, its own rules (expiry ...) */
    private static function readingIssues(array $reading): array
    {
        if (! $reading['type']) {
            return ['NOT_A_DOCUMENT'];
        }
        if ($reading['legibility'] === 'unreadable') {
            return ['UNREADABLE'];
        }
        $type = DocumentType::where('key', $reading['type'])->first();
        if (! $type) {
            return [];
        }
        $issues = [];
        foreach ((array) ($type->extraction_fields ?? []) as $key) {
            if (blank($reading['fields'][$key] ?? null)) {
                $issues[] = 'MISSING_DATA';
                break;
            }
        }
        foreach ((array) ($type->validation_rules ?? []) as $rule) {
            if (($rule['rule_type'] ?? null) === 'matches_application_field') {
                continue;
            }
            $violation = app(DocumentRuleRegistry::class)->for($rule['rule_type'])?->evaluate($rule['params'] ?? [], $reading['fields'], new Application());
            if ($violation) {
                $issues[] = $violation['code'] ?? 'MISSING_DATA';
            }
        }
        if ($reading['legibility'] === 'poor' && $issues !== []) {
            return ['BLURRY_DOCUMENT'];
        }

        return array_values(array_unique($issues));
    }

    /**
     * What he told her: fields (column => value), photos moved or removed, the employee it is for.
     *
     * @return array{saved: array, errors: array}
     */
    public static function update(AsfooraDraft $draft, array $fields, array $files = [], ?string $staff = null): array
    {
        $data = $draft->data ?? [];
        $saved = [];
        $errors = [];
        $ids = app(EgyptianNationalId::class);

        foreach ($fields as $key => $value) {
            if (! isset(self::FIELDS[$key])) {
                $errors[$key] = 'خانة مش موجودة في الطلب';

                continue;
            }
            $value = is_string($value) ? trim($value) : $value;
            if ($value === null || $value === '') {
                unset($data[$key]);
                $saved[] = $key;

                continue;
            }

            [$clean, $error] = match (true) {
                in_array($key, ['applicant_phone', 'applicant_phone_2', 'guarantor_phone'], true) => (function () use ($value, $ids) {
                    $digits = $ids->normalizeDigits((string) $value);
                    $digits = preg_replace('/^(\+?20|0020)/', '0', $digits);

                    return preg_match('/^01[0125]\d{8}$/', $digits) ? [$digits, null] : [null, 'رقم التليفون لازم 11 رقم ويبدأ بـ 010 أو 011 أو 012 أو 015'];
                })(),
                in_array($key, ['applicant_national_id', 'guarantor_national_id'], true) => (function () use ($value, $ids) {
                    $digits = $ids->normalizeDigits((string) $value);

                    return $ids->parse($digits)['valid'] ? [$digits, null] : [null, 'الرقم القومي مش صحيح (لازم 14 رقم صح)'];
                })(),
                $key === 'machine_id' => self::machine($value),
                $key === 'installment_type' => self::system((string) $value),
                $key === 'work_status' => (function () use ($value) {
                    $code = array_key_exists($value, self::WORK) ? $value : array_search($value, self::WORK, true);

                    return $code ? [$code, null] : [null, 'الحالة الوظيفية: موظف أو صاحب معاش أو صاحب نشاط أو دخل حر'];
                })(),
                in_array($key, ['deposit', 'machine_installment_price'], true) => (function () use ($value) {
                    $money = DeliveryResource::moneyFromInput($value);

                    return $money !== null ? [$money, null] : [null, 'اكتب المبلغ بالأرقام'];
                })(),
                $key === 'months' => (function () use ($value, $ids) {
                    $months = (int) $ids->normalizeDigits((string) $value);

                    return $months > 0 ? [$months, null] : [null, 'عدد الشهور بالأرقام'];
                })(),
                default => [mb_substr((string) $value, 0, $key === 'notes' ? 2000 : 255), null],
            };

            if ($error) {
                $errors[$key] = $error;

                continue;
            }
            $data[$key] = $clean;
            $saved[] = $key;
        }

        // the months must be one of the system's plans
        if (filled($data['installment_type'] ?? null) && filled($data['months'] ?? null)) {
            $months = self::monthsOf((string) $data['installment_type']);
            if ($months && ! in_array((int) $data['months'], $months, true)) {
                $errors['months'] = 'المدد المتاحة في '.$data['installment_type'].': '.implode('، ', $months).' شهر';
                unset($data['months']);
            }
        }

        $list = $draft->files ?? [];
        foreach ($files as $move) {
            $index = collect($list)->search(fn ($f) => (int) $f['media_id'] === (int) ($move['media_id'] ?? 0));
            if ($index === false) {
                $errors['files'] = 'صورة مش موجودة في الطلب: '.($move['media_id'] ?? '');

                continue;
            }
            $slot = $move['slot'] ?? null;
            if ($slot === 'remove') {
                unset($list[$index]);

                continue;
            }
            if ($slot !== null && ! isset(self::SLOTS[$slot])) {
                $errors['files'] = 'مكان صورة مش موجود: '.$slot;

                continue;
            }
            if ($slot && ! self::SLOTS[$slot][1]) {
                foreach ($list as $k => $other) {
                    if ($k !== $index && ($other['slot'] ?? null) === $slot) {
                        $list[$k]['slot'] = null;
                    }
                }
            }
            $list[$index]['slot'] = $slot;
        }

        $attributes = ['data' => $data, 'files' => array_values($list), 'reviewed_hash' => null];
        if (filled($staff)) {
            $found = self::staff($staff);
            $found ? $attributes['staff_id'] = $found->id : $errors['staff'] = 'مش لاقية الموظف ده';
        }
        $draft->update($attributes);

        return ['saved' => $saved, 'errors' => $errors];
    }

    private static function machine(mixed $value): array
    {
        if (is_numeric($value) && ($m = Machine::find((int) $value))) {
            return [$m->id, null];
        }
        $matches = Machine::where('name', (string) $value)->get();
        if ($matches->isEmpty()) {
            $matches = Machine::where('name', 'like', '%'.$value.'%')->limit(8)->get();
        }
        if ($matches->count() === 1) {
            return [$matches->first()->id, null];
        }

        return [null, $matches->isEmpty() ? 'مش لاقية مكنة بالاسم ده' : 'فيه أكتر من مكنة: '.$matches->map(fn ($m) => "{$m->name} (#{$m->id})")->implode('، ')];
    }

    private static function system(string $value): array
    {
        $exact = InstallmentSystem::where('name', $value)->first();
        if ($exact) {
            return [$exact->name, null];
        }
        $matches = InstallmentSystem::where('is_active', true)->where('name', 'like', '%'.$value.'%')->get();
        if ($matches->count() === 1) {
            return [$matches->first()->name, null];
        }

        return [null, $matches->isEmpty() ? 'مش لاقية نظام تقسيط بالاسم ده' : 'قصدك أنهي نظام: '.$matches->pluck('name')->implode('، ')];
    }

    private static function monthsOf(string $system): array
    {
        $plans = InstallmentSystem::where('name', $system)->first()?->plans;
        $plans = is_string($plans) ? (json_decode($plans, true) ?: []) : (array) $plans;

        return collect($plans)->pluck('months')->filter()->map(fn ($m) => (int) $m)->unique()->sort()->values()->all();
    }

    private static function staff(string $staff): ?Staff
    {
        $staff = trim(ltrim(trim($staff), '#'));

        return ctype_digit($staff) ? Staff::find((int) $staff)
            : (Staff::where('name', $staff)->first() ?? (($m = Staff::where('name', 'like', '%'.$staff.'%')->orWhere('email', 'like', '%'.$staff.'%')->get())->count() === 1 ? $m->first() : null));
    }

    /** What is filled, what is missing, what looks wrong - and whether it can be filed. */
    public static function state(AsfooraDraft $draft, bool $presenting = true): array
    {
        $data = $draft->data ?? [];
        $files = $draft->files ?? [];
        $ids = app(EgyptianNationalId::class);
        $work = $data['work_status'] ?? null;
        $bySlot = collect($files)->filter(fn ($f) => filled($f['slot'] ?? null))->groupBy('slot');

        $required = ['installment_type', 'machine_id', 'months', 'deposit', 'applicant_name', 'applicant_phone', 'applicant_national_id', 'work_status', ...self::ADDRESS];
        if (in_array($work, ['employee', 'self_employed'], true)) {
            array_push($required, ...self::WORK_ADDRESS);
        }
        if ($work === 'no_income_proof') {
            $required[] = 'free_work_name';
        }
        $slots = ['applicant_id_image', 'applicant_id_back_image'];
        $docLabels = [];

        // the documents the owner set for this kind of customer (the bot asks for the same)
        $type = $work ? CustomerType::where('key', self::CUSTOMER_TYPE[$work])->first() : null;
        if ($type) {
            $needs = app(RequirementService::class)->requirementsFor($type, []);
            foreach ($needs['documents'] as $doc) {
                if (! $doc['required']) {
                    continue;
                }
                $slot = match ($doc['key']) {
                    'national_id_front' => 'applicant_id_image',
                    'national_id_back' => 'applicant_id_back_image',
                    'salary_slip' => 'salary_slip_file',
                    'pension_statement' => 'pension_statement_file',
                    'tax_card' => 'tax_card_file',
                    'business_place_photo', 'business_place_inside_photo' => 'place_video',
                    'self_employed_income_proof', 'delivery_app_earnings', 'delivery_app_profile' => 'free_income_proof_images',
                    default => null,
                };
                if ($slot) {
                    $slots[] = $slot;
                    $docLabels[$slot] ??= $doc['label'];
                }
            }
            foreach ($needs['fields'] as $field) {
                if ($field['required'] && isset(self::FIELDS[$field['key']])) {
                    $required[] = $field['key'];
                }
            }
        }
        if ($work === 'pension') {
            array_push($required, 'guarantor_name', 'guarantor_phone');
        }
        if (($data['installment_type'] ?? null) === 'عبد اللطيف جميل') {
            $slots[] = 'medical_card_image';
        }

        $missing = [];
        foreach (array_unique($required) as $key) {
            if (! array_key_exists($key, $data) || $data[$key] === '' || $data[$key] === null) {
                $missing[] = self::FIELDS[$key];
            }
        }
        foreach (array_unique($slots) as $slot) {
            if (! $bySlot->has($slot)) {
                $missing[] = 'صورة '.($docLabels[$slot] ?? self::SLOTS[$slot][0]);
            }
        }

        // warnings: they never stop the filing - he decides, like staff do on the requests page
        $warnings = [];
        $typed = $ids->normalizeDigits((string) ($data['applicant_national_id'] ?? ''));
        $listed = [];
        foreach ($files as $f) {
            $issues = (array) ($f['issues'] ?? []);
            $onCard = $ids->normalizeDigits((string) ($f['fields']['national_id'] ?? ''));
            if (($f['slot'] ?? null) === 'applicant_id_image' && strlen($onCard) === 14 && $typed !== '' && $onCard !== $typed) {
                $issues[] = 'NATIONAL_ID_MISMATCH';
            }
            $label = filled($f['slot'] ?? null) ? self::SLOTS[$f['slot']][0] : ($f['name'] ?: 'صورة');
            foreach (array_unique($issues) as $code) {
                $warnings[] = "{$label}: ".(self::ISSUES[$code] ?? $code);
            }
            $listed[] = [
                'media_id' => $f['media_id'],
                'name' => $f['name'] ?? '',
                'read_as' => $f['type'] ?? null,
                'place' => filled($f['slot'] ?? null) ? self::SLOTS[$f['slot']][0] : 'مش متحطة في مكان',
                'slot' => $f['slot'] ?? null,
                'clear' => $f['legibility'] ?? null,
                'read' => array_filter([
                    'الاسم' => $f['fields']['full_name'] ?? null,
                    'الرقم القومي' => $f['fields']['national_id'] ?? null,
                    'العنوان' => $f['fields']['address'] ?? null,
                    'تاريخ الانتهاء' => $f['fields']['expiry_date'] ?? null,
                ]),
            ];
        }

        $machine = filled($data['machine_id'] ?? null) ? Machine::find($data['machine_id']) : null;
        $price = $data['machine_installment_price'] ?? $machine?->installment_price;
        if ($machine && filled($data['machine_installment_price'] ?? null) && (float) $data['machine_installment_price'] < (float) $machine->installment_price) {
            $warnings[] = "السعر أقل من السعر الأساسي للمكنة ({$machine->installment_price} ج.م)";
        }

        // the same customer already applied: this one blocks, like on the requests page
        $blockers = [];
        if ($typed !== '' || filled($data['applicant_phone'] ?? null)) {
            $dup = app(\App\Domain\Requests\RequestDuplicateGuard::class)->find($data);
            if ($dup) {
                $blockers[] = "العميل مقدم قبل كده: طلب #{$dup->id} (".(DeliveryResource::STATUS_LABELS[$dup->status] ?? $dup->status).')';
            } elseif ($bot = DeliveryResource::botRequestFor($typed ?: null)) {
                $blockers[] = "العميل مقدم قبل كده في طلبات البوت: طلب #{$bot->id}";
            }
        }

        $summary = [];
        foreach (self::FIELDS as $key => $label) {
            if (! array_key_exists($key, $data) || $data[$key] === '' || $data[$key] === null) {
                continue;
            }
            $summary[$label] = match ($key) {
                'machine_id' => $machine?->name ?? $data[$key],
                'work_status' => self::WORK[$data[$key]] ?? $data[$key],
                default => $data[$key],
            };
        }
        if ($price && ! isset($summary['سعر المكنة بالتقسيط'])) {
            $summary['سعر المكنة بالتقسيط'] = $price;
        }
        $owner = Staff::find($draft->staff_id);
        $summary['هيترفع على اسم'] = $owner?->name;

        $complete = $missing === [] && $blockers === [];
        $hash = self::hash($draft);
        if ($complete && $presenting) {
            $draft->update(['reviewed_hash' => $hash, 'reviewed_message_id' => AsfooraTools::$answerId]);
        }

        return [
            'draft' => $draft->id,
            'summary' => $summary,
            'photos' => $listed,
            'missing' => $missing,
            'warnings' => $warnings,
            'blockers' => $blockers,
            'complete' => $complete,
        ];
    }

    private static function hash(AsfooraDraft $draft): string
    {
        $data = $draft->data ?? [];
        ksort($data);
        $slots = collect($draft->files ?? [])->map(fn ($f) => [$f['media_id'], $f['slot'] ?? null])->sortBy(0)->values()->all();

        return hash('sha256', json_encode([$data, $slots, $draft->staff_id]));
    }

    /**
     * Files it as an installment request - only what he saw in the summary, confirmed in a later message.
     *
     * @return array{ok: bool, request_id?: int, error?: string}
     */
    public static function submit(AsfooraDraft $draft, Staff $actor): array
    {
        if ($draft->status !== 'open') {
            return ['ok' => false, 'error' => 'الطلب ده اترفع قبل كده: #'.$draft->installment_request_id];
        }
        $state = self::state($draft, false);
        if (! $state['complete']) {
            return ['ok' => false, 'error' => 'الطلب لسه مش كامل', 'missing' => $state['missing'], 'blockers' => $state['blockers']];
        }
        if ($draft->reviewed_hash !== self::hash($draft) || ! $draft->reviewed_message_id
            || (AsfooraTools::$answerId && $draft->reviewed_message_id >= AsfooraTools::$answerId)) {
            return ['ok' => false, 'error' => 'لازم تعرضي عليه ملخص الطلب بآخر تعديلاته (request_draft) ويأكد في رسالة بعدها'];
        }

        $data = $draft->data ?? [];
        $machine = Machine::find($data['machine_id']);
        $columns = $data;
        $columns['machine_installment_price'] = $data['machine_installment_price'] ?? $machine?->installment_price;
        $columns['deposit'] = $data['deposit'] ?? '0';
        $columns['request_type'] = 'normal';
        $columns['notes'] = trim(($data['notes'] ?? '')."\n".'اترفع من عصفورة');

        $copied = [];
        foreach (collect($draft->files ?? [])->filter(fn ($f) => filled($f['slot'] ?? null))->groupBy('slot') as $slot => $group) {
            $paths = [];
            foreach ($group as $f) {
                $media = MessageMedia::find($f['media_id']);
                if (! $media || ! Storage::disk($media->disk)->exists($media->path)) {
                    continue;
                }
                $target = self::SLOTS[$slot][2].'/'.\Illuminate\Support\Str::random(32).'.'.(pathinfo($media->path, PATHINFO_EXTENSION) ?: 'jpg');
                Storage::disk(self::DISK)->put($target, Storage::disk($media->disk)->get($media->path));
                $paths[] = $target;
                $copied[] = $target;
            }
            if ($paths !== []) {
                $columns[$slot] = self::SLOTS[$slot][1] ? $paths : $paths[0];
            }
        }

        $address = DeliveryResource::buildFullAddressFromData($columns);
        if ($address !== '') {
            $columns['applicant_address'] = $address;
        }
        $workAddress = DeliveryResource::buildWorkAddressFromData($columns);
        if ($workAddress !== '') {
            $columns['work_address'] = $workAddress;
        }

        try {
            $request = InstallmentRequest::viaAsfoora(fn () => InstallmentRequest::create($columns));
        } catch (\Illuminate\Validation\ValidationException $e) {
            Storage::disk(self::DISK)->delete($copied);

            return ['ok' => false, 'error' => collect($e->errors())->flatten()->first() ?? 'الطلب ما اترفعش'];
        }

        // for another employee: moved to him right away (the log shows who filed and who got it)
        if ($draft->staff_id && (int) $request->staff_id !== (int) $draft->staff_id) {
            InstallmentRequest::viaAsfoora(fn () => $request->forceFill(['staff_id' => $draft->staff_id])->save());
        }

        $draft->update(['status' => 'submitted', 'installment_request_id' => $request->id]);

        return ['ok' => true, 'request_id' => $request->id, 'staff' => Staff::find($request->fresh()->staff_id)?->name, 'url' => DeliveryResource::getUrl('edit', ['record' => $request->id])];
    }
}
