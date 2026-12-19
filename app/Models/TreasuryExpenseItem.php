<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
class TreasuryExpenseItem extends Model
{
    use LogsActivity;

    public const CATEGORIES = [
        'merchants' => 'فلوس لتجار',
        'cash' => 'سحب نقدي',
        'parts' => 'قطع غيار',
        'transport' => 'نقل',
        'craftsmen' => 'تقفيل صنايعيه',
        'advance' => 'سلف',
        'other' => 'أخرى',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
    protected $fillable = [
        'treasury_expense_id',
        'created_by',
        'expense_item',
        'amount',
        'category',
        'employee_id',
    ];

    protected static function booted(): void
    {
        // the item's name comes from its category; only «أخرى» is typed by hand
        static::saving(function (self $item) {
            if ($item->category !== 'advance') {
                $item->employee_id = null;
            }

            if ($item->category && $item->category !== 'other') {
                $item->expense_item = self::CATEGORIES[$item->category] ?? $item->category;

                if ($item->employee_id) {
                    $item->expense_item .= ' - '.Staff::find($item->employee_id)?->name;
                }
            }
        });

        static::saved(fn (self $item) => $item->syncAdvance());
        static::deleted(fn (self $item) => EmployeeAdvanceRequest::whereKey($item->advance_request_id)->delete());
    }

    /** «سلف» is an approved advance, so the salaries page takes it off that month's salary. */
    private function syncAdvance(): void
    {
        $advance = $this->advance_request_id ? EmployeeAdvanceRequest::find($this->advance_request_id) : null;

        if ($this->category !== 'advance' || ! $this->employee_id) {
            if ($advance) {
                $advance->delete();
                $this->forceFill(['advance_request_id' => null])->saveQuietly();
            }

            return;
        }

        // an advance deleted from its own page stays deleted when the day is saved again
        if (! $advance && ! $this->wasRecentlyCreated && ! $this->wasChanged(['category', 'employee_id'])) {
            return;
        }

        $advance ??= new EmployeeAdvanceRequest([
            'status' => 'approved',
            'reason' => 'سلفة من الخزنة',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        $advance->fill([
            'staff_id' => $this->employee_id,
            'amount' => $this->amount,
            'request_date' => $this->treasuryExpense->expense_date,
        ])->save();

        if ((int) $this->advance_request_id !== $advance->id) {
            $this->forceFill(['advance_request_id' => $advance->id])->saveQuietly();
        }
    }

    public function treasuryExpense()
    {
        return $this->belongsTo(TreasuryExpense::class);
    }

    public function creator()
    {
        return $this->belongsTo(Staff::class, 'created_by');
    }
}
