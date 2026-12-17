<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TreasuryExpenseResource\Pages;
use App\Models\TreasuryExpense;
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

            Forms\Components\Repeater::make('items')
                ->relationship()
                ->label('بنود الصرف')
                ->schema([
                    Forms\Components\Hidden::make('created_by')
                        ->default(fn () => Auth::id())
                        ->dehydrated(true),

                    Forms\Components\Placeholder::make('created_at_display')
                        ->label('وقت إضافة البند')
                        ->content(fn ($record) => $record?->created_at
                            ? static::dateTimeFormat($record->created_at)
                            : 'هيظهر بعد الحفظ')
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

                    Forms\Components\TextInput::make('expense_item')
                        ->label('بند الصرف')
                        ->required()
                        ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
                        ->dehydrated(true),

                    Forms\Components\TextInput::make('amount')
                        ->label('المبلغ')
                        ->numeric()
                        ->prefix('ج')
                        ->required()
                        ->minValue(1)
                        ->disabled(fn ($record) => ! static::canCurrentUserControlItem($record))
                        ->dehydrated(true),
                ])
                ->columns(2)
                ->defaultItems(0)
                ->reorderable(false)
                ->collapsible()
                ->cloneable(false)
                ->itemLabel(fn (array $state): ?string => ($state['expense_item'] ?? null) ?: 'بند جديد')
                ->addActionLabel('إضافة بند')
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

                            return ! static::canCurrentUserControlItem($state);
                        })
                )
                ->columnSpanFull(),
        ]);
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

        unset($data['items']);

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
