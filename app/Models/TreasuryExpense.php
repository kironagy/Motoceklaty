<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
class TreasuryExpense extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
    protected $fillable = [
        'staff_id',
        'warehouse_id',
        'total_amount',
        'expense_date',
    ];

    protected $casts = [
        'expense_date' => 'date',
        'total_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // through the models, so an item's advance goes with it
        static::deleting(function (self $expense) {
            $expense->items->each->delete();
            $expense->deposits->each->delete();
        });

        static::updated(function (self $expense) {
            if ($expense->wasChanged('expense_date')) {
                EmployeeAdvanceRequest::whereKey($expense->items()->whereNotNull('advance_request_id')->pluck('advance_request_id'))
                    ->update(['request_date' => $expense->expense_date->toDateString()]);
            }
        });
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(TreasuryDeposit::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(TreasuryExpenseItem::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
