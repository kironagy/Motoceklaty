<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DeliveryResource\Pages;
use Filament\Forms\Get;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use Carbon\Carbon;
use App\Services\PushNotificationService;
use App\Models\Machine;
use App\Models\Brand;
use App\Models\Staff;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

use Filament\Notifications\Notification;
class DeliveryResource extends Resource
{
    use \App\Filament\Concerns\RoleGatedResource;
    protected static ?string $model = InstallmentRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-identification';
    protected static ?int $navigationSort = 3;
    protected static ?string $navigationGroup = 'الطلبات والعملاء';
    protected static ?string $pluralLabel = 'تسليم الطلبات';
    protected static ?string $navigationLabel = 'تسليم الطلبات';


    protected static function isLocked(?InstallmentRequest $record): bool
    {
        // Owner 2026-12-10: the 48-hour lock on paused requests is gone - an employee a paused request
        // was moved to edits it without going back to the team leader.
        return false;
    }
    protected static function isSuperAdmin(): bool
    {
        $user = Auth::user();
        // عدّلها حسب عندك: is_super_admin أو role أو أي نظام صلاحيات
        return (bool) ($user->is_super_admin ?? false);
    }

    protected static function isAdminOrSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user && (
            $user->is_admin ||
            $user->is_super_admin ||
            in_array($user->role ?? null, ['admin', 'super_admin'])
        );
    }
    public static function canEdit($record): bool
    {
        // A role can close this action; when it opens it, the 48-hour lock below still applies.
        if (static::roleAllows('update') === false) {
            return false;
        }

        if (static::isAdminOrSuperAdmin()) {
            return true;
        }

        return !static::isLocked($record);
    }
public static function canDelete($record): bool
{
        // A role can close this action; when it opens it, the 48-hour lock below still applies.
        if (static::roleAllows('delete') === false) {
            return false;
        }

    $user = Auth::user();

    if ($user?->is_hitler) {
        return true;
    }

    if (static::isSuperAdmin()) {
        return true;
    }

    return !static::isLocked($record);
}
/**
 * A bot request (from the WhatsApp bot) already filed with this national id. Such a customer can't be
 * filed again as a normal or fake request - the bot request is followed instead.
 */
public static function botRequestFor(?string $nationalId, ?int $ignoreId = null): ?InstallmentRequest
{
    $nationalId = self::normalizeNationalId($nationalId);

    if (blank($nationalId)) {
        return null;
    }

    return InstallmentRequest::query()
        ->where('applicant_national_id', $nationalId)
        ->where('request_type', 'bot')
        ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
        ->latest('id')
        ->first();
}

public static function botRequestMessage(InstallmentRequest $botRequest): string
{
    return "العميل ده مقدم قبل كده في طلبات البوت بالرقم القومي ده برقم طلب #{$botRequest->id}، ومينفعش يتقدمله في الطلبات الأساسية أو الفيك.";
}

/** Form rule for the national id of a normal / fake request: rejected when a bot request has it. */
protected static function notInBotRequestsRule(): \Closure
{
    return function (?\Illuminate\Database\Eloquent\Model $record, \Filament\Forms\Get $get) {
        return function (string $attribute, $value, \Closure $fail) use ($record, $get) {
            if (($get('request_type') ?: $record?->request_type) === 'bot') {
                return;
            }

            if ($record && (string) $record->applicant_national_id === (string) self::normalizeNationalId($value)) {
                return;
            }

            if ($botRequest = self::botRequestFor($value, $record?->getKey())) {
                $fail(self::botRequestMessage($botRequest));
            }
        };
    };
}

/** A company (Aman) employee: sees only his companies' requests, and never the fake ones. */
public static function isCompanyEmployee(): bool
{
    return (bool) Auth::user()?->isAmaanRestricted();
}

public static function isHitler(): bool
{
    return (bool) (Auth::user()?->is_hitler ?? false);
}

    /** Staff names; two accounts with one name (old "متوقف" and hold@) show their email too. */
    public static function staffFilterOptions(): array
    {
        $staff = Staff::query()->get(['id', 'name', 'email']);
        $dupes = $staff->groupBy(fn ($s) => trim((string) $s->name))->filter(fn ($g) => $g->count() > 1)->keys()->all();

        return $staff->mapWithKeys(fn ($s) => [
            $s->id => in_array(trim((string) $s->name), $dupes, true) ? trim($s->name).' ('.$s->email.')' : $s->name,
        ])->all();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if (!$user) {
            return $query->whereRaw('1 = 0');
        }

        // موظف شركة (أمان): شركاته بس حتى لو سوبر أدمن (owner 2026-11-16) - InstallmentRequest::scopeVisibleTo
        return $query->visibleTo($user);
    }
    // ✅ تحميل بيانات النظام تلقائيًا عند التعديل
    protected static function loadSystemData($state, callable $set, ?callable $get = null, $record = null): void
    {
        $system = InstallmentSystem::where('name', $state)->first();
        // owner 2026-11-20: a live interest offer (عروض البوت) shows on the months list - the customer
        // type comes from the bot/form application; a request typed by hand has none, so no offer
        $customerTypeId = $record instanceof InstallmentRequest ? $record->application?->customer_type_id : null;
        $machineId = $get ? (int) $get('machine_id') : null;

        if ($system && $system->plans) {
            $plans = is_string($system->plans)
                ? json_decode($system->plans, true)
                : (is_array($system->plans) ? $system->plans : []);

            $options = [];
            foreach ($plans as $plan) {
                $months = $plan['months'] ?? null;
                $interest = $plan['interest'] ?? null;

                if ($months && $interest !== null) {
                    [$rate, $promo] = app(\App\Domain\Offers\BotOfferService::class)
                        ->interest((int) $system->id, (int) $months, (float) $interest, $customerTypeId ? (int) $customerTypeId : null, $machineId ?: null);
                    $options[$months] = $promo
                        ? "{$months} شهر ({$rate}% عرض {$promo->title} بدل {$interest}%)"
                        : "{$months} شهر ({$interest}%)";
                }
            }

            $set('months_options', $options);
            $set('administrative_fees', $system->administrative_fees ?? 0);
        } else {
            $set('months_options', []);
            $set('administrative_fees', 0);
        }
    }
    /**
     * "١٥٬٠٠٠" / "15,000 ج.م" -> "15000"; null when nothing numeric was typed.
     * A number box on a phone with an Arabic keyboard sent nothing at all, and
     * the save crashed on deposit = null (owner 2026-10-07).
     */
    public static function moneyFromInput($value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        $value = str_replace(['٫'], '.', self::toEnglishDigits((string) $value));
        $value = preg_replace('/[^\d.]/', '', $value);

        return is_numeric($value) ? $value : null;
    }

    /** Arabic digits and separators are fine; an empty or non-numeric box is a form error, never a crash. */
    protected static function moneyRule(string $label, bool $required): \Closure
    {
        return fn () => function (string $attribute, $value, \Closure $fail) use ($label, $required) {
            if (blank($value)) {
                if ($required) {
                    $fail("اكتب {$label} (0 لو مفيش)");
                }

                return;
            }

            if (self::moneyFromInput($value) === null) {
                $fail("{$label} لازم يكون رقم");
            }
        };
    }

    protected static function toEnglishDigits(?string $value): ?string
    {
        if ($value === null)
            return null;

        $arabicIndic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $easternArabicIndic = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $western = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        return str_replace($arabicIndic, $western, str_replace($easternArabicIndic, $western, $value));
    }

    protected static function normalizeEgyptianPhone(?string $value): ?string
    {
        $value = self::toEnglishDigits($value);

        if ($value === null || trim($value) === '') {
            return null;
        }

        // بعض البيانات القديمة فيها رقمين مفصولين بـ / أو , — ناخد الأول.
        $parts = preg_split('#[/,،|]+#u', $value);
        $value = $parts[0] ?? $value;

        $digits = preg_replace('/\D+/', '', $value ?? '');

        if ($digits === '') {
            return null;
        }

        // شيل كود الدولة (00201... / 201...) ورجّع الرقم لصيغة 01xxxxxxxxx
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) > 11 && str_starts_with($digits, '20')) {
            $digits = '0' . substr($digits, 2);
        }

        return substr($digits, 0, 11);
    }

    protected static function normalizeNationalId(?string $value): ?string
    {
        $value = self::toEnglishDigits($value);

        if ($value === null || trim($value) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value);

        return $digits === '' ? null : substr($digits, 0, 14);
    }

    public static function normalizePhoneForForm(?string $value): ?string
    {
        return self::normalizeEgyptianPhone($value);
    }

    public static function normalizeNationalIdForForm(?string $value): ?string
    {
        return self::normalizeNationalId($value);
    }

    public static function extractSecondaryPhone(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $parts = preg_split('#[/,،|]+#u', self::toEnglishDigits($value));

        return isset($parts[1])
            ? self::normalizeEgyptianPhone($parts[1])
            : null;
    }

    /**
     * قاعدة تفرد لا تشتغل إلا لو القيمة اتغيّرت فعلاً عن المحفوظة،
     * عشان تعديل حالة الطلب ما يتعطّلش بسبب داتا قديمة مكررة.
     */
   protected static function uniqueIfChangedRule(
    string $column,
    string $message
): \Closure {
    return function (
        ?\Illuminate\Database\Eloquent\Model $record,
        \Filament\Forms\Get $get
    ) use ($column, $message) {

        return function (
            string $attribute,
            $value,
            \Closure $fail
        ) use (
            $record,
            $get,
            $column,
            $message
        ) {

            // القيمة فاضية → مفيش validation
            if ($value === null || $value === '') {
                return;
            }

            // لو بنعدل والقيمة هي نفسها القيمة القديمة
            if (
                $record &&
                (string) $record->{$column} === (string) $value
            ) {
                return;
            }

            /*
             |--------------------------------------------------------------------------
             | تحديد نوع الطلب من حالة الفورم نفسها
             |--------------------------------------------------------------------------
             |
             | مهم جدًا:
             | ممنوع نعتمد على request()->query('request_type')
             | لأن Livewire بيعمل requests جديدة أثناء الكتابة.
             |
             */

            $requestType = $get('request_type');

            $requestType = in_array($requestType, ['fake', 'bot'], true)
                ? $requestType
                : 'normal';

            /*
             |--------------------------------------------------------------------------
             | البحث عن التكرار داخل نفس نوع الطلب
             |--------------------------------------------------------------------------
             */

            // Owner 2026-10-18: the same person may apply again once his request is decided -
            // only a request still waiting for a decision blocks the number / national id.
            $exists = InstallmentRequest::query()
                ->where($column, $value)
                ->where('request_type', $requestType)
                ->whereIn('status', \App\Domain\Forms\FormSubmissionService::UNDECIDED_STATUSES)
                ->when(
                    $record,
                    fn ($query) =>
                        $query->whereKeyNot($record->getKey())
                )
                ->exists();

            if ($exists) {
                $fail($message);
            }
        };
    };
}
    protected static function normalizeApplicantName(?string $value): ?string
    {
        if ($value === null)
            return null;

        return \App\Support\ArabicName::normalize($value);
    }


/**
 * لون الـ Section حسب اكتمال البيانات
 */
protected static function sectionStatusClass(bool $complete): string
{
    return $complete
        ? 'ring-1 ring-success-500 border-success-500'
        : 'ring-1 ring-danger-500 border-danger-500';
}

/**
 * التأكد أن القيمة موجودة
 */
protected static function filledValue($value): bool
{
    if (is_array($value)) {
        return !empty($value);
    }

    return filled($value);
}




/**
 * تجميع العنوان السكني في عنوان واحد منطقي
 */
protected static function buildFullAddress(Get $get): string
{
    $building    = trim((string) $get('applicant_building_number'));
    $street      = trim((string) $get('applicant_street'));
    $branch      = trim((string) $get('applicant_branch_street'));
    $governorate = trim((string) $get('applicant_governorate'));
    $area        = trim((string) $get('applicant_area'));
    $landmark    = trim((string) $get('applicant_landmark'));
    $floor       = trim((string) $get('applicant_floor'));
    $apartment   = trim((string) $get('applicant_apartment'));

    $parts = [];

    if ($building !== '') {
        $parts[] = "رقم العقار {$building}";
    }

    if ($street !== '') {
        $parts[] = "شارع {$street}";
    }

    if ($branch !== '') {
        $parts[] = "متفرع من {$branch}";
    }

    if ($governorate !== '') {
        $parts[] = "محافظة {$governorate}";
    }

    if ($area !== '') {
        $parts[] = "المنطقة {$area}";
    }

    if ($landmark !== '') {
        $parts[] = "علامة مميزة: {$landmark}";
    }

    if ($floor !== '') {
        $parts[] = "الدور {$floor}";
    }

    if ($apartment !== '') {
        $parts[] = "شقة {$apartment}";
    }

    return implode('، ', $parts);
}


/**
 * تجميع عنوان العمل في عنوان واحد منطقي
 */
protected static function buildWorkAddress(Get $get): string
{
    $building    = trim((string) $get('work_building_number'));
    $street      = trim((string) $get('work_street'));
    $branch      = trim((string) $get('work_branch_street'));
    $governorate = trim((string) $get('work_governorate'));
    $area        = trim((string) $get('work_area'));
    $landmark    = trim((string) $get('work_landmark'));
    $floor       = trim((string) $get('work_floor'));
    $apartment   = trim((string) $get('work_apartment'));

    $parts = [];

    if ($building !== '') {
        $parts[] = "رقم العقار {$building}";
    }

    if ($street !== '') {
        $parts[] = "شارع {$street}";
    }

    if ($branch !== '') {
        $parts[] = "متفرع من {$branch}";
    }

    if ($governorate !== '') {
        $parts[] = "محافظة {$governorate}";
    }

    if ($area !== '') {
        $parts[] = "المنطقة {$area}";
    }

    if ($landmark !== '') {
        $parts[] = "علامة مميزة: {$landmark}";
    }

    if ($floor !== '') {
        $parts[] = "الدور {$floor}";
    }

    if ($apartment !== '') {
        $parts[] = "شقة {$apartment}";
    }

    return implode('، ', $parts);
}




public static function buildFullAddressFromData(array $data): string{
    $parts = [];

    $building = trim((string) ($data['applicant_building_number'] ?? ''));
    $street = trim((string) ($data['applicant_street'] ?? ''));
    $branch = trim((string) ($data['applicant_branch_street'] ?? ''));
    $governorate = trim((string) ($data['applicant_governorate'] ?? ''));
    $area = trim((string) ($data['applicant_area'] ?? ''));
    $landmark = trim((string) ($data['applicant_landmark'] ?? ''));
    $floor = trim((string) ($data['applicant_floor'] ?? ''));
    $apartment = trim((string) ($data['applicant_apartment'] ?? ''));

    if ($building !== '') {
        $parts[] = "رقم العقار {$building}";
    }

    if ($street !== '') {
        $parts[] = "شارع {$street}";
    }

    if ($branch !== '') {
        $parts[] = "متفرع من {$branch}";
    }

    if ($governorate !== '') {
        $parts[] = "محافظة {$governorate}";
    }

    if ($area !== '') {
        $parts[] = "المنطقة {$area}";
    }

    if ($landmark !== '') {
        $parts[] = "علامة مميزة: {$landmark}";
    }

    if ($floor !== '') {
        $parts[] = "الدور {$floor}";
    }

    if ($apartment !== '') {
        $parts[] = "شقة {$apartment}";
    }

    return implode('، ', $parts);
}


public static function buildWorkAddressFromData(array $data): string
{
    $parts = [];

    $building = trim((string) ($data['work_building_number'] ?? ''));
    $street = trim((string) ($data['work_street'] ?? ''));
    $branch = trim((string) ($data['work_branch_street'] ?? ''));
    $governorate = trim((string) ($data['work_governorate'] ?? ''));
    $area = trim((string) ($data['work_area'] ?? ''));
    $landmark = trim((string) ($data['work_landmark'] ?? ''));
    $floor = trim((string) ($data['work_floor'] ?? ''));
    $apartment = trim((string) ($data['work_apartment'] ?? ''));

    if ($building !== '') {
        $parts[] = "رقم العقار {$building}";
    }

    if ($street !== '') {
        $parts[] = "شارع {$street}";
    }

    if ($branch !== '') {
        $parts[] = "متفرع من {$branch}";
    }

    if ($governorate !== '') {
        $parts[] = "محافظة {$governorate}";
    }

    if ($area !== '') {
        $parts[] = "المنطقة {$area}";
    }

    if ($landmark !== '') {
        $parts[] = "علامة مميزة: {$landmark}";
    }

    if ($floor !== '') {
        $parts[] = "الدور {$floor}";
    }

    if ($apartment !== '') {
        $parts[] = "شقة {$apartment}";
    }

    return implode('، ', $parts);
}




























    // ✅ نموذج الفورم الكامل
    public static function form(Form $form): Form
    {
        $isCreate = $form->getOperation() === 'create';
$requestType = request()->query('request_type') === 'fake' && ! static::isCompanyEmployee()
    ? 'fake'
    : 'normal';

        return $form->schema([
     Forms\Components\Hidden::make('request_type')
            ->default($requestType)
            ->dehydrated(true),
            // 🔹 بيانات النظام والمكنة
            // 🔹 بيانات النظام والمكنة
           Forms\Components\Section::make('بيانات النظام والمكنة')
    ->icon('heroicon-o-cog-6-tooth')
    ->collapsible()
    ->collapsed(false)
    ->extraAttributes(function (Get $get) {

        $complete =
            filled($get('installment_type')) &&
            filled($get('months')) &&
            filled($get('staff_id')) &&
            filled($get('brand_id')) &&
            filled($get('machine_id')) &&
            filled($get('machine_installment_price'));

        return [
            'class' => self::sectionStatusClass($complete),
        ];
    })
    ->schema(function () {
                    return [

                        // 🟢 نوع النظام
                        Forms\Components\Select::make('installment_type')
                            ->label('نوع النظام')
                            ->options(function () {
                                $user = Auth::user();

                                if (
                                    $user &&
                                    $user->isAmaanRestricted() &&
                                    $user->installment_system_id
                                ) {
                                    return InstallmentSystem::query()
                                        ->whereKey($user->installment_system_id)
                                        ->pluck('name', 'name')
                                        ->toArray();
                                }

                                // A company employee without one fixed company picks among his own.
                                if ($user && $user->isAmaanRestricted()) {
                                    return $user->installmentSystems()
                                        ->pluck('installment_systems.name', 'installment_systems.name')
                                        ->toArray();
                                }

                                return InstallmentSystem::query()
                                    ->pluck('name', 'name')
                                    ->toArray();
                            })
                            ->default(function () {
                                $user = Auth::user();

                                if (
                                    $user &&
                                    $user->isAmaanRestricted() &&
                                    $user->installment_system_id
                                ) {
                                    return InstallmentSystem::whereKey(
                                        $user->installment_system_id
                                    )->value('name');
                                }

                                return null;
                            })
                            ->disabled(
                                fn() =>
                                (bool) Auth::user()?->isAmaanRestricted() && (bool) Auth::user()?->installment_system_id
                            )
                            ->dehydrated(true)
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(
                                fn($state, callable $set, callable $get, $record) =>
                                self::loadSystemData($state, $set, $get, $record)
                            )
                            ->afterStateHydrated(
                                fn($state, callable $set, callable $get, $record) =>
                                self::loadSystemData($state, $set, $get, $record)
                            )
                            // Amaan Giza and Amaan Cairo: a request never moves between them, either way (InstallmentRequest::isAmaanCrossMove).
                            ->rule(fn ($record) => function (string $attribute, $value, \Closure $fail) use ($record) {
                                $from = $record?->getOriginal('installment_type');

                                if (InstallmentRequest::isAmaanCrossMove($from, $value)) {
                                    $fail("الطلب مرفوع على {$from}، ومينفعش يتحول لـ {$value}. أمان الجيزة وأمان القاهرة شركتين مختلفتين.");
                                }
                            })
                            ->required(),

                        // 🟢 المصاريف الإدارية
                        Forms\Components\TextInput::make('administrative_fees')
                            ->label('المصاريف الإدارية')
                            ->suffix('%')
                            ->disabled()
                            ->dehydrated(true),

                        // 🟢 عدد الشهور
                        Forms\Components\Select::make('months')
                            ->label('عدد الشهور')
                            ->options(fn(callable $get) => $get('months_options') ?? [])
                            ->reactive()
                            ->required(),

                        // 🧑‍💼 اسم الموظف
                        // 🧑‍💼 اختيار الموظف (يظهر فقط للأدمن، ويكون قراءة فقط للموظف العادي)
                        Forms\Components\Select::make('staff_id')
                            ->label('اسم الموظف')
                            ->options(Staff::pluck('name', 'id'))
                            ->searchable()
                            ->disabled(fn() => !Auth::user()->is_admin && !Auth::user()->is_super_admin)
                            ->dehydrated(true)
                            ->default(fn($record) => $record?->staff_id ?? Auth::id())
                            ->required(),


                        // 🟣 نوع المكنة (دائمًا ظاهر وقابل للتعديل)
                        Forms\Components\Select::make('brand_id')
                            ->label('نوع المكنة')
                            ->options(Brand::pluck('name', 'id'))
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(fn($state, callable $set) => $set('machine_id', null))
                            ->afterStateHydrated(function ($state, callable $set, $record) {
                                if ($record && $record->machine && $record->machine->brand_id) {
                                    $set('brand_id', $record->machine->brand_id);
                                }
                            })
                            ->required(),

                        // 🟣 اسم المكنة (دائمًا ظاهر وقابل للتعديل)
                        Forms\Components\Select::make('machine_id')
                            ->label('اسم المكنة')
                            ->options(function (callable $get) {
                                $brandId = $get('brand_id');
                                if (!$brandId)
                                    return [];
                                return Machine::where('brand_id', $brandId)->pluck('name', 'id');
                            })
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set) {
                                $machine = \App\Models\Machine::find($state);
                                $set('machine_installment_price', $machine?->installment_price ?? null);
                                $set('machine_cash_price', $machine?->cash_price ?? null);
                            })
                            ->afterStateHydrated(function ($state, callable $set, $record) {
                                if ($record && $record->machine_id) {
                                    $set('machine_id', $record->machine_id);
                                }
                            })
                            ->required(),

                        // 💰 سعر المكنة بالتقسيط
                        Forms\Components\TextInput::make('machine_installment_price')
                            ->label('سعر المكنة بالتقسيط')
                            ->prefix('ج.م')
                            // text, not a number box: Arabic digits from a phone keyboard arrive as typed
                            ->inputMode('decimal')
                            ->dehydrated(true)
                            ->dehydrateStateUsing(fn ($state) => self::moneyFromInput($state))
                            ->reactive()
                            ->rules([
                                self::moneyRule('سعر المكنة بالتقسيط', false),
                                function (callable $get) {
                                    return function (string $attribute, $value, \Closure $fail) use ($get) {
                                        $machineId = $get('machine_id');
                                        $machine = \App\Models\Machine::find($machineId);
                                        $value = self::moneyFromInput($value);

                                        if (!$machine || $value === null) {
                                            return;
                                        }

                                        $basePrice = (float) $machine->installment_price;

                                        if ((float) $value < $basePrice) {
                                            $fail("مينفعش السعر يقل عن السعر الأساسي للمكنة المختارة: {$basePrice} ج.م");
                                        }
                                    };
                                },
                            ])
                            ->afterStateHydrated(function ($state, callable $set, $record) {
                                if ($record) {
                                    $set(
                                        'machine_installment_price',
                                        $record->machine_installment_price
                                        ?? $record->machine?->installment_price
                                    );
                                }
                            }),
                        Forms\Components\TextInput::make('deposit')
                            ->label('االمقدم بدون المصاريف الادارية')
                            ->prefix('ج.م')
                            ->inputMode('decimal')
                            ->default(0)
                            ->required()
                            ->validationMessages(['required' => 'اكتب المقدم (0 لو مفيش)'])
                            ->rules([self::moneyRule('المقدم', true)])
                            ->dehydrateStateUsing(fn ($state) => self::moneyFromInput($state) ?? '0')
                            ->dehydrated(true),
                    ];
                })
                // 💵 المقدم


                ->columns(4),




            // 🔹 عرض السعر (خاص بنظام أمان)
            // 🔹 عرض السعر (خاص بنظام أمان)
            // 🔹 عرض السعر (خاص بنظام أمان)
          Forms\Components\Section::make('عرض السعر')
    ->icon('heroicon-o-document-text')
    ->collapsible()
    ->collapsed()

    ->extraAttributes(function (Get $get) {

        $installmentType = $get('installment_type');

        // لو النظام مش محتاج عرض سعر
        $needsPriceOffer = in_array($installmentType, [
            'امان',
            'امان (بدون مصاريف ادارية)',
            'امان زيرو مصاريف',
            'امان بدون مصاريف',
            'امان - الجيزة',
            'امان - القاهرة'
        ]);

        if (!$needsPriceOffer) {
            return [
                'class' => 'ring-1 ring-success-500 border-success-500',
            ];
        }

        $complete = filled($get('price_offer_image'));

        return [
            'class' => self::sectionStatusClass($complete),
        ];
    })
    ->schema([

                    Forms\Components\FileUpload::make('price_offer_image')
                        ->label('صورة عرض السعر')
                        ->directory('installments/price_offers')
                        ->visibility('public')
                        ->image()
        ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
                        ->preserveFilenames()
                        ->getUploadedFileNameForStorageUsing(fn($file) => $file->getClientOriginalName())
                        ->dehydrated(true)
                        ->required(false),

                    Forms\Components\View::make('filament.custom.download')
                        ->dehydrated(false)  // ✔ أهم خطوة
                        ->viewData([
                            'url' => fn($record) =>
                                $record?->price_offer_image
                                ? asset('storage/' . $record->price_offer_image)
                                : null,
                            'label' => 'تحميل عرض السعر الحالي',
                        ]),

                ])
                ->visible(fn($get) => in_array($get('installment_type'), [
                    'امان',
                    'امان (بدون مصاريف ادارية)',
                    'امان زيرو مصاريف',
                    'امان بدون مصاريف',
                    'امان - الجيزة',
                    'امان - القاهرة'
                ]))
                ->columns(1),



Forms\Components\Section::make('بيانات العميل')
    ->icon('heroicon-o-user')
    ->collapsible()
    ->collapsed()
    ->extraAttributes(function (Get $get) {

$complete =
    filled($get('applicant_name')) &&
    filled($get('applicant_phone')) &&
    filled($get('applicant_national_id')) &&
    filled($get('applicant_id_image')) &&
    filled($get('applicant_id_back_image'));

        return [
            'class' => self::sectionStatusClass($complete),
        ];
    })
    ->schema([

                    Forms\Components\TextInput::make('applicant_name')
                        ->label('اسم العميل')
                        ->required()
                        ->reactive()
                        // Owner 2026-11-10: a name saved with a hamza (the bot's form keeps the
                        // customer's spelling) blocked every save on the request with a validation
                        // error. The hamza is folded on load and on save instead of refused.
                        ->afterStateHydrated(function ($state, callable $set) {
                            $set('applicant_name', self::normalizeApplicantName($state));
                        })
                        ->afterStateUpdated(function ($state, callable $set) {
                            $set('applicant_name', self::normalizeApplicantName($state));
                        })
                        ->dehydrateStateUsing(fn($state) => self::normalizeApplicantName($state)),


                    Forms\Components\TextInput::make('applicant_phone')
                        ->label('رقم الهاتف')
                        ->required()
                        ->reactive()
                        ->afterStateHydrated(function ($state, callable $set) {
                            $set('applicant_phone', self::normalizeEgyptianPhone($state));
                        })
                        ->afterStateUpdated(function ($state, callable $set) {
                            $set('applicant_phone', self::normalizeEgyptianPhone($state));
                        })
                        ->dehydrateStateUsing(fn($state) => self::normalizeEgyptianPhone($state))
                        ->maxLength(11)
                        ->minLength(11)
                        ->rule('regex:/^\d{11}$/')
                        ->rule(self::uniqueIfChangedRule('applicant_phone', 'رقم الهاتف دا عليه طلب لسه تحت المراجعة.'))
                        ->validationMessages([
                            'regex' => 'رقم الهاتف يجب أن يكون 11 رقمًا بالضبط.',
                        ]),

                    Forms\Components\TextInput::make('applicant_phone_2')
                        ->label('رقم الهاتف الثاني')
                        ->nullable()
                        ->reactive()
                        ->afterStateHydrated(function ($state, callable $set) {
                            $set('applicant_phone_2', self::normalizeEgyptianPhone($state));
                        })
                        ->afterStateUpdated(function ($state, callable $set) {
                            $set('applicant_phone_2', self::normalizeEgyptianPhone($state));
                        })
                        ->dehydrateStateUsing(fn($state) => self::normalizeEgyptianPhone($state))
                        ->maxLength(11)
                        ->rule('regex:/^\d{11}$/')
                        ->rule(self::uniqueIfChangedRule('applicant_phone_2', 'رقم الهاتف الثاني دا عليه طلب لسه تحت المراجعة.'))
                        ->validationMessages([
                            'regex' => 'رقم الهاتف الثاني يجب أن يكون 11 رقمًا بالضبط.',
                        ]),
   // ================================
                    // صورة البطاقة (الظهر)
                    // ================================
/***Forms\Components\Textarea::make('applicant_address')
    ->label('العنوان')
    ->reactive()
    ->afterStateUpdated(function ($state, callable $set) {
        $set('applicant_address', self::toEnglishDigits($state));
    })
    ->disabled()
    ->dehydrateStateUsing(fn($state) => self::toEnglishDigits($state)),
***/
                    Forms\Components\TextInput::make('applicant_national_id')
                        ->label('الرقم القومي')
                        ->default(fn() => request()->query('nid'))   // ✅ يتعبّى تلقائيًا من المودال
                        ->required()
                        ->reactive()
                        ->afterStateUpdated(function ($state, callable $set) {
                            $set('applicant_national_id', self::normalizeNationalId($state));
                        })
                        ->dehydrateStateUsing(fn($state) => self::normalizeNationalId($state))
                        ->minLength(14)
                        ->maxLength(14)
                        ->rule('regex:/^\d{14}$/')
                        ->rule(self::uniqueIfChangedRule('applicant_national_id', 'الرقم القومي دا عليه طلب لسه تحت المراجعة.'))
                        ->rule(self::notInBotRequestsRule())
                        ->validationMessages([
                            'regex' => 'الرقم القومي يجب أن يكون 14 رقمًا بالضبط.',
                        ]),

                    Forms\Components\Toggle::make('applicant_age_ok')
                        ->label('مستوفي شرط السن'),

                    Forms\Components\Toggle::make('employee_editable')
                        ->label('مسموح للموظف بالتعديل')
                        ->visible(fn() => static::isAdminOrSuperAdmin())
                        ->helperText('لو مفعل، الموظف يقدر يعدل حتى لو عدى 48 ساعة')
                        ->default(false),
                    // ================================
                    // صورة البطاقة (الوجه)
                    // ================================
                    Forms\Components\Group::make([
                        // عرض الصورة القديمة
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(fn($record) => $record && $record->applicant_id_image)

                            ->viewData([
                                'url' => fn($record) => $record?->applicant_id_image
                                    ? asset('storage/' . $record->applicant_id_image)
                                    : null,
                                'label' => 'تحميل الوجه الحالي',
                            ]),

                        // تعديل / رفع صورة جديدة
                        Forms\Components\FileUpload::make('applicant_id_image')
                            ->label('صورة البطاقة (الوجه)')
                                ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
    ->required()
                            ->directory('installments/applicants')
                            ->visibility('public')
                            ->image()
                            ->nullable(),
                    ]),


                    // ================================
                    // صورة البطاقة (الظهر)
                    // ================================
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(fn($record) => $record && $record->applicant_id_back_image)
 
                            ->viewData([
                                'url' => fn($record) => $record?->applicant_id_back_image
                                    ? asset('storage/' . $record->applicant_id_back_image)
                                    : null,
                                'label' => 'تحميل الظهر الحالي',
                            ]),

                        Forms\Components\FileUpload::make('applicant_id_back_image')
                            ->label('صورة البطاقة (الظهر)')
    ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
    ->required()
                            ->directory('installments/applicants')
                            ->visibility('public')
                            ->image()
                            ->nullable(),
                    ]),


                    // ================================
                    // صورة كارت الميديكال — لعبد اللطيف جميل
                    // ================================
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(
                                fn($record) =>
                                $record &&
                                $record->medical_card_image &&
                                $record->installment_type === 'عبد اللطيف جميل'
                            )
                            ->viewData([
                                'url' => fn($record) => $record?->medical_card_image
                                    ? asset('storage/' . $record->medical_card_image)
                                    : null,
                                'label' => 'تحميل كارت الميديكال',
                            ]),

                        Forms\Components\FileUpload::make('medical_card_image')
                            ->label('صورة كارت الميديكال')
                            ->directory('installments/medical_cards')
                            ->visibility('public')
                            ->image()
                            ->nullable()
                            ->visible(fn($get) => $get('installment_type') === 'عبد اللطيف جميل'),
                    ]),

             
               
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(fn($record) => $record && $record->utility_receipt_file)
                            ->viewData([
                                'url' => fn($record) => $record?->utility_receipt_file
                                    ? asset('storage/' . $record->utility_receipt_file)
                                    : null,
                                'label' => 'تحميل وصل المرافق',
                            ]),

                        Forms\Components\FileUpload::make('utility_receipt_file')
                            ->label('وصل المرافق')
                            ->directory('installments/utility_receipts')
                            ->visibility('public')
                            ->image()
                            ->orientImagesFromExif()
                            ->imageEditor()
                            ->maxSize(15360)
                            ->imageResizeTargetWidth('1600')
                            ->imageResizeMode('contain')
                            ->imageResizeUpscale(false)
                            ->downloadable()
                            ->openable()
                            ->nullable(),
                    ]),


// =====================================================
// 🔹 العنوان السكني
// =====================================================

Forms\Components\Placeholder::make('residential_address_separator')
    ->label('العنوان السكني')
    ->content('بيانات عنوان سكن العميل')
    ->columnSpanFull(),

Forms\Components\TextInput::make('applicant_building_number')
    ->label('رقم العقار')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_street')
    ->label('اسم الشارع')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_branch_street')
    ->label('اسم الشارع المتفرع منه')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_governorate')
    ->label('اسم المحافظة')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_area')
    ->label('المنطقة')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_landmark')
    ->label('العلامة المميزة')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_floor')
    ->label('رقم الدور')
    ->required(fn () => $isCreate),

Forms\Components\TextInput::make('applicant_apartment')
    ->label('رقم الشقة')
    ->required(fn () => $isCreate),

Forms\Components\Textarea::make('applicant_address')
    ->label('العنوان الكامل')
    ->rows(4)
    ->columnSpanFull()
    ->readOnly()
    ->dehydrated(true)
    ->afterStateHydrated(function (callable $set, Get $get) {
        $set(
            'applicant_address',
            self::buildFullAddress($get)
        );
    })
    ->extraAttributes([
        'class' => 'cursor-pointer select-all',
        'x-on:click' => '$el.select()',
    ])
    ->helperText(
        'العنوان يتم تجميعه تلقائيًا — اضغط داخل الخانة لتحديده ونسخه.'
    ),

])
->columns(3),



    
            // 🔹 بيانات الضامن
 
            // 🔹 الحالة الوظيفية
        Forms\Components\Section::make('الحالة الوظيفية')
    ->icon('heroicon-o-briefcase')
    ->collapsible()
    ->collapsed()
    ->extraAttributes(function (Get $get) {

        $workStatus = $get('work_status');

        $complete = filled($workStatus);

        if ($workStatus === 'employee') {

            $complete =
                filled($get('work_address')) &&
                filled($get('salary_slip_file'));

        } elseif ($workStatus === 'self_employed') {

            // owner 2026-11-10: the commercial register and tax card are optional
            $complete =
                filled($get('work_address')) &&
                filled($get('place_video'));

        } elseif ($workStatus === 'pension') {

            $complete =
                filled($get('pension_statement_file'));

        } elseif ($workStatus === 'no_income_proof') {

            $complete =
                filled($get('free_work_name')) &&
                filled($get('free_work_address')) &&
                filled($get('free_income_proof_images'));

        } else {

            $complete = false;
        }

        return [
            'class' => self::sectionStatusClass($complete),
        ];
    })
    ->schema([

                    // الحالة الوظيفية
                    Forms\Components\Select::make('work_status')
                        ->label('الحالة الوظيفية')
                        ->options([
                            'employee' => 'موظف',
                            'pension' => 'صاحب معاش',
                            'self_employed' => 'صاحب نشاط',
                            'no_income_proof' => 'دخل حر',
                        ])
                        ->reactive(),
// =====================================================
// 🔹 عنوان العمل
// =====================================================



Forms\Components\Section::make('عنوان العمل')
    ->icon('heroicon-o-building-office-2')
    ->collapsible()
    ->collapsed()
    ->visible(fn($get) => in_array($get('work_status'), [
        'employee',
        'self_employed',
        'no_income_proof',
    ]))
    ->extraAttributes(function (Get $get) {

        $complete =
            filled($get('work_building_number')) &&
            filled($get('work_street')) &&
            filled($get('work_branch_street')) &&
            filled($get('work_governorate')) &&
            filled($get('work_area')) &&
            filled($get('work_landmark')) &&
            filled($get('work_floor')) &&
            filled($get('work_apartment'));

        return [
            'class' => self::sectionStatusClass($complete),
        ];
    })
    ->schema([

Forms\Components\TextInput::make('work_building_number')
    ->label('رقم العقار')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_street')
    ->label('اسم الشارع')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_branch_street')
    ->label('اسم الشارع المتفرع منه')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_governorate')
    ->label('اسم المحافظة')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_area')
    ->label('المنطقة')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_landmark')
    ->label('العلامة المميزة')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_floor')
    ->label('رقم الدور')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),

Forms\Components\TextInput::make('work_apartment')
    ->label('رقم الشقة')
    ->required(fn (Get $get) => $isCreate && in_array($get('work_status'), [
        'employee',
        'self_employed',
    ])),
        // =====================================================
        // 🔥 العنوان الكامل للعمل
        // =====================================================

        Forms\Components\Textarea::make('work_address')
            ->label('العنوان الكامل للعمل')
            ->rows(4)
            ->columnSpanFull()
            ->readOnly()
            ->dehydrated(true)
            ->afterStateHydrated(function (callable $set, Get $get) {
                $set(
                    'work_address',
                    self::buildWorkAddress($get)
                );
            })
            ->extraAttributes([
                'class' => 'cursor-pointer select-all',
                'x-on:click' => '$el.select()',
            ])
            ->helperText(
                'العنوان يتم تجميعه تلقائيًا — اضغط داخل الخانة لتحديده ونسخه.'
            ),

    ])
    ->columns(3),
                    Forms\Components\TextInput::make('free_work_name')
                        ->label('اسم جهة العمل / النشاط')
                        ->required(fn($get) => $get('work_status') === 'no_income_proof')
                        ->visible(fn($get) => filled($get('work_status')) && $get('work_status') !== 'pension'),

                    Forms\Components\Textarea::make('free_work_address')
                        ->label('عنوان مكان العمل')
                        ->rows(2)
                        ->columnSpan('full')
                        ->disabled()
                        ->visible(fn($get) => $get('work_status') === 'no_income_proof'),


                    // عنوان العمل بيتجمع تلقائي في قسم "عنوان العمل" - نسخة تانية
                    // من نفس الحقل هنا كانت بتكتب على نفس القيمة.


                    // ================================
// صور إثبات الدخل الحر (دخل حر)
// ================================
                    Forms\Components\Group::make([
                        // عرض الصور القديمة بشكل كبير + زر تحميل
                        Forms\Components\View::make('filament.custom.free-income-download-grid')
                            ->dehydrated(false)

                            ->visible(
                                fn($record, $get) =>
                                $get('work_status') === 'no_income_proof'
                                && $record
                                && !empty($record->free_income_proof_images)
                            )
                            ->viewData([
                                'files' => fn($record) => $record?->free_income_proof_images ?? [],
                                'label' => 'تحميل إثبات الدخل',
                            ])
                            ->columnSpan('full'),

                        // الرفع (هيفضل زي ما هو)
                        // Owner 2026-11-29: a video can go here too (up to 500 MB), with a progress bar
                        Forms\Components\FileUpload::make('free_income_proof_images')
                            ->label('صور أو فيديو إثبات (دخل حر)')
                            ->acceptedFileTypes(['image/*', 'video/*'])
       ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(512000)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
                            ->disk('public')
                            ->directory('installments/free_income_proofs')
                            ->visibility('public')
                            ->multiple()
                            ->imagePreviewHeight('120')
                            ->preserveFilenames()
                            ->getUploadedFileNameForStorageUsing(fn($file) => $file->getClientOriginalName())
                            ->nullable()
                            ->columnSpan('full')
                            ->visible(fn($get) => $get('work_status') === 'no_income_proof'),
                    ])
                        ->columnSpan('full'),


                    // ================================
                    // مفردات المرتب (موظف)
                    // ================================
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(
                                fn($record) =>
                                $record &&
                                $record->salary_slip_file &&
                                $record->work_status === 'employee'
                            )
 
                            ->viewData([
                                'url' => fn($record) => asset('storage/' . $record->salary_slip_file),
                                'label' => 'تحميل مفردات المرتب',
                            ]),

                        Forms\Components\FileUpload::make('salary_slip_file')
                            ->label('مفردات المرتب')
                            ->directory('installments/salary_slips')
                            ->visibility('public')
    ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
                            ->image()
                            ->nullable()
                            ->visible(fn($get) => $get('work_status') === 'employee'),
                    ]),



                                        Forms\Components\FileUpload::make('account_statement_files')
                        ->label('كشف الحساب (صور أو PDF)')
                        ->directory('installments/account_statements')
                        ->visibility('public')
                        ->acceptedFileTypes(['image/*', 'application/pdf'])
                        ->multiple()
                        ->reorderable()
                        ->orientImagesFromExif()
                        ->imageEditor()
                        ->maxSize(15360)
                        ->imageResizeTargetWidth('1600')
                        ->imageResizeMode('contain')
                        ->imageResizeUpscale(false)
                        ->downloadable()
                        ->openable()
                        ->nullable()
                        ->columnSpan('full')
                        ->visible(fn ($get) => $get('work_status') === 'employee'),


// ================================
                    // السجل التجاري (صاحب نشاط)
                    // ================================
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(
                                fn($record) =>
                                $record &&
                                $record->commercial_reg_file &&
                                $record->work_status === 'self_employed'
                            )

                            ->viewData([
                                'url' => fn($record) => asset('storage/' . $record->commercial_reg_file),
                                'label' => 'تحميل السجل التجاري',
                            ]),

                        Forms\Components\FileUpload::make('commercial_reg_file')
                            ->label('السجل التجاري')
    ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
                            ->directory('installments/business')
                            ->visibility('public')
                            ->image()
                            ->nullable()
                            ->visible(fn($get) => $get('work_status') === 'self_employed'),
                    ]),



                    // ================================
                    // البطاقة الضريبية (صاحب نشاط)
                    // ================================
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(
                                fn($record) =>
                                $record &&
                                $record->tax_card_file &&
                                $record->work_status === 'self_employed'
                            )

                            ->viewData([
                                'url' => fn($record) => asset('storage/' . $record->tax_card_file),
                                'label' => 'تحميل البطاقة الضريبية',
                            ]),

                        Forms\Components\FileUpload::make('tax_card_file')
                            ->label('البطاقة الضريبية')
                            ->directory('installments/business')
                            ->visibility('public')
                            ->image()
    ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
                            ->nullable()
                            ->visible(fn($get) => $get('work_status') === 'self_employed'),
                    ]),



                    // ================================
                    // فيديو/صور النشاط التجاري (multiple)
                    // ================================
                    Forms\Components\Group::make(function () {

                        return [
                            // عرض كل الصور + الفيديوهات
                            Forms\Components\View::make('filament.custom.multiple-preview')
                                ->visible(
                                    fn($record) =>
                                    $record &&
                                    $record->place_video &&
                                    $record->work_status === 'self_employed'
                                )
                                ->viewData([
                                    'files' => function ($record) {
                                        // لو مفيش record
                                        if (!$record) {
                                            return [];
                                        }

                                        // لو مفيش أي ملفات
                                        if (!$record->place_video) {
                                            return [];
                                        }

                                        // لو multiple
                                        if (is_array($record->place_video)) {
                                            return collect($record->place_video)
                                                ->map(fn($f) => asset('storage/' . $f))
                                                ->toArray();
                                        }

                                        // لو single string
                                        return [asset('storage/' . $record->place_video)];
                                    },

                                ]),

                            // رفع ملفات جديدة
                            Forms\Components\FileUpload::make('place_video')
                                ->label('فيديو أو صور النشاط التجاري')
                                ->directory('installments/business')
                                ->visibility('public')
                                ->multiple()
    ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
   
                                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'])
                                ->nullable()
                                ->columnSpan('full')
                                ->visible(fn($get) => $get('work_status') === 'self_employed'),
                        ];
                    }),



                    // ================================
                    // بيان المعاش (صاحب معاش)
                    // ================================
                    Forms\Components\Group::make([
                        Forms\Components\View::make('filament.custom.download')
                            ->visible(
                                fn($record) =>
                                $record &&
                                $record->pension_statement_file &&
                                $record->work_status === 'pension'
                            )

                            ->viewData([
                                'url' => fn($record) => asset('storage/' . $record->pension_statement_file),
                                'label' => 'تحميل بيان المعاش',
                            ]),

                        Forms\Components\FileUpload::make('pension_statement_file')
                            ->label('صورة بيان المعاش')
                            ->directory('installments/pension')
                            ->visibility('public')
                                ->orientImagesFromExif()
    ->imageEditor()
    ->imageEditorAspectRatios([
        '3:4',
        '4:5',
    ])
    ->maxSize(15360)
    ->imageResizeTargetWidth('1600')
    ->imageResizeMode('contain')
    ->imageResizeUpscale(false)
                            ->image()
                            ->nullable()
                            ->visible(fn($get) => $get('work_status') === 'pension'),
                    ]),

                ])
                ->columns(2),
                          Forms\Components\Section::make('بيانات الضامن')
    ->icon('heroicon-o-user-group')
    ->collapsible()
    ->collapsed()
    // colored only where a guarantor is a must (pension)
    ->extraAttributes(function (Get $get) {
        if ($get('work_status') !== 'pension') {
            return [];
        }

        $rows = collect($get('guarantors') ?? []);
        $complete = $rows->isNotEmpty()
            && $rows->every(fn ($row) => filled($row['name'] ?? null) && filled($row['phone'] ?? null));

        return ['class' => self::sectionStatusClass($complete)];
    })
    ->schema([
                    Forms\Components\Repeater::make('guarantors')
                        ->label('الضامنون')
                        ->schema([
                            Forms\Components\TextInput::make('name')->label('اسم الضامن')
                                ->required(fn (Get $get) => $get('../../installment_type') === 'حالا'),
                            Forms\Components\TextInput::make('phone')->label('رقم هاتف الضامن')
                                ->required(fn (Get $get) => $get('../../installment_type') === 'حالا'),
                            Forms\Components\TextInput::make('address')->label('العنوان')->placeholder('عنوان الضامن'),

                            Forms\Components\FileUpload::make('guarantor_id_image')
                                ->label('بطاقة الضامن (الوجه)')
                                ->directory('installments/guarantors')
                                ->visibility('public')
                                ->image()
                                ->orientImagesFromExif()
                                ->imageEditor()
                                ->imageEditorAspectRatios(['3:4', '4:5'])
                                ->maxSize(15360)
                                ->imageResizeTargetWidth('1600')
                                ->imageResizeMode('contain')
                                ->imageResizeUpscale(false)
                                ->downloadable()
                                ->openable()
                                ->nullable()
                                ->dehydrated(fn ($state) => filled($state)),

                            Forms\Components\FileUpload::make('guarantor_id_back_image')
                                ->label('بطاقة الضامن (الظهر)')
                                ->directory('installments/guarantors')
                                ->visibility('public')
                                ->image()
                                ->orientImagesFromExif()
                                ->imageEditor()
                                ->imageEditorAspectRatios(['3:4', '4:5'])
                                ->maxSize(15360)
                                ->imageResizeTargetWidth('1600')
                                ->imageResizeMode('contain')
                                ->imageResizeUpscale(false)
                                ->downloadable()
                                ->openable()
                                ->nullable()
                                ->dehydrated(fn ($state) => filled($state)),
                        ])
                        ->defaultItems(0)
                        ->addActionLabel('أضف ضامن')
                        ->collapsible()
                        ->columnSpan('full'),
                ]),

// Dynamic Links: answers not tied to a column, and uploads the AI warned about
Forms\Components\Section::make('بيانات إضافية من فورم التقديم')
    ->icon('heroicon-o-document-duplicate')
    ->visible(fn ($record) => filled($record?->form_link_id))
    ->collapsible()
    ->schema([
        Forms\Components\Placeholder::make('form_extras')
            ->hiddenLabel()
            ->content(fn ($record) => $record ? app(\App\Domain\Forms\FormRequestExtras::class)->html($record) : null),
    ]),

Forms\Components\Section::make('الملاحظات')
    ->icon('heroicon-o-chat-bubble-left-right')
    ->collapsible()
    ->collapsed(false)
    ->extraAttributes([
        'class' => 'ring-1 ring-success-500 border-success-500',
    ])
    ->schema([
        Forms\Components\Textarea::make('notes')
            ->label('ملاحظات')
            ->rows(6)
            ->columnSpanFull()
            ->nullable(),
    ])
    ->columns(1),

            // 🔹 مراجعة الطلب
            // 🔹 مراجعة الطلب
            Forms\Components\Section::make('مراجعة الطلب')
                ->schema(function () {
                    $user = Auth::user();
                    $isAdmin = $user instanceof Staff && $user->is_admin;
                    // Owner 2026-11-26: a new bot request waits «متوقف»; any employee makes it «طلب جديد» when done.
                    $release = fn ($record) => ! $isAdmin && (bool) $record?->isBotIntakeHold();
                    // Owner 2026-12-06: «السيلز يقدر يغير حاله الطلب بتاعته لطلب ملغي وطلب جديد بس» -
                    // on his own request, with the reason the customer hears when he cancels it.
                    $sales = fn ($record) => ! $isAdmin && $record && $user && (int) $record->staff_id === (int) $user->id;
                    $salesCancel = fn (Forms\Get $get, $record) => $sales($record) && $get('status') === 'canceled';

                    return [
                        Forms\Components\Select::make('status')
                            ->label('حالة الطلب')
                            // a bot hold on his own request: he may cancel it too, not only make it «انتظار»
                            // Owner 2026-12-13: «بدل مايقدر يحول لطلب جديد يحول لانتظار وملغي بس»; 2026-12-26: and «تم التعديل».
                            ->options(fn ($record) => $release($record) ? ['paused' => 'متوقف', 'new' => 'انتظار'] + ($sales($record) ? ['edited' => 'تم التعديل', 'canceled' => 'الطلب ملغي'] : []) : ($sales($record)
                                ? array_unique([(string) $record->status => static::STATUS_LABELS[$record->status] ?? (string) $record->status, 'new' => 'انتظار', 'edited' => 'تم التعديل', 'canceled' => 'الطلب ملغي'])
                                : [
                                'new' => 'انتظار',
                                'new_request' => 'طلب جديد',
                                'pending' => 'تحت الاستعلام',
                                'work_check' => 'استعلام عمل',
                                'approved' => 'موافقة',
                                'rejected' => 'رفض',
                                'ticket' => 'تيكت',
                                'not_found' => 'لم يستدل عليه',
                                'credit_rejected' => 'حالة ائتمانية مرفوضة',
                                'iscore_rejected' => 'مرفوض اي سكور',
                                'criminal_rejected' => 'مرفوض جنائي',
                                'paused' => 'متوقف',
                                'paused_aman' => 'متوقف امان',
                                'edited' => 'تم التعديل',
                                'transferred' => 'رد ادارة',
                                'delivered' => 'استلم المكنة',
                                'delivered_elsewhere' => 'استلم من برا',
                                'canceled' => 'الطلب ملغي',
                            ]))
                            ->default('new_request')
                            ->live()
                            // the choices change after a save; without a new element the browser keeps the old
                            // position selected and shows «الطلب ملغي» although «انتظار» was saved
                            ->extraInputAttributes(fn (Forms\Components\Select $component) => [
                                'wire:key' => 'status-'.implode('-', array_keys($component->getOptions())),
                            ])
                            ->helperText(fn ($record) => $record?->isBotIntakeHold() ? 'طلب بوت جديد: راجعه، ولما يبقى تمام خلّيه «انتظار».' : null)
                            ->disabled(fn ($record) => ! $isAdmin && ! $release($record) && ! $sales($record))
                            ->dehydrated(fn ($record) => $isAdmin || $release($record) || $sales($record)),

                        // Owner 2026-12-30: required the moment the request goes «تحت الاستعلام»; older ones keep saving without it.
                        Forms\Components\TextInput::make('aman_ref')
                            ->label('رقم طلب أمان')
                            ->maxLength(100)
                            ->visible(fn (Forms\Get $get, $record) => filled($record?->aman_ref)
                                || ($get('status') === 'pending' && InstallmentRequest::isAmaanType($get('installment_type') ?? $record?->installment_type)))
                            ->required(fn (Forms\Get $get, $record) => InstallmentRequest::needsAmanRef($record, $get('status'), $get('installment_type') ?? $record?->installment_type))
                            ->validationMessages(['required' => 'اكتب رقم طلب أمان عشان تحوّل الطلب لـ«تحت الاستعلام».'])
                            ->disabled(! $isAdmin)
                            ->dehydrated($isAdmin),

                        // Paused bot requests: what the customer must do. The
                        // bot messages him and waits for exactly this.
                        Forms\Components\Select::make('customer_action')
                            ->label('المطلوب من العميل')
                            ->helperText('العميل هيوصله رسالة على الواتساب بالمطلوب والسبب، والبوت هيستنى منه الحاجة دي بس ويرجّع الطلب هنا.')
                            ->options(fn () => \App\Domain\Applications\StaffDecisionService::actionOptions())
                            ->placeholder('مفيش - رسالة إن الطلب متوقف بالسبب بس')
                            // Owner 2026-12-11: a paused request tells the customer nothing, so nothing is asked of him
                            ->visible(false)
                            ->disabled(!$isAdmin)
                            ->dehydrated($isAdmin),

                        Forms\Components\Textarea::make('checks_report')
                            ->label('السبب')
                            ->rows(3)
                            ->helperText(fn (Forms\Get $get, $record) => $salesCancel($get, $record) ? 'العميل مش هيقدر يقدّم تاني معانا. ولو فعّلت «ابعت رسالة للعميل» هيوصله إن طلبه اتلغى بالسبب ده.' : null)
                            ->required(fn (Forms\Get $get, $record) => $salesCancel($get, $record))
                            ->disabled(fn (Forms\Get $get, $record) => ! $isAdmin && ! $salesCancel($get, $record))
                            ->dehydrated(fn (Forms\Get $get, $record) => $isAdmin || $salesCancel($get, $record)),

                        // Owner 2026-12-11: a reject / cancel reaches the customer only when this is on.
                        Forms\Components\Toggle::make('notify_customer')
                            ->label('ابعت رسالة للعميل')
                            ->helperText('لو مقفول، الحالة هتتغير من غير ما العميل يوصله رسالة الرفض أو الإلغاء.')
                            ->default(false)
                            ->dehydrated(false)
                            ->visible(fn (Forms\Get $get, $record) => in_array($get('status'), \App\Observers\InstallmentRequestObserver::QUIET_STATUSES, true)
                                && $get('status') !== $record?->status),

                        Forms\Components\View::make('filament.custom.request-activity-timeline')
                            ->label('سجل تعديلات الطلب')
                            ->columnSpanFull()
                            ->dehydrated(false)
                            ->visible(fn($record) => filled($record))
                            ->viewData([
                                'ignore_creation_logs' => true,
                            ]),
                    ];
                })
                ->columns(2),

        ]);
    }

    /**
     * The request's reason (checks_report) as the text staff read: the extension and the bot save it
     * as parts ({"aman": "...", "customer": "..."}), staff save plain text.
     */
    public static function reasonText(mixed $value): ?string
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_string($decoded)) ? $decoded : $value;
        }

        if (is_array($value)) {
            $value = implode("\n", array_filter(array_map(
                fn ($part) => is_scalar($part) ? trim((string) $part) : static::reasonText($part),
                $value,
            ), fn ($part) => filled($part)));
        }

        return filled($value) ? (string) $value : null;
    }

    // ✅ جدول العرض
    public const STATUS_LABELS = [
        'new' => 'انتظار',
        'new_request' => 'طلب جديد',
        'pending' => 'تحت الاستعلام',
        'work_check' => 'استعلام عمل',
        'approved' => 'موافقة',
        'rejected' => 'رفض',
        // Owner 2026-12-17: rejected because he has a rejected request before
        'ticket' => 'تيكت',
        'not_found' => 'لم يستدل عليه',
        'credit_rejected' => 'حالة ائتمانية مرفوضة',
        'iscore_rejected' => 'مرفوض اي سكور',
        'criminal_rejected' => 'مرفوض جنائي',
        'paused' => 'متوقف',
        'paused_aman' => 'متوقف امان',
        'edited' => 'تم التعديل',
        'transferred' => 'رد ادارة',
        'delivered' => 'استلم المكنة',
        // Owner 2026-12-07
        'delivered_elsewhere' => 'استلم من برا',
        'canceled' => 'الطلب ملغي',
    ];

    public const STATUS_COLORS = [
        'new' => 'primary',
        'new_request' => 'info',
        'pending' => 'warning',
        'work_check' => 'warning',
        'approved' => 'success',
        'rejected' => 'danger',
        'ticket' => 'warning',
        'not_found' => 'warning',
        'credit_rejected' => 'danger',
        'iscore_rejected' => 'danger',
        'criminal_rejected' => 'danger',
        'paused' => 'gray',
        'paused_aman' => 'gray',
        'edited' => 'info',
        'transferred' => 'info',
        'delivered' => 'success',
        'delivered_elsewhere' => 'gray',
        'canceled' => 'danger',
    ];

    protected static function statusColumn(): Tables\Columns\TextColumn
    {
        return Tables\Columns\TextColumn::make('status')
            ->label('الحالة')
            ->badge()
            ->color(fn ($state) => static::STATUS_COLORS[$state] ?? 'gray')
            ->formatStateUsing(fn ($state) => static::STATUS_LABELS[$state] ?? '-');
    }

    /** Owner 2026-12-30: 3 days with no action on the request, in every status - on the list only. */
    protected static function untouchedColumn(): Tables\Columns\TextColumn
    {
        return Tables\Columns\TextColumn::make('untouched')
            ->label('')
            ->badge()
            ->color('danger')
            ->icon('heroicon-m-eye-slash')
            ->state(fn (InstallmentRequest $record) => $record->isUntouched() ? 'متفتحش' : null)
            ->tooltip(fn ($state) => $state ? 'عدّى عليه '.InstallmentRequest::UNTOUCHED_DAYS.' أيام من غير أي أكشن' : null);
    }

    protected static function formFlagColumn(): Tables\Columns\TextColumn
    {
        // Dynamic Links: ⚠️ = a form upload the AI warned about; 📝 = came from the form
        return Tables\Columns\TextColumn::make('form_flag')
            ->label('')
            ->state(fn ($record) => ! $record->form_link_id ? null
                : (\App\Models\ApplicationDocument::where('application_id', $record->application_id)->where('status', 'needs_review')->exists() ? '⚠️' : '📝'))
            ->tooltip(fn ($state) => $state === '⚠️' ? 'من الفورم - فيه مستند الـ AI نبّه عليه' : ($state ? 'اتقدم من الفورم' : null));
    }

    /** The list as cards (ListDeliveries::$mode = cards): one card per request, same search, filters and actions. */
    protected static function cardColumns(): array
    {
        return [Tables\Columns\Layout\Stack::make([
            Tables\Columns\ViewColumn::make('id')
                ->view('filament.resources.deliveries.card')
                ->sortable()
                ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($q) => $q
                    ->where('installment_requests.id', $search)
                    ->orWhere('applicant_name', 'like', "%{$search}%")
                    ->orWhere('applicant_phone', 'like', "%{$search}%")
                    // owner 2026-11-10: search by national ID too (Arabic digits work)
                    ->orWhere('applicant_national_id', 'like', '%'.(self::normalizeNationalId($search) ?: $search).'%')
                    ->orWhereHas('staff', fn ($s) => $s->where('name', 'like', "%{$search}%")))),
        ])];
    }

    // ✅ جدول العرض
    public static function table(Table $table): Table
    {
        $cards = ($table->getLivewire()->mode ?? 'table') === 'cards';

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withRecentAction())
            ->paginated($cards ? [12, 24, 48, 96] : [5, 10, 25, 50, 100])
            ->contentGrid($cards ? ['md' => 2, 'xl' => 3] : null)
            // owner 2026-11-22: in the table each row carries its status (st-*), the race-track style reads it
            ->recordClasses($cards ? 'delivery-card' : fn ($record) => 'st-'.$record->status)
            ->columns($cards ? static::cardColumns() : [
                Tables\Columns\TextColumn::make('id')
                    ->label('رقم الطلب')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('applicant_name')
                    ->label('اسم العميل')
                    ->searchable(), // ✅ البحث بالاسم

                Tables\Columns\TextColumn::make('applicant_phone')
                    ->label('رقم الهاتف')
                    ->searchable(), // ✅ البحث بالهاتف

                // owner 2026-11-10: search by national ID too (Arabic digits work); hidden until shown
                Tables\Columns\TextColumn::make('applicant_national_id')
                    ->label('الرقم القومي')
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->orWhere('applicant_national_id', 'like', '%'.(self::normalizeNationalId($search) ?: $search).'%'))
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('installment_type')
                    ->label('شركة التقسيط')
                    ->sortable(),

                Tables\Columns\TextColumn::make('machine.name')
                    ->label('المكنة'),

                Tables\Columns\TextColumn::make('staff.name')
                    ->label('اسم الموظف')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('pendingStaff.name')
                    ->label('تحويل مستني موافقة')
                    ->formatStateUsing(fn ($state, $record) => $state.' (طلب '.($record->transferRequester?->name ?? '—').')')
                    ->color('danger')
                    ->visible(fn ($livewire): bool => $livewire->activeTab === 'transfers'),

                Tables\Columns\TextColumn::make('deletedBy.name')
                    ->label('محذوف بواسطة')
                    ->badge()
                    ->color('danger')
                    ->placeholder('غير محدد')
                    ->sortable()
                    ->searchable()
                    ->visible(fn ($livewire): bool => $livewire->activeTab === 'deleted'),

                Tables\Columns\TextColumn::make('deleted_at')
                    ->label('اتحذف بتاريخ')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('غير محدد')
                    ->sortable()
                    ->visible(fn ($livewire): bool => $livewire->activeTab === 'deleted'),

                static::formFlagColumn(),
                static::statusColumn(),
                static::untouchedColumn(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->dateTime('d/m/Y H:i'),
            ])

            // ✅ الفلاتر
            ->filters([
                Tables\Filters\SelectFilter::make('installment_type')
                    ->label('شركة التقسيط')
                    ->options(function () {

                        $user = Auth::user();

                        if (
                            $user &&
                            $user->isAmaanRestricted()
                        ) {
                            return $user->installmentSystems()
                                ->pluck(
                                    'installment_systems.name',
                                    'installment_systems.name'
                                )
                                ->toArray();
                        }

                        return InstallmentSystem::query()
                            ->pluck('name', 'name')
                            ->toArray();
                    }),

 Tables\Filters\SelectFilter::make('staff_id')
                    ->label('اسم الموظف')
                    ->options(fn() => [
                        '__without_staff__' => 'بدون اسم',
                    ] + static::staffFilterOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $staffId = $data['value'] ?? null;

                        if (blank($staffId)) {
                            return $query;
                        }

                        if ($staffId === '__without_staff__') {
                            return $query->whereNull('staff_id');
                        }

                        return $query->where('staff_id', $staffId);
                    }),
                // Dynamic Links: a form upload the AI warned about (needs_review)
                Tables\Filters\Filter::make('form_warning')
                    ->label('⚠️ فيه تنبيه على مستند من الفورم')
                    ->query(fn ($query) => $query->whereNotNull('form_link_id')
                        ->whereIn('application_id', \App\Models\ApplicationDocument::where('status', 'needs_review')->select('application_id'))),
                // multiple: the home page's "جديدة" opens both new statuses (طلب جديد + انتظار), owner 2026-11-18
                Tables\Filters\SelectFilter::make('status')
                    ->label('حالة الطلب')
                    ->multiple()
                    ->options(static::STATUS_LABELS),

                Tables\Filters\SelectFilter::make('work_status')
                    ->label('الحالة الوظيفية')
                    ->visible(fn (): bool => static::isHitler()) // owner 2026-12-23: hitler only
                    ->options(\App\Domain\Asfoora\RequestDraft::WORK + ['__none__' => 'غير محددة'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        '__none__' => $query->whereNull('installment_requests.work_status'),
                        default => $query->where('installment_requests.work_status', $data['value']),
                    }),

                // ⭐⭐⭐ الفلتر الجديد ⭐⭐⭐
                Tables\Filters\Filter::make('created_at_date')
                    ->label('تاريخ اليوم')
                    ->form([
                        Forms\Components\DatePicker::make('date')
                            ->label('اختر اليوم')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['date'] ?? null, function ($query, $date) {
                                return $query->whereDate('created_at', $date);
                            });
                    }),

                // Owner 2026-11-22: the home page's staff ranking numbers open the list with this on - the
                // requests that reached the employee this month, counted the same way as the ranking.
                Tables\Filters\Filter::make('reached_staff_month')
                    ->label('وصلت للموظف الشهر ده')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where(fn ($q) => \App\Filament\Widgets\StaffRequestsOverview::reachedStaffThisMonth($q))),

                // Owner 2026-11-28: the home page ranking splits this month's requests from older ones
                Tables\Filters\SelectFilter::make('request_age')
                    ->label('الطلبات')
                    ->options(['month' => 'اترفعت الشهر ده', 'old' => 'قديمة (قبل الشهر ده)'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'month' => $query->where('installment_requests.created_at', '>=', now()->startOfMonth()),
                        'old' => $query->where('installment_requests.created_at', '<', now()->startOfMonth()),
                        default => $query,
                    }),

                // A whole month (YYYY-MM) - the home page widget links here with the current month.
                Tables\Filters\Filter::make('created_month')
                    ->label('شهر التقديم')
                    ->form([
                        Forms\Components\Select::make('month')
                            ->label('شهر التقديم')
                            ->options(fn () => collect(range(0, 11))
                                ->mapWithKeys(fn ($i) => [now()->startOfMonth()->subMonths($i)->format('Y-m') => now()->startOfMonth()->subMonths($i)->locale('ar')->translatedFormat('F Y')])
                                ->all()),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (! preg_match('/^\d{4}-\d{2}$/', (string) ($data['month'] ?? ''))) {
                            return $query;
                        }

                        $start = Carbon::createFromFormat('Y-m-d', $data['month'].'-01')->startOfMonth();

                        return $query->whereBetween('installment_requests.created_at', [$start, $start->copy()->endOfMonth()]);
                    })
                    ->indicateUsing(fn (array $data) => preg_match('/^\d{4}-\d{2}$/', (string) ($data['month'] ?? ''))
                        ? 'شهر '.Carbon::createFromFormat('Y-m-d', $data['month'].'-01')->locale('ar')->translatedFormat('F Y')
                        : null),

                // Owner 2027-01-02: the home page status cards open the list on the year they count
                Tables\Filters\Filter::make('created_year')
                    ->label('سنة التقديم')
                    ->form([
                        Forms\Components\Select::make('year')
                            ->label('سنة التقديم')
                            ->options(fn () => collect(range(now()->year, 2025))->mapWithKeys(fn ($y) => [$y => (string) $y])->all()),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (! preg_match('/^\d{4}$/', (string) ($data['year'] ?? ''))) {
                            return $query;
                        }

                        $start = Carbon::create((int) $data['year'])->startOfYear();

                        return $query->whereBetween('installment_requests.created_at', [$start, $start->copy()->endOfYear()]);
                    })
                    ->indicateUsing(fn (array $data) => preg_match('/^\d{4}$/', (string) ($data['year'] ?? '')) ? 'سنة '.$data['year'] : null),
            ])



            ->defaultSort('created_at', 'desc')

            ->actions([
                Tables\Actions\ViewAction::make(),

Tables\Actions\Action::make('force_delete')
    ->label('حذف نهائي')
    ->icon('heroicon-o-trash')
    ->color('danger')
    ->visible(
        fn ($record, $livewire): bool =>
            static::isHitler()
            && $livewire->activeTab === 'deleted'
            && $record->trashed()
    )
    ->form([
        Forms\Components\TextInput::make('password')
            ->label('اكتب الباسورد بتاعك عشان تأكد الحذف النهائي')
            ->password()
            ->revealable()
            ->required()
            ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                if (! \Illuminate\Support\Facades\Hash::check((string) $value, (string) Auth::user()?->password)) {
                    $fail('الباسورد غلط، الطلب متمسحش.');
                }
            }),
    ])
    ->modalHeading('حذف الطلب نهائيًا')
    ->modalDescription(
        fn ($record) =>
            "تحذير: الطلب رقم #{$record->id} سيتم حذفه نهائيًا ولن يمكن استرجاعه."
    )
    ->modalSubmitActionLabel('حذف نهائي')
    ->action(function ($record): void {

        abort_unless(
            static::isHitler(),
            403
        );

        abort_unless(
            $record->trashed(),
            403
        );

        $record->forceDelete();

        Notification::make()
            ->title('تم الحذف النهائي')
            ->body(
                "تم حذف الطلب رقم #{$record->id} نهائيًا."
            )
            ->success()
            ->send();
    }),
    
   Tables\Actions\Action::make('restore')
    ->label('استرجاع')
    ->icon('heroicon-o-arrow-uturn-left')
    ->color('success')
    ->visible(
        fn ($record, $livewire): bool =>
            static::isHitler()
            && $livewire->activeTab === 'deleted'
            && $record->trashed()
    )
    ->requiresConfirmation()
    ->modalHeading('استرجاع الطلب')
    ->modalDescription(
        fn ($record) =>
            "هل تريد استرجاع الطلب رقم #{$record->id}؟"
    )
    ->modalSubmitActionLabel('استرجاع')
    ->action(function ($record): void {

        abort_unless(
            static::isHitler(),
            403
        );

        abort_unless(
            $record->trashed(),
            403
        );

        $record->restore();

        $record->update([
            'deleted_by' => null,
        ]);

        Notification::make()
            ->title('تم استرجاع الطلب')
            ->body(
                "تم استرجاع الطلب رقم #{$record->id} بنجاح."
            )
            ->success()
            ->send();
    }),
              Tables\Actions\Action::make('request_transfer')
    ->label('تحويل الطلب')
    ->icon('heroicon-o-arrow-path')
    ->visible(fn() => Auth::user()->is_admin || Auth::user()->is_super_admin)

    ->form([
        Forms\Components\Select::make('new_staff_id')
            ->label('تحويل إلى')
            ->options(
                fn() => Staff::query()
                    ->pluck('name', 'id')
                    ->toArray()
            )
            ->searchable()
            ->preload()
            ->required(),
    ])

    ->requiresConfirmation()
    ->modalHeading('تحويل الطلب')
    ->modalDescription('سيتم تحويل الطلب مباشرة إلى الموظف المحدد.')
    ->modalSubmitActionLabel('تأكيد التحويل')

    ->action(function ($record, array $data) {

        $user = Auth::user();

        abort_unless($user && ($user->is_admin || $user->is_super_admin), 403);

        $newStaff = Staff::findOrFail($data['new_staff_id']);
        $oldStaffName = $record->staff?->name ?? 'غير محدد';

        if (\App\Domain\Applications\RequestTransfer::move($record, $newStaff, $user) === 'asked') {
            Notification::make()
                ->title('مستني موافقة هتلر')
                ->body("الطلب #{$record->id} ".($record->isParked() ? 'مركون في حساب «'.$oldStaffName.'»' : 'بتاع هتلر')."، اتبعت لهتلر إشعار إنك عايز تحوله لـ {$newStaff->name}. هيتحول أول ما يوافق.")
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('تم تحويل الطلب بنجاح')
            ->body("تم تحويل الطلب رقم {$record->id} من {$oldStaffName} إلى {$newStaff->name}")
            ->success()
            ->send();
    }),

                // Owner's requests: a transfer someone asked for waits for his OK.
                Tables\Actions\Action::make('approve_transfer')
                    ->label(fn ($record) => 'موافقة على التحويل لـ '.($record->pendingStaff?->name ?? '—'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn ($record) => static::isHitler() && \App\Domain\Applications\RequestTransfer::isWaiting($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => ($record->transferRequester?->name ?? 'حد').' عايز ياخد الطلب #'.$record->id)
                    ->modalDescription(fn ($record) => 'هيتحول لـ '.($record->pendingStaff?->name ?? '—').'. موافق؟')
                    ->modalSubmitActionLabel('موافق')
                    ->action(function ($record) {
                        \App\Domain\Applications\RequestTransfer::approve($record, Auth::user());
                        Notification::make()->title('الطلب اتحول')->success()->send();
                    }),

                Tables\Actions\Action::make('reject_transfer')
                    ->label('رفض التحويل')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn ($record) => static::isHitler() && \App\Domain\Applications\RequestTransfer::isWaiting($record))
                    ->requiresConfirmation()
                    ->modalHeading('رفض التحويل')
                    ->modalSubmitActionLabel('ارفض')
                    ->action(function ($record) {
                        \App\Domain\Applications\RequestTransfer::reject($record, Auth::user());
                        Notification::make()->title('اترفض، والطلب فضل معاك')->success()->send();
                    }),

                Tables\Actions\Action::make('edit_guarded')
                    ->label('تعديل')
                    ->icon('heroicon-o-pencil-square')

                    ->modalHeading('لا يمكن تعديل الطلب')
                    ->modalDescription('الطلب متوقف وعدّى عليه 48 ساعة، لازم ترجع للتيم ليدر بتاعك عشان يفتحه/يعدله.')
                    ->modalSubmitActionLabel('تمام')
                    ->modalCancelAction(false)

                    ->action(function ($record, $livewire) {

                        // ❌ لو مش admin ومقفول → افتح المودال
                        if (!static::isAdminOrSuperAdmin() && static::isLocked($record)) {
                            return;
                        }

                        // ✅ غير كده يدخل على التعديل
                        $livewire->redirect(static::getUrl('edit', ['record' => $record]));
                    })

                    // ⭐ إخفاء المودال للأدمن ⭐
                    ->modalHidden(
                        fn($record) =>
                        static::isAdminOrSuperAdmin() || !static::isLocked($record)
                    ),
            ])

            ->bulkActions([
                Tables\Actions\BulkAction::make('bulk_request_transfer')
    ->label('تحويل الطلبات المحددة')
    ->icon('heroicon-o-arrow-path')
    ->color('warning')
    ->visible(
        fn() =>
        Auth::user()->is_admin ||
        Auth::user()->is_super_admin
    )

    ->form([
        Forms\Components\Select::make('new_staff_id')
            ->label('تحويل إلى')
            ->options(
                fn() => Staff::query()
                    ->pluck('name', 'id')
                    ->toArray()
            )
            ->searchable()
            ->preload()
            ->required(),
    ])

    ->requiresConfirmation()
    ->modalHeading('تحويل الطلبات المحددة')
    ->modalDescription(
        'سيتم تحويل جميع الطلبات المحددة مباشرة إلى الموظف المختار.'
    )
    ->modalSubmitActionLabel('تأكيد التحويل')

    ->action(function ($records, array $data): void {

        $user = Auth::user();

        // حماية إضافية
        abort_unless(
            $user &&
            (
                $user->is_admin ||
                $user->is_super_admin
            ),
            403
        );

        $newStaff = Staff::findOrFail($data['new_staff_id']);

        $results = \Illuminate\Support\Facades\DB::transaction(
            fn () => $records->map(fn ($record) => \App\Domain\Applications\RequestTransfer::move($record, $newStaff, $user))
        );

        $moved = $results->filter(fn ($r) => $r === 'moved')->count();
        $asked = $results->filter(fn ($r) => $r === 'asked')->count();

        if ($asked > 0) {
            Notification::make()
                ->title("{$asked} طلب مستني موافقة هتلر")
                ->body('دي طلبات هتلر أو طلبات مركونة (متوقف / مرفوض / موافقه)، اتبعت لهتلر إشعار وهتتحول أول ما يوافق.')
                ->warning()
                ->send();
        }

        if ($moved > 0) {
            Notification::make()
                ->title("تم تحويل {$moved} طلب بنجاح")
                ->body("تم تحويل الطلبات مباشرة إلى {$newStaff->name}")
                ->success()
                ->send();
        }
    })

    ->deselectRecordsAfterCompletion(),

               // Owner 2026-11-18: change the status of the selected requests at once (e.g. انتظار -> طلب جديد).
               // One by one through the model, so the activity log and the customer's status message run.
               Tables\Actions\BulkAction::make('bulk_change_status')
    ->label('غيّر حالة الطلبات')
    ->icon('heroicon-o-arrow-path-rounded-square')
    ->color('primary')
    ->visible(fn (): bool => (bool) (Auth::user()?->is_hitler || Auth::user()?->is_admin || Auth::user()?->is_super_admin))
    ->form([
        Forms\Components\Select::make('status')
            ->label('الحالة الجديدة')
            ->options(static::STATUS_LABELS)
            ->default('new_request')
            ->live()
            ->required(),
        // Owner 2026-12-11: a reject / cancel reaches the customers only when this is on.
        Forms\Components\Toggle::make('notify_customer')
            ->label('ابعت رسالة للعملا')
            ->default(false)
            ->visible(fn (Forms\Get $get) => in_array($get('status'), \App\Observers\InstallmentRequestObserver::QUIET_STATUSES, true)),
    ])
    ->modalHeading('تغيير حالة الطلبات المحددة')
    ->modalSubmitActionLabel('غيّر')
    ->action(function ($records, array $data): void {
        $changed = 0;
        $noAmanRef = [];

        foreach ($records as $record) {
            if ($record->trashed() || $record->status === $data['status']) {
                continue;
            }

            // Owner 2026-12-30: each needs its own Aman number, written on the request itself
            if (blank($record->aman_ref) && InstallmentRequest::needsAmanRef($record, $data['status'], $record->installment_type)) {
                $noAmanRef[] = $record->id;

                continue;
            }

            $record->notifyCustomer = (bool) ($data['notify_customer'] ?? false);
            $record->update(['status' => $data['status']]);
            $changed++;
        }

        if ($noAmanRef !== []) {
            Notification::make()
                ->title(count($noAmanRef).' طلب ما اتحوّلش: ناقص رقم طلب أمان')
                ->body('افتح كل طلب واكتب الرقم: '.implode('، ', $noAmanRef))
                ->warning()
                ->persistent()
                ->send();
        }

        Notification::make()
            ->title("اتغيّرت حالة {$changed} طلب إلى \"".(static::STATUS_LABELS[$data['status']] ?? $data['status']).'"')
            ->success()
            ->send();
    })
    ->deselectRecordsAfterCompletion(),

               Tables\Actions\BulkAction::make('send_to_deleted')
    ->label('إرسال للمحذوفات')
    ->icon('heroicon-o-trash')
    ->color('danger')
    ->requiresConfirmation()
    ->modalHeading('إرسال الطلبات للمحذوفات')
    ->modalDescription(
        'سيتم نقل الطلبات المحددة إلى الطلبات المحذوفة لمراجعتها.'
    )
    ->modalSubmitActionLabel('تأكيد')
    ->action(function ($records): void {

        $user = Auth::user();

        foreach ($records as $record) {

            if ($record->trashed()) {
                continue;
            }

            $record->update([
                'deleted_by' => $user->id,
            ]);

            $record->delete();
        }

        Notification::make()
            ->title('تم نقل الطلبات للمحذوفات')
            ->body(
                "تم نقل {$records->count()} طلب إلى قائمة المحذوفات."
            )
            ->success()
            ->send();
    })
    ->deselectRecordsAfterCompletion(),
            ]);
    }


    /** Legacy single-guarantor column => its key inside a repeater row. */
    private const GUARANTOR_COLUMNS = [
        'guarantor_name' => 'name',
        'guarantor_phone' => 'phone',
        'guarantor_id_image' => 'guarantor_id_image',
        'guarantor_id_back_image' => 'guarantor_id_back_image',
    ];

    /**
     * The repeater's rows for a stored request. The bot and the website form write the single
     * columns, so they win on the first row; on حالا the list is what staff edited, so it wins.
     */
    public static function guarantorRows(array $data): array
    {
        $rows = $data['guarantors'] ?? [];
        $rows = is_string($rows) ? json_decode($rows, true) : $rows;
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
        $listWins = ($data['installment_type'] ?? null) === 'حالا';
        $first = $rows[0] ?? [];

        foreach (self::GUARANTOR_COLUMNS as $column => $key) {
            if (filled($data[$column] ?? null) && (! $listWins || blank($first[$key] ?? null))) {
                $first[$key] = $data[$column];
            }
        }

        if ($first !== []) {
            $rows[0] = $first;
        }

        return $rows;
    }

    /** Keeps the single-guarantor columns equal to the first row, for everything that reads them. */
    public static function withGuarantorColumns(array $data): array
    {
        if (! array_key_exists('guarantors', $data)) {
            return $data;
        }

        $rows = array_values(array_filter(
            (array) $data['guarantors'],
            fn ($row) => is_array($row) && array_filter($row, fn ($value) => filled($value)) !== [],
        ));
        $data['guarantors'] = $rows;

        foreach (self::GUARANTOR_COLUMNS as $column => $key) {
            $data[$column] = $rows[0][$key] ?? null;
        }

        if ($rows === []) {
            $data['guarantor_national_id'] = null;
            $data['guarantor_birthdate'] = null;
            $data['guarantor_age_ok'] = false;
        }

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDeliveries::route('/'),
            'create' => Pages\CreateDelivery::route('/create'),
            'transfer-log' => Pages\TransferLog::route('/transfer-log'),
            'edit' => Pages\EditDelivery::route('/{record}/edit'),
        ];
    }

    public static function canViewAny(): bool
    {
        if (($allowed = static::roleAllows('view')) !== null) {
            return $allowed;
        }

        return true;
    }
}
