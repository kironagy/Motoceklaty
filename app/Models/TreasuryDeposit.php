<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Money put into a showroom's treasury by hand; it counts as income on its day. */
class TreasuryDeposit extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = ['treasury_expense_id', 'created_by', 'title', 'amount'];

    protected $casts = ['amount' => 'decimal:2'];

    public function treasuryExpense()
    {
        return $this->belongsTo(TreasuryExpense::class);
    }

    public function creator()
    {
        return $this->belongsTo(Staff::class, 'created_by');
    }
}
