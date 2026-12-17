<?php

use App\Models\InstallmentRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Owner 2026-12-17: «حول الغير منتظم ده اي سكور» - the «رفض» requests refused for irregular payment
// (غير منتظم، Non-regular Payment، Delay Dues، Written_Off، متعثر) move to «مرفوض اي سكور», quietly
// (no status time, no message).
return new class extends Migration
{
    public function up(): void
    {
        $this->move('rejected', 'iscore_rejected', fn (string $reason) => InstallmentRequest::rejectionStatus($reason) === 'iscore_rejected');
    }

    public function down(): void
    {
        // the ones whose reason says no I-Score word are the irregular-payment ones
        $this->move('iscore_rejected', 'rejected', fn (string $reason) => InstallmentRequest::isIScoreReason($reason)
            && ! preg_match('/سكور|i\s*-?\s*score/iu', $reason));
    }

    private function move(string $from, string $to, callable $matches): void
    {
        $ids = DB::table('installment_requests')->where('status', $from)->select('id', 'checks_report', 'aman_check_text')->get()
            ->filter(fn ($row) => $matches(InstallmentRequest::reasonText($row->checks_report).' '.$row->aman_check_text))
            ->pluck('id');

        foreach ($ids->chunk(500) as $chunk) {
            DB::table('installment_requests')->whereIn('id', $chunk->all())->where('status', $from)->update(['status' => $to]);
        }
    }
};
