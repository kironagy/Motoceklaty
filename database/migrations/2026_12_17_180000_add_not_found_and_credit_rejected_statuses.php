<?php

use App\Models\InstallmentRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner 2026-12-17: two more reject statuses - «لم يستدل عليه» (not_found: لم يستدل على العميل / غير مقيم)
// and «حالة ائتمانية مرفوضة» (credit_rejected). The rejected requests already there move to them
// (and to «تيكت» if their reason is that), quietly (no status time, no message).
return new class extends Migration
{
    private const STATUSES = "'new_request','new','pending','work_check','approved','rejected','paused','transferred','delivered','canceled','paused_aman','edited','delivered_elsewhere','ticket'";

    private const NEW = ['not_found', 'credit_rejected'];

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.",'not_found','credit_rejected') NOT NULL DEFAULT 'new'");
        }

        // the application side follows them as it follows «رفض»
        if (DB::getSchemaBuilder()->hasTable('legacy_status_mappings')) {
            $rejected = DB::table('legacy_status_mappings')->where('legacy_status', 'rejected')->value('application_status');
            foreach (self::NEW as $status) {
                if (! DB::table('legacy_status_mappings')->where('legacy_status', $status)->exists()) {
                    DB::table('legacy_status_mappings')->insert([
                        'legacy_status' => $status,
                        'application_status' => $rejected,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        $moves = [];
        DB::table('installment_requests')->where('status', 'rejected')->select('id', 'checks_report', 'aman_check_text')
            ->orderBy('id')->chunk(1000, function ($rows) use (&$moves) {
                foreach ($rows as $row) {
                    $status = InstallmentRequest::rejectionStatus(InstallmentRequest::reasonText($row->checks_report).' '.$row->aman_check_text);
                    if ($status !== 'rejected') {
                        $moves[$status][] = $row->id;
                    }
                }
            });

        foreach ($moves as $status => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table('installment_requests')->whereIn('id', $chunk)->update(['status' => $status]);
            }
        }
    }

    public function down(): void
    {
        DB::table('installment_requests')->whereIn('status', self::NEW)->update(['status' => 'rejected']);

        if (DB::getSchemaBuilder()->hasTable('legacy_status_mappings')) {
            DB::table('legacy_status_mappings')->whereIn('legacy_status', self::NEW)->delete();
        }

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.") NOT NULL DEFAULT 'new'");
        }
    }
};
