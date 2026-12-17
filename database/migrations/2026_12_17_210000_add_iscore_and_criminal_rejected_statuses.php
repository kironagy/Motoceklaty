<?php

use App\Models\InstallmentRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner 2026-12-17: two more reject statuses - «مرفوض اي سكور» (iscore_rejected) and «مرفوض جنائي»
// (criminal_rejected). The rejects already there (رفض، لم يستدل عليه، حالة ائتمانية مرفوضة) move to the
// status their reason belongs to now, quietly (no status time, no message). «تيكت» stays as it is.
return new class extends Migration
{
    private const STATUSES = "'new_request','new','pending','work_check','approved','rejected','paused','transferred','delivered','canceled','paused_aman','edited','delivered_elsewhere','ticket','not_found','credit_rejected'";

    private const NEW = ['iscore_rejected', 'criminal_rejected'];

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE installment_requests MODIFY status ENUM('.self::STATUSES.",'iscore_rejected','criminal_rejected') NOT NULL DEFAULT 'new'");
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
        DB::table('installment_requests')->whereIn('status', ['rejected', 'not_found', 'credit_rejected'])
            ->select('id', 'status', 'checks_report', 'aman_check_text')
            ->orderBy('id')->chunk(1000, function ($rows) use (&$moves) {
                foreach ($rows as $row) {
                    $status = InstallmentRequest::rejectionStatus(InstallmentRequest::reasonText($row->checks_report).' '.$row->aman_check_text);
                    if ($status !== 'rejected' && $status !== $row->status) {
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
