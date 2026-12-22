<?php

namespace App\Support;

use App\Models\Inventory;
use App\Models\Letter;
use App\Models\TreasuryDeposit;
use App\Models\TreasuryExpense;
use App\Models\TreasuryExpenseItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The showrooms' treasury figures, one month at a time.
 * Income is what the letters paid in plus their admin fees plus the deposits; the
 * balance is income minus the expenses of the same month.
 */
class Treasury
{
    private const INCOME_SQL = 'COALESCE(letters.paid, 0) + COALESCE(letters.admin_fees, 0)';

    /** "2026-12" => the first of that month; anything else (the value comes from the URL) => null. */
    public static function parseMonth(?string $month): ?Carbon
    {
        if (! preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', (string) $month, $m)) {
            return null;
        }

        return Carbon::create((int) $m[1], (int) $m[2], 1)->startOfMonth();
    }

    public static function monthLabel(Carbon $month): string
    {
        return $month->copy()->locale('ar')->monthName.' '.$month->year;
    }

    /** 1250.00 => "1,250", 1250.5 => "1,250.50" */
    public static function money(float|string|null $amount): string
    {
        $amount = round((float) $amount, 2);

        return number_format($amount, floor($amount) === $amount ? 0 : 2);
    }

    /** A sale is cash by its payment type; letters from before the type existed are cash when «كاش» was filled. */
    public static function isCash(Letter $letter): bool
    {
        return $letter->payment_type ? $letter->payment_type === 'cash' : (float) $letter->cash > 0;
    }

    public static function letterIncome(Letter $letter): float
    {
        return (float) $letter->paid + (float) $letter->admin_fees;
    }

    /** A letter belongs to the showroom whose stock it was sold from. */
    public static function letters(int $warehouseId, Carbon $month): Builder
    {
        return Letter::query()
            ->whereHas('inventory', fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->whereBetween('letters.created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()]);
    }

    public static function expenses(int $warehouseId, Carbon $month): Builder
    {
        return TreasuryExpense::query()
            ->where('warehouse_id', $warehouseId)
            ->whereBetween('expense_date', static::dates($month));
    }

    public static function deposits(int $warehouseId, Carbon $month): Builder
    {
        return TreasuryDeposit::query()->whereHas('treasuryExpense', fn ($query) => $query
            ->where('warehouse_id', $warehouseId)
            ->whereBetween('expense_date', static::dates($month)));
    }

    /**
     * The month's totals of every given showroom, in four queries however many there are.
     *
     * @param  iterable<int>  $warehouseIds
     * @return Collection<int, array{income: float, deposits: float, remaining: float, sales: int, expenses: float, items: int, balance: float}>
     */
    public static function totals(iterable $warehouseIds, Carbon $month): Collection
    {
        $ids = collect($warehouseIds)->map(fn ($id) => (int) $id)->unique()->values();

        $letters = Letter::query()
            ->join('inventories', 'inventories.id', '=', 'letters.inventory_id')
            ->whereIn('inventories.warehouse_id', $ids)
            ->whereBetween('letters.created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->groupBy('inventories.warehouse_id')
            ->selectRaw('inventories.warehouse_id as wid, COUNT(*) as sales, SUM('.self::INCOME_SQL.') as income, SUM(COALESCE(letters.remaining, 0)) as remaining')
            ->toBase()->get()->keyBy('wid');

        $expenses = TreasuryExpense::query()
            ->whereIn('warehouse_id', $ids)
            ->whereBetween('expense_date', static::dates($month))
            ->groupBy('warehouse_id')
            ->selectRaw('warehouse_id as wid, SUM(total_amount) as total')
            ->toBase()->pluck('total', 'wid');

        $items = TreasuryExpenseItem::query()
            ->join('treasury_expenses', 'treasury_expenses.id', '=', 'treasury_expense_items.treasury_expense_id')
            ->whereIn('treasury_expenses.warehouse_id', $ids)
            ->whereBetween('treasury_expenses.expense_date', static::dates($month))
            ->groupBy('treasury_expenses.warehouse_id')
            ->selectRaw('treasury_expenses.warehouse_id as wid, COUNT(*) as total')
            ->toBase()->pluck('total', 'wid');

        $deposits = TreasuryDeposit::query()
            ->join('treasury_expenses', 'treasury_expenses.id', '=', 'treasury_deposits.treasury_expense_id')
            ->whereIn('treasury_expenses.warehouse_id', $ids)
            ->whereBetween('treasury_expenses.expense_date', static::dates($month))
            ->groupBy('treasury_expenses.warehouse_id')
            ->selectRaw('treasury_expenses.warehouse_id as wid, SUM(treasury_deposits.amount) as total')
            ->toBase()->pluck('total', 'wid');

        return $ids->mapWithKeys(function (int $id) use ($letters, $expenses, $items, $deposits) {
            $deposited = (float) ($deposits[$id] ?? 0);
            $income = (float) ($letters[$id]->income ?? 0) + $deposited;
            $spent = (float) ($expenses[$id] ?? 0);

            return [$id => [
                'income' => $income,
                'deposits' => $deposited,
                'remaining' => (float) ($letters[$id]->remaining ?? 0),
                'sales' => (int) ($letters[$id]->sales ?? 0),
                'expenses' => $spent,
                'items' => (int) ($items[$id] ?? 0),
                'balance' => $income - $spent,
            ]];
        });
    }

    /**
     * The months that have any money in these showrooms, and always the current one; newest first.
     *
     * @param  iterable<int>  $warehouseIds
     * @return Collection<int, Carbon>
     */
    public static function months(iterable $warehouseIds): Collection
    {
        $ids = collect($warehouseIds);

        $spent = TreasuryExpense::query()
            ->whereIn('warehouse_id', $ids)
            ->selectRaw("DISTINCT DATE_FORMAT(expense_date, '%Y-%m') as month")
            ->toBase()->pluck('month');

        $earned = Letter::query()
            ->whereIn('inventory_id', Inventory::query()->whereIn('warehouse_id', $ids)->select('id'))
            ->selectRaw("DISTINCT DATE_FORMAT(created_at, '%Y-%m') as month")
            ->toBase()->pluck('month');

        return $spent->merge($earned)->push(now()->format('Y-m'))
            ->unique()->sortDesc()
            ->map(fn ($month) => static::parseMonth($month))
            ->filter()->values();
    }

    /** @return array{string, string} */
    private static function dates(Carbon $month): array
    {
        return [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()];
    }
}
