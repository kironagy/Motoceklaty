<?php

namespace App\Filament\Resources\DeliveryResource\Pages;

use App\Filament\Resources\DeliveryResource;
use App\Models\InstallmentRequest;
use App\Models\Notification;
use App\Models\Staff;
use App\Services\PushNotificationService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditDelivery extends EditRecord
{
    protected static string $resource = DeliveryResource::class;

    public function getTitle(): string
    {
        // the number sits in a left-to-right isolate so it reads "#6198", not "6198#"
        return 'تعديل طلب ' . "\u{2066}#" . $this->record->id . "\u{2069}";
    }
  protected function getHeaderActions(): array
{
    return [

        Actions\DeleteAction::make()
            ->label('إرسال للحذف')
            ->modalHeading('إرسال الطلب إلى الطلبات المحذوفة')
            ->modalDescription(
                'الطلب لن يتم حذفه نهائيًا. سيتم نقله إلى الطلبات المحذوفة لمراجعة من هتلر.'
            )
            ->modalSubmitActionLabel('تأكيد الحذف')
            ->before(function ($record, Actions\DeleteAction $action) {

                // ممنوع أي حد يعمل حذف نهائي من هنا
                if ($record->trashed()) {
                    $action->halt();
                    return;
                }

                // تسجيل الشخص الذي طلب الحذف
                $record->deleted_by = Auth::id();
                $record->save();
            }),
    ];
}

    /** A file path in the shape a FileUpload keeps its state: [key => path], or [] for none. */
    public static function uploadState($path): array
    {
        if (is_array($path)) {
            return $path;
        }

        return filled($path) ? [(string) \Illuminate\Support\Str::uuid() => (string) $path] : [];
    }

    private function normalizeSingleFile($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (json_last_error() === JSON_ERROR_NONE) {
                return $this->normalizeSingleFile($decoded);
            }

            return $value;
        }

        if (is_array($value)) {
            if (isset($value['id'])) {
                return $this->normalizeSingleFile($value['id']);
            }

            if (isset($value['path'])) {
                return $this->normalizeSingleFile($value['path']);
            }

            if (isset($value['name'])) {
                return $this->normalizeSingleFile($value['name']);
            }

            return $this->normalizeSingleFile(reset($value));
        }

        return null;
    }

    public function mount($record): void
    {
        parent::mount($record);

        Notification::where('user_id', Auth::id())
            ->where('message', 'LIKE', '%' . $record . '%')
            ->update(['is_read' => true]);

        $this->dispatch('refresh-bell');
    }



    /**
     * بعض الطلبات القديمة (وطلبات الواتساب) متسجل فيها أرقام بصيغة غير نظيفة
     * زي "+20 10 6622..." أو رقمين مفصولين بـ "/". لو سبناها زي ما هي،
     * أي حفظ — حتى لو تغيير الحالة بس — بيفشل في الـ validation.
     * فبننضّفها وإحنا بنملأ الفورم.
     */

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $rawPhone = $data['applicant_phone'] ?? null;
        $normalizedPhone = DeliveryResource::normalizePhoneForForm($rawPhone);
        $fixed = [];

        if ($normalizedPhone !== null && (string) $rawPhone !== $normalizedPhone) {
            // لو كان فيه رقم تاني مدفون في نفس الخانة، نحاول ننقله لخانة الرقم الثاني.
            $secondary = DeliveryResource::extractSecondaryPhone($rawPhone);

            if (
                $secondary !== null &&
                blank($data['applicant_phone_2'] ?? null) &&
                ! InstallmentRequest::where('applicant_phone_2', $secondary)
                    ->whereKeyNot($this->record->getKey())
                    ->exists()
            ) {
                $data['applicant_phone_2'] = $secondary;
            }

            $data['applicant_phone'] = $normalizedPhone;
            $fixed[] = 'رقم الهاتف';
        }

        $rawPhone2 = $data['applicant_phone_2'] ?? null;
        $normalizedPhone2 = DeliveryResource::normalizePhoneForForm($rawPhone2);

        if (filled($rawPhone2) && (string) $rawPhone2 !== (string) $normalizedPhone2) {
            $data['applicant_phone_2'] = $normalizedPhone2;
            $fixed[] = 'رقم الهاتف الثاني';
        }

        $rawNid = $data['applicant_national_id'] ?? null;
        $normalizedNid = DeliveryResource::normalizeNationalIdForForm($rawNid);

        if (filled($rawNid) && (string) $rawNid !== (string) $normalizedNid) {
            $data['applicant_national_id'] = $normalizedNid;
            $fixed[] = 'الرقم القومي';
        }

        // Owner 2026-11-23: a reason saved as parts ({"aman": ...}, {"customer": ...}) showed "[object Object]"
        $data['checks_report'] = DeliveryResource::reasonText($data['checks_report'] ?? null);

        $data['guarantors'] = DeliveryResource::guarantorRows($data);

        if ($fixed !== []) {
            \Filament\Notifications\Notification::make()
                ->title('تم تصحيح صيغة: ' . implode(' + ', $fixed))
                ->body('راجع القيم قبل الحفظ.')
                ->warning()
                ->send();
        }

        return $data;
    }

    /**
     * Status is the admins' - except a new bot request an employee makes «انتظار» (owner 2026-11-26, 2026-12-13),
     * and an employee's own request he cancels or makes «انتظار» / «تم التعديل» (owner 2026-12-06, 2026-12-13, 2026-12-26).
     */
    public static function maySetStatus(\App\Models\InstallmentRequest $record, string $status): bool
    {
        $actor = \App\Models\InstallmentRequest::currentActor();

        return (bool) $actor?->is_admin
            // Owner 2026-12-13: «طلب جديد» is the admins' now. Owner 2026-12-26: his own request to «تم التعديل» too.
            || ($record->isBotIntakeHold() && $status === 'new')
            || ($actor && (int) $record->staff_id === (int) $actor->id && in_array($status, ['new', 'edited', 'canceled'], true));
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = Auth::user();
        $record = $this->record;

        // Status is the admins' - except a new bot request an employee makes «طلب جديد» (owner 2026-11-26).
        if (array_key_exists('status', $data) && ! self::maySetStatus($record, (string) $data['status'])) {
            $data['status'] = $record->status;
        }

        $singleFileFields = [
            'price_offer_image',
            'applicant_id_image',
            'applicant_id_back_image',
            'medical_card_image',
            'selfie_image',
            'guarantor_id_image',
            'guarantor_id_back_image',
            'salary_slip_file',
            'pension_statement_file',
            'commercial_reg_file',
            'tax_card_file',
            'utility_receipt_file',
        ];

        foreach ($singleFileFields as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->normalizeSingleFile($data[$field]);
            }
        }

        if (
            array_key_exists('staff_id', $data) &&
            $data['staff_id'] != $record->staff_id &&
            ! $record->canBeReassignedBy($user)
        ) {
            $data['staff_id'] = $record->staff_id;

            \Filament\Notifications\Notification::make()
                ->title('ممنوع التحويل')
                ->body(($record->isParked() ? 'ده طلب مركون في حساب «'.$record->staff?->name.'»' : 'ده طلب هتلر').'، محدش يقدر يسحبه غير هتلر. باقي التعديلات اتحفظت.')
                ->danger()
                ->send();
        }

        // لو أدمن (مش سوبر أدمن) غيّر الموظف، يبعت طلب تحويل للمسؤولين فقط.
        if (
            $user->is_admin &&
            ! $user->is_super_admin &&
            $data['staff_id'] != $record->staff_id
        ) {
            $record->update([
                'pending_staff_id' => $data['staff_id'],
                'transfer_requested_by' => $user->id,
                'transfer_requested_at' => now(),
            ]);

            $newStaff = Staff::find($data['staff_id']);
            $superAdmins = Staff::where('is_super_admin', 1)->get();
            $push = app(PushNotificationService::class);
            $notificationUrl = DeliveryResource::getUrl('edit', [
                'record' => $record,
            ]);

            foreach ($superAdmins as $admin) {
                $title = 'طلب تحويل جديد';
                $message = "{$user->name} عايز يحول الطلب رقم {$record->id} من {$record->staff->name} إلى {$newStaff->name}";

                Notification::create([
                    'user_id' => $admin->id,
                    'title' => $title,
                    'message' => $message,
                    'type' => 'transfer_request',
                    'data' => json_encode([
                        'request_id' => $record->id,
                    ]),
                    'is_read' => false,
                ]);

                $push->sendToUser(
                    userId: $admin->id,
                    title: $title,
                    body: $message,
                    url: $notificationUrl,
                    tag: 'transfer-request-' . $record->id,
                );
            }

            // يرجع الموظف القديم لكي لا يتم التحويل إلا بعد الموافقة.
            $data['staff_id'] = $record->staff_id;

            \Filament\Notifications\Notification::make()
                ->title('تم إرسال طلب التحويل للتيم ليدر')
                ->info()
                ->send();
        }
    unset($data['request_type']);
    $data = DeliveryResource::withGuarantorColumns($data);
    // Requests from the website form or the bot store the address as free text only,
    // so an empty structured build must not wipe it.
    $fullAddress = DeliveryResource::buildFullAddressFromData($data);
    if ($fullAddress !== '') {
        $data['applicant_address'] = $fullAddress;
    }

    $workAddress = DeliveryResource::buildWorkAddressFromData($data);
    if ($workAddress !== '') {
        $data['work_address'] = $workAddress;
    }

        return $data;
    }

    protected function beforeSave(): void
    {
        $old = $this->record->getOriginal();
        $new = $this->data;
        $changes = [];

        $clean = function ($value) {
            if (is_null($value)) {
                return null;
            }

            if (is_array($value)) {
                if (isset($value['id'])) {
                    return trim($value['id']);
                }

                if (isset($value['name'])) {
                    return trim($value['name']);
                }

                if (isset($value['path'])) {
                    return trim($value['path']);
                }

                ksort($value);

                return trim(json_encode($value));
            }

            if (is_string($value)) {
                return trim(preg_replace('/\s+/u', '', $value));
            }

            if (is_numeric($value)) {
                return (string) $value;
            }

            return $value;
        };

        $normalizeFile = function ($value) {
            if (! $value) {
                return null;
            }

            if (is_array($value)) {
                if (isset($value['name'])) {
                    return 'installments/price_offers/' . $value['name'];
                }

                if (isset($value['id'])) {
                    return $value['id'];
                }
            }

            return $value;
        };

        $oldPrice = $normalizeFile($old['price_offer_image'] ?? null);
        $newPrice = $normalizeFile($new['price_offer_image'] ?? null);

        // Owner 2026-12-14 (#7466 gave 500 after a save): the form keeps an upload as a list
        // [key => path]; a bare path left here broke the page the moment it re-rendered.
        $this->data['price_offer_image'] = self::uploadState($newPrice);

        $priceChanged = false;

        if ($clean($oldPrice) === $clean($newPrice)) {
            $priceChanged = false;
        } elseif (! $newPrice && $oldPrice) {
            $priceChanged = true;
        } elseif (
            isset($new['price_offer_image']) &&
            is_array($new['price_offer_image']) &&
            isset($new['price_offer_image']['name']) &&
            $new['price_offer_image']['name'] !== ''
        ) {
            $priceChanged = true;
        }

        if ($priceChanged) {
            $changes[] = 'عرض السعر';
        }

        $fieldNames = [
            'installment_type' => 'نوع النظام',
            'months' => 'عدد الشهور',
            'applicant_name' => 'اسم العميل',
            'applicant_phone' => 'رقم العميل',
            'applicant_address' => 'العنوان',
            'applicant_national_id' => 'رقم بطاقة العميل',
            'deposit' => 'المقدم',
            'work_status' => 'الحالة الوظيفية',
            'work_address' => 'عنوان العمل',
            'salary_amount' => 'المرتب',
            'pension_amount' => 'المعاش',
            'machine_id' => 'المكنة',
            'edit_reason' => 'سبب التعديل',
        ];

        foreach ($fieldNames as $field => $label) {
            $oldValue = $clean($old[$field] ?? null);
            $newValue = $clean($new[$field] ?? ($this->record->{$field} ?? null));

            if ($oldValue !== $newValue) {
                $changes[] = $label;
            }
        }

        $guarantorText = fn (array $rows) => json_encode(array_map(
            fn ($row) => array_map(
                fn ($key) => (string) $this->normalizeSingleFile($row[$key] ?? null),
                ['name', 'phone', 'address', 'guarantor_id_image', 'guarantor_id_back_image'],
            ),
            array_values($rows),
        ));

        if (array_key_exists('guarantors', $new) && $guarantorText(DeliveryResource::guarantorRows($old)) !== $guarantorText((array) $new['guarantors'])) {
            $changes[] = 'بيانات الضامن';
        }

        $newStatus = $new['status'] ?? $this->record->status;
        $newReason = $new['checks_report'] ?? $this->record->checks_report;

        // Status is the admins' - except a new bot request an employee makes «طلب جديد» (owner 2026-11-26).
        if (! self::maySetStatus($this->record, (string) $newStatus)) {
            $newStatus = $old['status'] ?? $this->record->status;
        }

        $statusChanged = $clean($old['status'] ?? null) !== $clean($newStatus);
        // compared as the text the form shows, so a reason saved as parts isn't "changed" by every save
        $reasonChanged = $clean(DeliveryResource::reasonText($old['checks_report'] ?? null)) !== $clean(DeliveryResource::reasonText($newReason));

        if ($statusChanged) {
            $changes[] = 'حالة الطلب';
            $this->record->status = $newStatus;
        }

        if ($reasonChanged) {
            $changes[] = 'سبب الطلب';
            $this->record->checks_report = $newReason;
        }

        $changes = array_filter(array_unique($changes));

        if (empty($changes)) {
            return;
        }

        $this->record->status_updated_at = now();
        $this->record->status_updated_by = Auth::id();
        // Owner 2026-12-11: a reject / cancel tells the customer only when «ابعت رسالة للعميل» is on
        $this->record->notifyCustomer = (bool) ($this->data['notify_customer'] ?? false);

        $changesList = implode(' + ', $changes);
        $authId = Auth::id();
        $authName = Auth::user()->name;
        $push = app(PushNotificationService::class);
        $notificationUrl = DeliveryResource::getUrl('edit', [
            'record' => $this->record,
        ]);

        $admins = Staff::where('is_admin', true)
            ->where('id', '!=', $authId)
            ->pluck('id');

        // الموظف المسؤول عن الطلب.
        if ($this->record->staff_id && $this->record->staff_id != $authId) {
            $title = "تعديل على الطلب رقم {$this->record->id}";
            $message = "تم تعديل: {$changesList} في الطلب رقم {$this->record->id}.";

            Notification::create([
                'user_id' => $this->record->staff_id,
                'title' => $title,
                'message' => $message,
                'is_read' => false,
            ]);

            $push->sendToUser(
                userId: $this->record->staff_id,
                title: $title,
                body: $message,
                url: $notificationUrl,
                tag: 'delivery-' . $this->record->id,
            );
        }

        // الأدمن.
        foreach ($admins as $adminId) {
            $title = "تعديل على الطلب رقم {$this->record->id}";
            $message = "تم تعديل: {$changesList} في الطلب رقم {$this->record->id} من قبل {$authName}.";

            Notification::create([
                'user_id' => $adminId,
                'title' => $title,
                'message' => $message,
                'is_read' => false,
            ]);

            $push->sendToUser(
                userId: $adminId,
                title: $title,
                body: $message,
                url: $notificationUrl,
                tag: 'delivery-' . $this->record->id,
            );
        }

        // الشخص الذي قام بالتعديل.
        $selfTitle = "قمت بتعديل الطلب رقم {$this->record->id}";
        $selfMessage = "لقد قمت بتعديل: {$changesList} في الطلب رقم {$this->record->id}.";

        Notification::create([
            'user_id' => $authId,
            'title' => $selfTitle,
            'message' => $selfMessage,
            'is_read' => false,
        ]);

        $push->sendToUser(
            userId: $authId,
            title: $selfTitle,
            body: $selfMessage,
            url: $notificationUrl,
            tag: 'delivery-' . $this->record->id,
        );
    }
}
