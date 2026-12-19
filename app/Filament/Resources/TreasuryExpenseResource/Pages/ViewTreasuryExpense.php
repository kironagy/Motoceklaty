<?php

namespace App\Filament\Resources\TreasuryExpenseResource\Pages;

use App\Filament\Resources\LetterResource;
use App\Filament\Resources\TreasuryExpenseResource;
use App\Models\Letter;
use App\Models\TreasuryExpense;
use App\Support\Access;
use App\Support\Treasury;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/** One showroom's treasury, one month at a time: the balance, its days, the expenses and the income. */
class ViewTreasuryExpense extends ViewRecord
{
    protected static string $resource = TreasuryExpenseResource::class;

    protected static string $view = 'filament.treasury.show';

    /** "2026-12"; empty = the month of the opened record */
    #[Url]
    public ?string $month = null;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->warehouse?->name ?? 'الخزنة';
    }

    public function getBreadcrumb(): string
    {
        return 'التفاصيل';
    }

    public function openToday(): void
    {
        $warehouseId = (int) $this->getRecord()->warehouse_id;

        abort_unless($warehouseId && TreasuryExpenseResource::canEdit(new TreasuryExpense), 403);

        $this->redirect(TreasuryExpenseResource::getUrl('edit', ['record' => TreasuryExpenseResource::todayRecord($warehouseId)]));
    }

    protected function getViewData(): array
    {
        $record = $this->getRecord();
        $warehouseId = (int) $record->warehouse_id;
        $month = Treasury::parseMonth($this->month) ?? Carbon::parse($record->expense_date ?? now())->startOfMonth();

        $expenses = Treasury::expenses($warehouseId, $month)
            ->with(['items.creator', 'staff'])
            ->whereHas('items')
            ->orderByDesc('expense_date')->orderByDesc('id')
            ->get();

        $deposits = Treasury::deposits($warehouseId, $month)
            ->with(['treasuryExpense', 'creator'])
            ->latest()->latest('id')
            ->get();

        $letters = Treasury::letters($warehouseId, $month)
            ->with('inventory.product')
            ->latest()
            ->get();

        return [
            'current' => $month,
            'isCurrentMonth' => $month->isSameMonth(now()),
            'months' => Treasury::months([$warehouseId]),
            'total' => Treasury::totals([$warehouseId], $month)[$warehouseId],
            'expenses' => $expenses,
            'letters' => $letters,
            'deposits' => $deposits,
            'days' => $this->days($month, $expenses, $letters, $deposits),
            'canEdit' => TreasuryExpenseResource::canEdit(new TreasuryExpense),
            'canReturn' => Access::full(LetterResource::class),
            'canOpenLetter' => LetterResource::canEdit(new Letter),
        ];
    }

    /** @return Collection<int, array{date: Carbon, income: float, expenses: float}> every day of the month, for the chart */
    private function days(Carbon $month, Collection $expenses, Collection $letters, Collection $deposits): Collection
    {
        $spent = $expenses->groupBy(fn ($expense) => $expense->expense_date->day)->map->sum('total_amount');
        $earned = $letters->groupBy(fn ($letter) => $letter->created_at->day)
            ->map(fn ($day) => $day->sum(fn ($letter) => Treasury::letterIncome($letter)));

        $deposited = $deposits->groupBy(fn ($deposit) => $deposit->treasuryExpense->expense_date->day)->map->sum('amount');

        return collect(range(1, $month->daysInMonth))->map(fn (int $day) => [
            'date' => $month->copy()->day($day),
            'income' => (float) ($earned[$day] ?? 0) + (float) ($deposited[$day] ?? 0),
            'expenses' => (float) ($spent[$day] ?? 0),
        ]);
    }
}
