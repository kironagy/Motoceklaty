<?php

namespace App\Filament\Resources\DeliveryResource\Pages;

use App\Filament\Resources\DeliveryResource;
use App\Models\InstallmentRequest;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListDeliveries extends ListRecords
{
    protected static string $resource = DeliveryResource::class;

    /** cards | table - like the attendance page; the last choice is remembered for the session. */
    #[Url(as: 'view')]
    public string $mode = '';

    public function mount(): void
    {
        if (! in_array($this->mode, ['cards', 'table'], true)) {
            $this->mode = session('deliveries_view', 'table');
        }

        session(['deliveries_view' => $this->mode]);

        parent::mount();

        $this->openTransferLog();
    }

    /** The "لوج التحويل" tab is its own page (one row per transfer, not per request). */
    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();
        $this->openTransferLog();
    }

    private function openTransferLog(): void
    {
        if ($this->activeTab === 'transfer_log' && $this->isHitler()) {
            $this->redirect(DeliveryResource::getUrl('transfer-log'));
        }
    }

    protected function viewSwitch(string $mode, string $label, string $icon): Actions\Action
    {
        return Actions\Action::make('view_'.$mode)
            ->label($label)
            ->icon($icon)
            ->color(fn () => $this->mode === $mode ? 'primary' : 'gray')
            ->outlined(fn () => $this->mode !== $mode)
            ->url(fn () => DeliveryResource::getUrl('index', ['view' => $mode, 'activeTab' => $this->activeTab]));
    }

    /**
     * ============================================================
     * TABS
     * ============================================================
     */
   public function getTabs(): array
{
    $tabs = [

        // Owner 2026-11-19: what the dashboard status cards count (every request but the fake ones),
        // so a card opens on the same requests it counted.
        'real' => Tab::make('كل الطلبات')
            ->icon('heroicon-o-squares-2x2')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('request_type', '!=', 'fake')),

        /*
        |--------------------------------------------------------------------------
        | الطلبات الأساسية
        |--------------------------------------------------------------------------
        */
        'normal' => Tab::make('الطلبات الأساسية')
            ->icon('heroicon-o-clipboard-document-list')
            ->badge(
                fn (): int => $this->getRequestTypeCount('normal')
            )
            ->modifyQueryUsing(
                fn (Builder $query): Builder =>
                    $query->where('request_type', 'normal')
            ),

        /*
        |--------------------------------------------------------------------------
        | طلبات فيك
        |--------------------------------------------------------------------------
        */
        'fake' => Tab::make('طلبات فيك')
            ->icon('heroicon-o-document-duplicate')
            ->badge(
                fn (): int => $this->getRequestTypeCount('fake')
            )
            ->modifyQueryUsing(
                fn (Builder $query): Builder =>
                    $query->where('request_type', 'fake')
            ),

        /*
        |--------------------------------------------------------------------------
        | طلبات البوت - اللي اتقدمت من بوت الواتساب
        |--------------------------------------------------------------------------
        */
        'bot' => Tab::make('طلبات بوت')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->badge(
                fn (): int => $this->getRequestTypeCount('bot')
            )
            ->modifyQueryUsing(
                fn (Builder $query): Builder =>
                    $query->where('request_type', 'bot')
            ),
    ];

    // موظف أمان (موظف شركة) مايشوفش طلبات الفيك خالص
    if (DeliveryResource::isCompanyEmployee()) {
        unset($tabs['fake']);
    }

    /*
    |--------------------------------------------------------------------------
    | الطلبات المحذوفة - هتلر فقط
    |--------------------------------------------------------------------------
    */
    if ($this->isHitler()) {

        // Transfers of the owner's requests waiting for his OK.
        $tabs['transfers'] = Tab::make('طلبات التحويل')
            ->icon('heroicon-o-arrow-path')
            ->badge(fn (): int => DeliveryResource::getEloquentQuery()->whereNotNull('pending_staff_id')->whereNotNull('transfer_requested_by')->count())
            ->badgeColor('danger')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNotNull('pending_staff_id')->whereNotNull('transfer_requested_by'));

        // Owner 2026-11-19: opens the transfer log page (see updatedActiveTab).
        $tabs['transfer_log'] = Tab::make('لوج التحويل')
            ->icon('heroicon-o-arrows-right-left');

        $tabs['deleted'] = Tab::make('الطلبات المحذوفة')
            ->icon('heroicon-o-trash')
            ->badge(
                fn (): int => $this->getDeletedRequestsCount()
            )
            ->modifyQueryUsing(
                fn (Builder $query): Builder =>
                    $query
                        ->withTrashed()
                        ->whereNotNull('installment_requests.deleted_at')
            );
    }

    return $tabs;
}



protected function isHitler(): bool
{
    return (bool) (
        auth()->user()?->is_hitler
    );
}




protected function getDeletedRequestsCount(): int
{
    return DeliveryResource::getEloquentQuery()
        ->withTrashed()
        ->whereNotNull('installment_requests.deleted_at')
        ->count();
}



    /**
     * ============================================================
     * DEFAULT TAB
     * ============================================================
     */
    public function getDefaultActiveTab(): string|int|null
    {
        // Owner 2026-12-01: «ام يونس طلبات الشهر اللي فات مبقتش تظهرلها» - all 122 of her November
        // requests came from her bot, and the page opened on «الطلبات الأساسية» (typed by hand only)
        return 'real';
    }

    /**
     * ============================================================
     * COUNT
     * ============================================================
     */
    protected function getRequestTypeCount(string $type): int
    {
        return DeliveryResource::getEloquentQuery()
            ->where('request_type', $type)
            ->count();
    }

    /**
     * ============================================================
     * HEADER ACTIONS
     * ============================================================
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->viewSwitch('cards', 'كاردات', 'heroicon-o-squares-2x2'),
            $this->viewSwitch('table', 'جدول', 'heroicon-o-table-cells'),


            Actions\Action::make('new_installment_request')

                // طلبات البوت بتتعمل من البوت نفسه بس
                ->hidden(fn (): bool => $this->activeTab === 'bot')

                /*
                |--------------------------------------------------------------------------
                | Button Label
                |--------------------------------------------------------------------------
                */
                ->label(
                    fn (): string =>
                        $this->isFakeTab()
                            ? 'إضافة طلب فيك'
                            : 'إضافة طلب جديد'
                )

                ->icon('heroicon-o-plus')

                /*
                |--------------------------------------------------------------------------
                | Modal Heading
                |--------------------------------------------------------------------------
                */
                ->modalHeading(
                    fn (): string =>
                        $this->isFakeTab()
                            ? 'إضافة طلب فيك'
                            : 'إضافة طلب جديد'
                )

                /*
                |--------------------------------------------------------------------------
                | Modal Description
                |--------------------------------------------------------------------------
                */
                ->modalDescription(
                    fn (): string =>
                        $this->isFakeTab()
                            ? 'اكتب الرقم القومي للعميل لإنشاء طلب فيك.'
                            : 'اكتب الرقم القومي للعميل للتأكد أنه غير مسجل قبل ذلك.'
                )

                ->modalSubmitActionLabel('متابعة')

                /*
                |--------------------------------------------------------------------------
                | FORM
                |--------------------------------------------------------------------------
                */
                ->form([

                    TextInput::make('applicant_national_id')
                        ->label('الرقم القومي')
                        ->required()
                        ->minLength(14)
                        ->maxLength(14)
                        ->placeholder('مثال: 29001011234567')
                        ->helperText('لازم 14 رقم.')

                        ->rule('regex:/^\d{14}$/')

                        ->validationMessages([
                            'required' => 'الرقم القومي مطلوب.',
                            'regex' => 'الرقم القومي يجب أن يكون 14 رقمًا بالضبط.',
                            'min' => 'الرقم القومي يجب أن يكون 14 رقمًا.',
                            'max' => 'الرقم القومي يجب أن يكون 14 رقمًا.',
                        ]),
                ])

                /*
                |--------------------------------------------------------------------------
                | ACTION
                |--------------------------------------------------------------------------
                */
                ->action(function (array $data): void {

                    /*
                    |--------------------------------------------------------------------------
                    | مهم جدًا
                    |--------------------------------------------------------------------------
                    |
                    | Filament عندك بيستخدم:
                    |
                    | ?activeTab=fake
                    |
                    |--------------------------------------------------------------------------
                    */
                    $isFake = $this->isFakeTab();

                    /*
                    |--------------------------------------------------------------------------
                    | NATIONAL ID
                    |--------------------------------------------------------------------------
                    */

                    $nid = $data['applicant_national_id'] ?? '';

                    /*
                    | تحويل الأرقام العربية والهندية
                    */
                    $nid = str_replace(
                        [
                            '٠',
                            '١',
                            '٢',
                            '٣',
                            '٤',
                            '٥',
                            '٦',
                            '٧',
                            '٨',
                            '٩',

                            '۰',
                            '۱',
                            '۲',
                            '۳',
                            '۴',
                            '۵',
                            '۶',
                            '۷',
                            '۸',
                            '۹',
                        ],
                        [
                            '0',
                            '1',
                            '2',
                            '3',
                            '4',
                            '5',
                            '6',
                            '7',
                            '8',
                            '9',

                            '0',
                            '1',
                            '2',
                            '3',
                            '4',
                            '5',
                            '6',
                            '7',
                            '8',
                            '9',
                        ],
                        $nid
                    );

                    /*
                    | إزالة أي حروف
                    */
                    $nid = preg_replace('/\D+/', '', $nid ?? '');

                    /*
                    | أول 14 رقم
                    */
                    $nid = substr($nid, 0, 14);

                    /*
                    |--------------------------------------------------------------------------
                    | VALIDATE NID
                    |--------------------------------------------------------------------------
                    */

                    if (strlen($nid) !== 14) {

                        Notification::make()
                            ->title('الرقم القومي غير صحيح')
                            ->body('الرقم القومي يجب أن يكون 14 رقمًا بالضبط.')
                            ->danger()
                            ->send();

                        return;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | BOT - مقدم قبل كده في طلبات البوت = ممنوع أساسي أو فيك
                    |--------------------------------------------------------------------------
                    */

                    if ($botRequest = DeliveryResource::botRequestFor($nid)) {

                        Notification::make()
                            ->title('العميل مقدم قبل كده في طلبات البوت')
                            ->body(DeliveryResource::botRequestMessage($botRequest))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | NORMAL
                    |--------------------------------------------------------------------------
                    */

                    if (!$isFake) {

                        $existingNormal = InstallmentRequest::query()
                            ->where('applicant_national_id', $nid)
                            ->where('request_type', 'normal')
                            ->first();

                        if ($existingNormal) {

                            Notification::make()
                                ->title('الطلب موجود بالفعل')
                                ->body(
                                    'لا يمكن إنشاء طلب جديد. '
                                    . 'هذا الرقم القومي مسجل سابقًا '
                                    . "برقم طلب: #{$existingNormal->id}"
                                )
                                ->danger()
                                ->send();

                            return;
                        }
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | FAKE
                    |--------------------------------------------------------------------------
                    */

                    if ($isFake) {

                        $existingFake = InstallmentRequest::query()
                            ->where('applicant_national_id', $nid)
                            ->where('request_type', 'fake')
                            ->first();

                        if ($existingFake) {

                            Notification::make()
                                ->title('الطلب موجود بالفعل في طلبات فيك')
                                ->body(
                                    'هذا الرقم القومي مسجل بالفعل '
                                    . 'في طلبات فيك '
                                    . "برقم طلب: #{$existingFake->id}"
                                )
                                ->danger()
                                ->send();

                            return;
                        }
                    }

/*
|--------------------------------------------------------------------------
| REQUEST TYPE
|--------------------------------------------------------------------------
*/

$isFake = $this->isFakeTab();

$requestType = $isFake
    ? 'fake'
    : 'normal';


/*
|--------------------------------------------------------------------------
| REDIRECT
|--------------------------------------------------------------------------
*/

$this->redirect(
    DeliveryResource::getUrl('create', [
        'nid' => $nid,
        'request_type' => $requestType,
    ])
);
                }),
        ];
    }

    /**
     * ============================================================
     * CHECK ACTIVE TAB
     * ============================================================
     */
protected function isFakeTab(): bool
{
    return $this->activeTab === 'fake' && ! DeliveryResource::isCompanyEmployee();
}
}
