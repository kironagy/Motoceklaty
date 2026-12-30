<?php

namespace App\Models;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
class InstallmentRequest extends Model
{


 use LogsActivity;
  use SoftDeletes;

    /**
     * Owner 2026-12-11: a reject or cancel from the dashboard tells the customer only when staff turn
     * «ابعت رسالة للعميل» on. Not a column - set before the save; null means the old way (he hears it).
     */
    public ?bool $notifyCustomer = null;


    /** Owner 2026-11-28: set while «عصفورة» acts for him, so the request's log says so */
    public static ?string $via = null;

    public function tapActivity(\Spatie\Activitylog\Contracts\Activity $activity, string $eventName): void
    {
        if (static::$via) {
            $activity->properties = collect($activity->properties)->put('via', static::$via);
        }
    }

    /** runs $work with every change logged as made through «عصفورة» */
    public static function viaAsfoora(callable $work): mixed
    {
        $before = static::$via;
        static::$via = 'asfoora';
        try {
            return $work();
        } finally {
            static::$via = $before;
        }
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            // Owner 2026-11-29: a staff edit of any request field shows in «سجل تعديلات الطلب», not only
            // these few (an employee fixed a paused request's address / ID photos and it left no trace).
            ->logOnly(array_values(array_unique(array_merge([
                'status',
                'checks_report',
                'customer_action',
                'aman_ref',
                'staff_id',
                'installment_type',
                'machine_id',
                'machine_installment_price',
                'deposit',
                'applicant_name',
                'applicant_phone',
                'notes',
            ], array_keys(\App\Domain\Requests\CustomerEditLog::LABELS)))))
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('installment_request');
    }
 
 
 
 
  protected $fillable = [
    'bot_hold_at',
    'application_id',
    'form_link_id',
    'request_type',

    // 🔹 بيانات المكنة والنظام
    'machine_id',
    'whatsapp_conversation_id',
    'installment_type',
    'months',
    'machine_installment_price',
    'deposit',

    // 🔹 بيانات العميل
    'applicant_name',
    'employee_editable',
    'applicant_phone',
    'applicant_phone_2',
    'applicant_address',
    'applicant_national_id',
    'applicant_id_image',
    'applicant_id_back_image',
    'applicant_birthdate',
    'applicant_age_ok',
    'medical_card_image',
    'selfie_image',
    'price_offer_image',
    'notes',

    // 🔹 العنوان السكني
    'applicant_building_number',
    'applicant_street',
    'applicant_branch_street',
    'applicant_governorate',
    'applicant_area',
    'applicant_landmark',
    'applicant_floor',
    'applicant_apartment',

    // 🔹 بيانات الضامن
    'guarantor_name',
    'guarantor_national_id',
    'guarantor_id_image',
    'guarantor_id_back_image',
    'guarantor_birthdate',
    'guarantor_age_ok',
    'guarantor_phone',
    'guarantors',

    // 🔹 الحالة الوظيفية
    'work_status',

    // 🔹 عنوان العمل
    'work_address',
    'work_building_number',
    'work_street',
    'work_branch_street',
    'work_governorate',
    'work_area',
    'work_landmark',
    'work_floor',
    'work_apartment',

    // 🔹 دخل حر
    'free_work_name',
    'free_work_address',
    'free_income_proof_images',

    // 🔹 موظف
    'salary_amount',
    'salary_issue_date',
    'salary_slip_file',
    'account_statement_files',

    // 🔹 معاش
    'pension_amount',
    'pension_statement_file',

    'utility_receipt_file',

    // 🔹 صاحب نشاط
    'commercial_reg_file',
    'commercial_reg_expiry',
    'tax_card_file',
    'tax_card_expiry',
    'place_video',

    // 🔹 التحويلات
    'pending_staff_id',
    'transfer_requested_by',
    'transfer_requested_at',

    // 🔹 الحالة والتحقق
    'status',
    'checks_report',
    'customer_action',
    'aman_ref',

    // 🔹 الموظف المسؤول
    'staff_id',
];

    protected $casts = [
        'applicant_age_ok'    => 'boolean',
            'request_type' => 'string',

        'guarantor_age_ok'    => 'boolean',
        'salary_issue_date'   => 'date',
        'applicant_birthdate' => 'date',
        'guarantor_birthdate' => 'date',
        'checks_report'       => 'array',
        'free_income_proof_images' => 'array',
        'account_statement_files' => 'array',
        'notes'       => 'string',
        'status_updated_at' => 'datetime', 
        'transfer_requested_at' => 'datetime',
        'guarantors' => 'array',
        'place_video' => 'array',
        'status_updated_at' => 'datetime',
        'status_updated_by' => 'integer',
        'bot_hold_at' => 'datetime',

    ];

    public function machine()
    {
        return $this->belongsTo(Machine::class);
    }

    public function whatsappConversation()
    {
        return $this->belongsTo(WhatsappConversation::class);
    }

    /** T14: the Application this legacy request was projected from, if any. */
    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    /** Owner 2026-12-30: «متفتحش» on the list - this many days with no action on the request. */
    public const UNTOUCHED_DAYS = 3;

    /**
     * Loads `has_recent_action` with the list (one query, not one per row). The system's own move to a
     * parking account (no causer, only staff_id changed) is not an action.
     */
    public function scopeWithRecentAction($query)
    {
        return $query->withExists(['activities as has_recent_action' => fn ($q) => $q
            ->where('activity_log.created_at', '>', now()->subDays(static::UNTOUCHED_DAYS))
            ->where(fn ($q) => $q->whereNotNull('activity_log.causer_id')
                ->orWhereNull('activity_log.properties->attributes->staff_id')
                ->orWhereRaw("JSON_LENGTH(activity_log.properties, '$.attributes') > 1"))]);
    }

    /** Nobody did anything on it for UNTOUCHED_DAYS, whatever its status. Needs scopeWithRecentAction. */
    public function isUntouched(): bool
    {
        if ($this->trashed() || $this->has_recent_action) {
            return false;
        }

        // the dates cover what is saved without a log entry (a transfer waiting for the owner's OK...)
        $last = collect([$this->created_at, $this->status_updated_at, $this->transfer_requested_at, $this->transfer_rejected_at])
            ->filter()->map(fn ($at) => \Illuminate\Support\Carbon::parse($at))->max();

        return $last !== null && $last->lte(now()->subDays(static::UNTOUCHED_DAYS));
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
    public function scopeNormal($query)
{
    return $query->where('request_type', 'normal');
}

public function scopeFake($query)
{
    return $query->where('request_type', 'fake');
}

/**
 * The requests this staff member may see (the requests table and the Aman uploader extension).
 * A company (Aman) employee: only their companies' requests, never fake ones; an admin: all;
 * anyone else: the requests assigned to them.
 */
public function scopeVisibleTo($query, Staff $user)
{
    if ($user->isAmaanRestricted()) {
        $companyNames = $user->installmentSystems()->pluck('installment_systems.name')->toArray();

        // موظف شركة بدون شركات محددة = ممنوع يشوف طلبات
        if (empty($companyNames)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('installment_type', $companyNames)->where('request_type', '!=', 'fake');
    }

    if (($user->is_admin ?? false) || ($user->is_super_admin ?? false)) {
        return $query;
    }

    return $query->where('staff_id', $user->id);
}
/** Serialize request creation so two staff cannot submit the same identity concurrently. */
protected function performInsert(\Illuminate\Database\Eloquent\Builder $query)
{
    return app(\App\Domain\Requests\RequestDuplicateGuard::class)->withCreationLock(function () use ($query) {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($query) {
            if (app(\App\Domain\Requests\RequestDuplicateGuard::class)->find($this->getAttributes(), null, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['applicant_national_id'=>'العميل مقدم عندنا قبل كده بالفعل. راجع الطلب الموجود بدل إنشاء طلب جديد.']);
            }
            return parent::performInsert($query);
        });
    });
}

protected static function booted()
{
    static::creating(function ($model) {
        // Every request starts as "طلب جديد"; "انتظار" (new) stays only on old rows.
        if (blank($model->status) || $model->status === 'new') {
            $model->status = 'new_request';
        }

        if (auth('staff')->check()) {
            $model->staff_id = auth('staff')->id();
        } elseif (auth('filament')->check()) {
            $model->staff_id = auth('filament')->id();
        }

        // Owner 2026-11-28: «طلبات البوت بتاعت الحاوي بس تترفع طلب جديد» - the owner's own bot
        // requests skip the first «متوقف»
        if ($model->bot_hold_at && $model->staff_id && Staff::whereKey($model->staff_id)->where('is_hitler', true)->exists()) {
            $model->status = 'new_request';
            $model->bot_hold_at = null;
        }
    });

    // SMS to the customer: his request is under review.
    static::created(fn ($model) => \App\Jobs\SendNewRequestSms::dispatch($model->id)->afterCommit());

    static::updating(function ($model) {
        // Amaan Giza and Amaan Cairo are different companies: a request never moves between them, either way.
        if ($model->isDirty('installment_type')
            && static::isAmaanCrossMove($model->getOriginal('installment_type'), $model->installment_type)) {
            $model->installment_type = $model->getOriginal('installment_type');
        }

        // طلبات هتلر محدش يسحبها غير هتلر
        if ($model->isDirty('staff_id') && ! $model->canBeReassignedBy(static::currentActor())) {
            $model->staff_id = $model->getOriginal('staff_id');
            $model->pending_staff_id = $model->getOriginal('pending_staff_id');
        }

        // Owner 2026-11-19: when it changed hands - the parking job counts its 48 h from here too.
        if ($model->isDirty('staff_id')) {
            $model->staff_assigned_at = now();
        }

        // Owner 2026-11-26: a bot request's first «متوقف» ends with any status change, or when staff
        // write a reason (or what the customer must send) on it - that is a real pause (see the observer).
        if ($model->isBotIntakeHold() && ($model->isDirty('status')
            || filled($model->checks_report) && $model->isDirty('checks_report')
            || filled($model->customer_action) && $model->isDirty('customer_action'))) {
            $model->bot_hold_at = null;
        }

        // Owner 2026-12-17: «تيكت» - a reject because he has a rejected request before goes there,
        // whoever rejects it (staff, the Aman extension, the Aman sheet) and whenever the reason is written.
        // Owner 2026-12-17: «لم يستدل عليه» (not found / non-resident) and «حالة ائتمانية مرفوضة» the same way.
        if ($model->status === 'rejected'
            && ($model->isDirty('status') || $model->isDirty('checks_report') || $model->isDirty('aman_check_text'))) {
            $model->status = static::rejectionStatus(static::reasonText($model->checks_report).' '.$model->aman_check_text);
        }

        // لو الحالة اتغيرت فقط
        if ($model->isDirty('status')) {
            $model->status_updated_at = now();

            if (auth('staff')->check()) {
                $model->status_updated_by = auth('staff')->id();
            } elseif (auth('filament')->check()) {
                $model->status_updated_by = auth('filament')->id();
            }

            // Owner 2026-11-19: a status with 0 hours in PARKING_ACCOUNTS goes straight to its account,
            // whoever held it (owner accounts too). Rejected waits 48 h since 2026-12-11.
            if ((static::PARKING_ACCOUNTS[$model->status][1] ?? null) === 0
                && ($parkId = static::parkingStaffId($model->status))
                && (int) $model->staff_id !== $parkId) {
                $model->staff_id = $parkId;
                $model->pending_staff_id = null;
                $model->transfer_requested_by = null;
                $model->transfer_requested_at = null;
            }
        }
    });
}

/**
 * Owner 2026-12-17: «العميل لديه طلب مرفوض من قبل» → «تيكت». Aman writes «لدية طلب مرفوض من قبل», the
 * extension «عنده طلب مرفوض قبل كده», Aman's inquiry «مرفوض بناء على الطلب السابق». Not «الطلب مرفوض
 * من قبل ايسكور»: there «من قبل» is «by» (live request 6203).
 */
public static function isPriorRejectionReason(?string $reason): bool
{
    $text = preg_replace(['/[أإآ]/u', '/ة/u', '/ى/u'], ['ا', 'ه', 'ي'], (string) $reason);

    return (bool) preg_match('/طلب\s+مرفوض\s+(من\s+)?قبل(?!\s*(ال)?\s*(اي|ا)?\s*-?\s*سكور|\s*i\s*-?\s*score)|مرفوض\s+بناء\s+علي\s+الطلب\s+السابق/iu', $text);
}

/** Owner 2026-12-17: every reject status - «رفض», «تيكت», «لم يستدل عليه», «حالة ائتمانية مرفوضة». */
// Owner 2026-12-17 (later): «مرفوض اي سكور» and «مرفوض جنائي» too.
public const REJECTED_STATUSES = ['rejected', 'ticket', 'not_found', 'credit_rejected', 'iscore_rejected', 'criminal_rejected'];

/**
 * The reject status a reason belongs to, first match wins: «تيكت», «مرفوض جنائي», «لم يستدل عليه»,
 * «مرفوض اي سكور» (Aman's «Rejected I-Score حالة ائتمانية مرفوضة» is I-Score), «حالة ائتمانية مرفوضة», else «رفض».
 */
public static function rejectionStatus(?string $reason): string
{
    return match (true) {
        static::isPriorRejectionReason($reason) => 'ticket',
        static::isCriminalReason($reason) => 'criminal_rejected',
        static::isNotFoundReason($reason) => 'not_found',
        static::isIScoreReason($reason) => 'iscore_rejected',
        static::isCreditRejectedReason($reason) => 'credit_rejected',
        default => 'rejected',
    };
}

/**
 * «ايسكور», «اي سكور», «آيسكور», «اي اسكور», «I-Score», «IScoreAutomationModel», «CheckIscore».
 * Owner 2026-12-17: «حول الغير منتظم ده اي سكور» - irregular payment too: «غير منتظم في السداد», Aman's
 * «Non -regular Payment», «Delay Dues», «Written_Off», «متعثر». Not an irregular job or income.
 */
public static function isIScoreReason(?string $reason): bool
{
    $text = preg_replace(['/[أإآ]/u', '/ة/u', '/ى/u'], ['ا', 'ه', 'ي'], (string) $reason);

    return (bool) preg_match('/سكور|i\s*-?\s*score|non\s*-?\s*regular|(?<!دخل |دخله |شغل |شغله |عمل |عمله )غير\s+منتظم|delay\s+dues|written\s*_?\s*off|متعثر/iu', $text);
}

/** «جنائي», «رفض جنائي», «Criminal». */
public static function isCriminalReason(?string $reason): bool
{
    $text = preg_replace(['/[أإآ]/u', '/ة/u', '/ى/u'], ['ا', 'ه', 'ي'], (string) $reason);

    return (bool) preg_match('/جنا(ئ|ي|ء)?ي|criminal/iu', $text);
}

/** «لم يستدل على العميل» / «لم يستدل علية», «غير مقيم», Aman's «Non-resident». */
public static function isNotFoundReason(?string $reason): bool
{
    $text = preg_replace(['/[أإآ]/u', '/ة/u', '/ى/u'], ['ا', 'ه', 'ي'], (string) $reason);

    return (bool) preg_match('/لم\s+يستدل|غير\s+مقيم|non\s*-?\s*resident/iu', $text);
}

/** «حالة ائتمانية مرفوضة» with Aman's spellings (حاله اتمانيه، حاة ائتماننيه...), «دراسة ائتمانية مرفوضة». */
public static function isCreditRejectedReason(?string $reason): bool
{
    $text = preg_replace(['/[أإآ]/u', '/ة/u', '/ى/u'], ['ا', 'ه', 'ي'], (string) $reason);

    return (bool) preg_match('/(حا(ل)?ه|دراسه)\s+\S*تمان\S*\s+مرفوض/u', $text);
}

/** checks_report is a list of reasons (or old plain text, or a JSON string of it). */
public static function reasonText(mixed $checksReport): string
{
    if (is_string($checksReport) && ! is_null($decoded = json_decode($checksReport, true)) && (is_array($decoded) || is_string($decoded))) {
        $checksReport = $decoded;
    }

    return is_array($checksReport)
        ? implode("\n", array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $checksReport)))
        : (string) $checksReport;
}

public const AMAAN_GIZA = 'امان - الجيزة';
public const AMAAN_CAIRO = 'امان - القاهرة';

/** Giza -> Cairo or Cairo -> Giza: two companies, a request stays where it was filed. */
public static function isAmaanCrossMove(?string $from, ?string $to): bool
{
    $pair = [self::AMAAN_GIZA, self::AMAAN_CAIRO];

    return $from !== $to && in_array($from, $pair, true) && in_array($to, $pair, true);
}

/** Any Aman company («امان - الجيزة», «امان - القاهرة», old «امان»). */
public static function isAmaanType(?string $type): bool
{
    return str_starts_with(str_replace(['أ', 'إ', 'آ'], 'ا', trim((string) $type)), 'امان');
}

/**
 * Owner 2026-12-30: moving an Aman request to «تحت الاستعلام» needs «رقم طلب أمان». A request already
 * there without one (from before) saves as it is; a number once written cannot be emptied.
 */
public static function needsAmanRef(?self $record, ?string $toStatus, ?string $type): bool
{
    return $toStatus === 'pending' && static::isAmaanType($type)
        && ($record?->status !== 'pending' || filled($record?->aman_ref));
}

public static function currentActor(): ?Staff
{
    $user = auth('filament')->user() ?? auth('staff')->user();

    return $user instanceof Staff ? $user : null;
}

public function isOwnedByHitler(): bool
{
    $ownerId = $this->getOriginal('staff_id') ?? $this->staff_id;

    return $ownerId !== null
        && Staff::whereKey($ownerId)->where('is_hitler', true)->exists();
}

/**
 * Owner 2026-11-19: parking accounts per status, instead of everything going to El Hawi.
 * status => [account email, hours in that status before the move]. 0 = moved at once.
 */
public const PARKING_ACCOUNTS = [
    'paused' => ['hold@motogate.com', 48],
    'paused_aman' => ['hold-aman@motogate.com', 48],
    // Owner 2026-12-11: «الطلبات المرفوضه تتسحب لطلب مرفوض بعد ٤٨ ساعه مش ف لحظتها»
    'rejected' => ['reject@motogate.com', 48],
    // Owner 2026-12-17: «لم يستدل عليه» and «حالة ائتمانية مرفوضة» are rejects - same account, same 48 h
    'not_found' => ['reject@motogate.com', 48],
    'credit_rejected' => ['reject@motogate.com', 48],
    'iscore_rejected' => ['reject@motogate.com', 48],
    'criminal_rejected' => ['reject@motogate.com', 48],
    'approved' => ['accept@motogate.com', 48],
];

/**
 * Owner 2026-11-26: a new bot request starts «متوقف» (bot_hold_at) until an employee checks it.
 * Any employee may make it «طلب جديد»; the parking job leaves it and the customer hears
 * «وصل وفي انتظار المراجعة».
 */
public function isBotIntakeHold(): bool
{
    return $this->getOriginal('status', $this->status) === 'paused'
        && $this->getOriginal('bot_hold_at', $this->bot_hold_at) !== null;
}

public static function parkingStaffId(string $status): ?int
{
    $email = self::PARKING_ACCOUNTS[$status][0] ?? null;

    return $email ? Staff::where('email', $email)->value('id') : null;
}

/** Owner 2026-11-28: held by a parking account (متوقف / متوقف امان / مرفوض / موافقه) */
public function isParked(): bool
{
    $ownerId = $this->getOriginal('staff_id') ?? $this->staff_id;
    $parking = Staff::whereIn('email', array_column(self::PARKING_ACCOUNTS, 0))->pluck('id')->all();

    return $ownerId !== null && in_array((int) $ownerId, $parking, true);
}

public function canBeReassignedBy(?Staff $actor): bool
{
    // Owner 2026-11-28: «مش عايز أي حد يسحب من الطلبات المركونة غير هتلر» - parked requests too
    return ! ($this->isOwnedByHitler() || $this->isParked()) || (bool) $actor?->is_hitler
        // the system parking a request (owner 2026-11-19: from anyone, owner accounts too)
        || ($actor === null && $this->isParkingMove());
}

private function isParkingMove(): bool
{
    $parking = Staff::whereIn('email', array_column(self::PARKING_ACCOUNTS, 0))->pluck('id')->all();
    return in_array((int) $this->staff_id, $parking, true);
}

public function pendingStaff()
{
    return $this->belongsTo(Staff::class, 'pending_staff_id');
}

public function transferRequester()
{
    return $this->belongsTo(Staff::class, 'transfer_requested_by');
}
    public function statusUpdater()
{
    return $this->belongsTo(\App\Models\Staff::class, 'status_updated_by');
}
public function deletedBy()
{
    return $this->belongsTo(Staff::class, 'deleted_by');
}

}
