<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner 2026-12-07: new request status «استلم من برا» (delivered_elsewhere) - he got a motorcycle elsewhere.
return new class extends Migration
{
    private const STATUSES = "'new_request','new','pending','work_check','approved','rejected','paused','transferred','delivered','canceled','paused_aman','edited'";

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.",'delivered_elsewhere') NOT NULL DEFAULT 'new'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::table('installment_requests')->where('status', 'delivered_elsewhere')->update(['status' => 'canceled']);
        DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.") NOT NULL DEFAULT 'new'");
    }
};
