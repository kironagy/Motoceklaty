<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TreasuryExpenseResource\Pages;
use App\Models\TreasuryExpense;
use App\Models\TreasuryExpenseItem;
use App\Models\Staff;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Components\Actions\Action;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class TreasuryExpenseResource extends Resource
{
    use \App\Filament\Concerns\RoleGatedResource;
    use \App\Filament\Concerns\HasFullAccess;
    protected static ?string $model = TreasuryExpense::class;

    protected static ?string $navigationLabel = 'الخزنة';
    protected static ?string $modelLabel = 'صرف';
    protected static ?string $pluralModelLabel = 'مصروفات الخزنة';
    protected static ?string $navigationIcon = 'heroicon-o-banknotes';
    protected static ?string $navigationGroup = 'إدارة المعرض';
    protected static ?int $navigationSort = 3;

    public static function isSuperAdmin($user = null): bool
    {
        return $user ? \App\Support\Access::full(static::class, $user) : static::fullAccess();
    }

    protected static function isItemLockedForCurrentUser($itemRecord = null): bool
    {
        $createdBy = is_array($itemRecord)
            ? ($itemRecord['created_by'] ?? null)
            : ($itemRecord?->created_by ?? null);

        if (! $createdBy || static::isSuperAdmin()) {
            return false;
        }

        $creator = Staff::find($createdBy);

        return $creator ? \App\Support\Access::full(static::class, $creator) : false;
    }

    public static function canCurrentUserControlItem($itemRecord = null): bool
    {
        if (static::isSuperAdmin()) {
            return true;
        }

        if (static::isItemLockedForCurrentUser($itemRecord)) {
            return false;
        }

        $createdBy = is_array($itemRecord)
            ? ($itemRecord['created_by'] ?? null)
            : ($itemRecord?->created_by ?? null);

        return ! $createdBy || (int) $createdBy === (int) Auth::id();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function canViewAny(): bool
    {
        if (($allowed = static::roleAllows('view')) !== null) {
            return $allowed;
        }

        return \App\Support\Access::allows(static::class, 'view');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();

        $query = parent::getEloquentQuery()->with(['warehouse', 'staff']);

        if (! static::isSuperAdmin($user)) {
            $query->where('warehouse_id', $user?->warehouse_id);
        }

        return $query;
    }

    protected static function dateTimeFormat($date): string
    {
        if (! $date) {
            return '-';
        }

        try {
            return $date instanceof Carbon
                ? $date->format('Y-m-d h:i A')
                : Carbon::parse($date)->format('Y-m-d h:i A');
        } catch (\Throwable $e) {
            return (string) $date;
        }
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Hidden::make('staff_id')
                ->default(fn () => Auth::id()),

            Forms\Components\Section::make('اليوم والمعرض')
                ->icon('heroicon-o-calendar-days')
                ->schema([
                    Forms\Components\Select::make('warehouse_id')
                        ->label('المخزن')
                        ->relationship('warehouse', 'name')
                        ->searchable()
                        ->preload()
                        ->required()
                        ->default(fn () => Auth::user()?->warehouse_id)
                        ->disabled(fn () => ! static::isSuperAdmin())
                        ->dehydrated(true),

                    Forms\Components\DatePicker::make('expense_date')
                        ->label('تاريخ الصرف')
                        ->default(now())
                        ->required(),
                ])
                ->columns(2)
                ->columnSpanFull(),

            static::entries('items', 'بنود الصرف', 'إضافة بند صرف', [
                Forms\Components\ToggleButtons::make('category')
                    ->label('نوع الصرف')
                    ->options(TreasuryExpenseItem::CATEGORIES)
                    // items written before the categories open as «أخرى» with their text
                    ->afterStateHydrated(function (Forms\Components\ToggleButtons $component, $state, $record) {
                        if (blank($state) && $record) {
                            $component->state('other');
                        }
                    })
                    ->inline()
                    ->columnSpanFull()
                    ->live()
                    ->required()
                    ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
                    ->dehydrated(true),

                Forms\Components\Select::make('employee_id')
                    ->label('الموظف (هتتخصم من مرتبه)')
                    ->placeholder('اختار الموظف')
                    ->options(fn () => Staff::query()->where('is_showroom_employee', true)->orderBy('name')->pluck('name', 'id'))
                    ->searchable()
                    ->native(false)
                    ->required()
                    ->visible(fn (Forms\Get $get) => $get('category') === 'advance')
                    ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
                    ->dehydrated(true),

                Forms\Components\TextInput::make('expense_item')
                    ->label('السبب')
                    ->required()
                    ->maxLength(255)
                    ->visible(fn (Forms\Get $get) => $get('category') === 'other')
                    ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
                    ->dehydrated(true),

                static::amountInput()->visible(fn (Forms\Get $get) => filled($get('category'))),
            ])->itemLabel(fn (array $state): string => (($state['category'] ?? null) === 'other' ? ($state['expense_item'] ?? null) : (TreasuryExpenseItem::CATEGORIES[$state['category'] ?? ''] ?? null)) ?: 'بند جديد'),

            static::entries('deposits', 'الإيداع (بيتحسب دخل)', 'إضافة إيداع', [
                Forms\Components\TextInput::make('title')
                    ->label('بند الإيداع')
                    ->required()
                    ->maxLength(255)
                    ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
                    ->dehydrated(true),

                static::amountInput(),
            ])->itemLabel(fn (array $state): string => ($state['title'] ?? null) ?: 'إيداع جديد'),
        ]);
    }

    private static function amountInput(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('amount')
            ->label('المبلغ')
            ->numeric()
            ->prefix('ج')
            ->required()
            ->minValue(1)
            ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
            ->dehydrated(true);
    }

    /** A day's list of money lines (spending or deposits), each one locked to who may change it. */
    private static function entries(string $name, string $label, string $addLabel, array $fields): Forms\Components\Repeater
    {
        return Forms\Components\Repeater::make($name)
            ->relationship()
            ->label($label)
            ->schema([
                Forms\Components\Hidden::make('created_by')
                    ->default(fn () => Auth::id())
                    ->dehydrated(true),

                Forms\Components\Placeholder::make('created_at_display')
                    ->label('وقت إضافة البند')
                    ->content(fn ($record) => $record?->created_at
                        ? static::dateTimeFormat($record->created_at)
                        : null)
                    ->visible(fn ($record) => filled($record?->created_at))
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('locked_notice')
                    ->label('')
                    ->content(new HtmlString('
                        <div style="background:rgba(239,68,68,.14);border:1px solid rgba(239,68,68,.35);color:#ef4444;padding:10px 14px;border-radius:14px;font-weight:900;">
                            لا يمكن تعديله أو حذفه إلا بواسطة الحاوي
                        </div>
                    '))
                    ->visible(fn ($record) => static::isItemLockedForCurrentUser($record))
                    ->columnSpanFull(),

                ...$fields,
            ])
            ->columns(2)
            ->defaultItems(0)
            ->reorderable(false)
            ->collapsible()
            ->cloneable(false)
            ->addActionLabel($addLabel)
            ->deleteAction(
                fn (Action $action) => $action
                    ->requiresConfirmation()
                    ->hidden(function (array $arguments, Forms\Components\Repeater $component): bool {
                        $itemKey = $arguments['item'] ?? null;

                        if (! $itemKey) {
                            return false;
                        }

                        try {
                            $state = $component->getItemState($itemKey);
                        } catch (\Throwable $e) {
                            return false;
                        }

                        // the state holds no creator for a locked line, the saved row does
                        $saved = $component->getCachedExistingRecords()->get($itemKey);

                        return ! static::canCurrentUserControlItem($saved ?? $state);
                    })
            )
            ->columnSpanFull();
    }

    /** The showrooms this user follows => the id of each one's latest record (the pages open through it). */
    public static function showrooms(): \Illuminate\Support\Collection
    {
        return static::getEloquentQuery()
            ->setEagerLoads([])
            ->whereNotNull('warehouse_id')
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id, MAX(id) as latest_id')
            ->toBase()
            ->pluck('latest_id', 'warehouse_id');
    }

    /** Today's record of a showroom, opened on the first expense of the day. */
    public static function todayRecord(int $warehouseId): TreasuryExpense
    {
        return TreasuryExpense::firstOrCreate(
            ['warehouse_id' => $warehouseId, 'expense_date' => now()->toDateString()],
            ['staff_id' => Auth::id(), 'total_amount' => 0],
        );
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();

        $data['staff_id'] = Auth::id();

        if (! static::isSuperAdmin($user)) {
            $data['warehouse_id'] = $user?->warehouse_id;
        }

        $data['total_amount'] = 0;

        return $data;
    }

    public static function mutateFormDataBeforeSave(array $data): array
    {
        $user = Auth::user();

        if (! static::isSuperAdmin($user)) {
            $data['warehouse_id'] = $user?->warehouse_id;
        }

        unset($data['items'], $data['deposits']);

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTreasuryExpenses::route('/'),
            'create' => Pages\CreateTreasuryExpense::route('/create'),
            'view' => Pages\ViewTreasuryExpense::route('/{record}'),
            'edit' => Pages\EditTreasuryExpense::route('/{record}/edit'),
        ];
    }
}
