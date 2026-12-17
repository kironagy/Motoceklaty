<?php

use App\Models\InstallmentRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner 2026-12-17: new request status «تيكت» (ticket) - rejected because he has a rejected request before.
// The rejected requests already there with that reason move to it, quietly (no status time, no message).
return new class extends Migration
{
    private const STATUSES = "'new_request','new','pending','work_check','approved','rejected','paused','transferred','delivered','canceled','paused_aman','edited','delivered_elsewhere'";

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.",'ticket') NOT NULL DEFAULT 'new'");
        }

        // the application side follows it as it follows «رفض»
        if (DB::getSchemaBuilder()->hasTable('legacy_status_mappings')
            && ! DB::table('legacy_status_mappings')->where('legacy_status', 'ticket')->exists()) {
            DB::table('legacy_status_mappings')->insert([
                'legacy_status' => 'ticket',
                'application_status' => DB::table('legacy_status_mappings')->where('legacy_status', 'rejected')->value('application_status'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $ids = [];
        DB::table('installment_requests')->where('status', 'rejected')->select('id', 'checks_report', 'aman_check_text')
            ->orderBy('id')->chunk(1000, function ($rows) use (&$ids) {
                foreach ($rows as $row) {
                    if (InstallmentRequest::isPriorRejectionReason(InstallmentRequest::reasonText($row->checks_report).' '.$row->aman_check_text)) {
                        $ids[] = $row->id;
                    }
                }
            });

        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('installment_requests')->whereIn('id', $chunk)->update(['status' => 'ticket']);
        }
    }

    public function down(): void
    {
        DB::table('installment_requests')->where('status', 'ticket')->update(['status' => 'rejected']);

        if (DB::getSchemaBuilder()->hasTable('legacy_status_mappings')) {
            DB::table('legacy_status_mappings')->where('legacy_status', 'ticket')->delete();
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.") NOT NULL DEFAULT 'new'");
        }
    }
};
