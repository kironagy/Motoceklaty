<?php

namespace App\Filament\Resources\TreasuryExpenseResource\Pages;

use App\Filament\Resources\TreasuryExpenseResource;
use App\Models\TreasuryExpense;
use App\Models\Warehouse;
use App\Support\Treasury;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/** Every showroom's treasury for one month: the total on top, then a card per showroom. */
class ListTreasuryExpenses extends ListRecords
{
    protected static string $resource = TreasuryExpenseResource::class;

    protected static string $view = 'filament.treasury.index';

    protected static ?string $title = 'الخزنة';

    protected static ?string $breadcrumb = 'كل المعارض';

    /** "2026-12"; empty = the current month */
    #[Url]
    public ?string $month = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('صرف جديد')
                ->icon('heroicon-m-plus'),
        ];
    }

    public function openToday(int $warehouseId): void
    {
        abort_unless(TreasuryExpenseResource::showrooms()->has($warehouseId), 403);
        abort_unless(TreasuryExpenseResource::canEdit(new TreasuryExpense), 403);

        $this->redirect(TreasuryExpenseResource::getUrl('edit', ['record' => TreasuryExpenseResource::todayRecord($warehouseId)]));
    }

    protected function getViewData(): array
    {
        $showrooms = TreasuryExpenseResource::showrooms();
        $ids = $showrooms->keys();
        $month = Treasury::parseMonth($this->month) ?? now()->startOfMonth();
        $totals = Treasury::totals($ids, $month);

        $cards = Warehouse::query()->whereIn('id', $ids)->get(['id', 'name'])
            ->map(fn (Warehouse $warehouse) => [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'url' => TreasuryExpenseResource::getUrl('view', [
                    'record' => $showrooms[$warehouse->id],
                    'month' => $month->format('Y-m'),
                ]),
            ] + $totals[$warehouse->id])
            ->sortByDesc(fn (array $card) => $card['income'] + $card['expenses'] + $card['remaining'])
            ->values();

        [$active, $quiet] = $cards->partition(
            fn (array $card) => $card['income'] || $card['expenses'] || $card['remaining'] || $card['items']
        );

        return [
            'current' => $month,
            'isCurrentMonth' => $month->isSameMonth(Carbon::now()),
            'months' => Treasury::months($ids),
            'active' => $active->values(),
            'quiet' => $quiet->values(),
            'sum' => [
                'income' => $cards->sum('income'),
                'deposits' => $cards->sum('deposits'),
                'expenses' => $cards->sum('expenses'),
                'remaining' => $cards->sum('remaining'),
                'sales' => $cards->sum('sales'),
                'items' => $cards->sum('items'),
                'balance' => $cards->sum('balance'),
            ],
            'canEdit' => TreasuryExpenseResource::canEdit(new TreasuryExpense),
        ];
    }
}
