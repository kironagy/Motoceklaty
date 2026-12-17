<?php

namespace Tests\Feature;

use App\Domain\Applications\StaffDecisionService;
use App\Filament\Resources\DeliveryResource;
use App\Jobs\SendWhatsappStatusNotification;
use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Owner 2026-12-17: reject statuses «لم يستدل عليه», «حالة ائتمانية مرفوضة», «مرفوض اي سكور», «مرفوض جنائي». */
class NotFoundAndCreditRejectedStatusTest extends TestCase
{
    use RefreshDatabase;

    private function request(): InstallmentRequest
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);

        return InstallmentRequest::create(['status' => 'pending', 'staff_id' => $staff->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'applicant_name' => 'محمد علي', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567']);
    }

    public function test_a_not_found_reject_becomes_not_found_and_he_hears_the_reject(): void
    {
        Queue::fake();
        $request = $this->request();

        $request->update(['status' => 'rejected', 'checks_report' => ['aman' => 'متابعة الاستعلام على أمان: Rejected السبب: Non-resident غير مقيم']]);

        $this->assertSame('not_found', $request->fresh()->status);
        $this->assertSame('لم يستدل عليه', DeliveryResource::STATUS_LABELS['not_found']);
        Queue::assertPushed(SendWhatsappStatusNotification::class, fn ($job) => $job->status === 'not_found');
        $this->assertStringContainsString('ما وافقتش على طلب التقسيط', app(StaffDecisionService::class)->message($request->fresh(), 'not_found', 'غير مقيم'));
    }

    public function test_a_credit_reject_becomes_credit_rejected_and_he_hears_the_final_credit_reject(): void
    {
        Queue::fake();
        $request = $this->request();

        $request->update(['status' => 'rejected', 'checks_report' => ['حاله ائتمانيه مرفوضه']]);

        $this->assertSame('credit_rejected', $request->fresh()->status);
        $this->assertSame('حالة ائتمانية مرفوضة', DeliveryResource::STATUS_LABELS['credit_rejected']);
        $this->assertStringContainsString('قرار نهائي', app(StaffDecisionService::class)->message($request->fresh(), 'credit_rejected', 'حاله ائتمانيه مرفوضه'));
    }

    public function test_the_reason_written_after_the_reject_moves_it_too_and_a_prior_reject_wins(): void
    {
        Queue::fake();
        $request = $this->request();
        $request->update(['status' => 'rejected']);
        $request->update(['checks_report' => ['لم يستدل على العميل']]);
        $this->assertSame('not_found', $request->fresh()->status);

        $this->assertSame('ticket', InstallmentRequest::rejectionStatus('حالة ائتمانية مرفوضة - العميل لديه طلب مرفوض من قبل'));
        $this->assertSame('rejected', InstallmentRequest::rejectionStatus('وظيفه مرفوضه'));
    }

    public function test_iscore_and_criminal_rejects_get_their_own_status(): void
    {
        Queue::fake();
        $request = $this->request();

        $request->update(['status' => 'rejected', 'checks_report' => ['مرفوض ايسكور']]);
        $this->assertSame('iscore_rejected', $request->fresh()->status);
        $this->assertSame('مرفوض اي سكور', DeliveryResource::STATUS_LABELS['iscore_rejected']);
        Queue::assertPushed(SendWhatsappStatusNotification::class, fn ($job) => $job->status === 'iscore_rejected');
        $this->assertStringContainsString('قرار نهائي', app(StaffDecisionService::class)->message($request->fresh(), 'iscore_rejected', 'مرفوض ايسكور'));

        $request->update(['status' => 'pending']);
        $request->update(['status' => 'rejected', 'checks_report' => ['رفض جنائي']]);
        $this->assertSame('criminal_rejected', $request->fresh()->status);
        $this->assertSame('مرفوض جنائي', DeliveryResource::STATUS_LABELS['criminal_rejected']);

        foreach (['ايسكور', 'اي سكور', 'آيسكور', 'اي اسكور', 'iscore', 'I score', 'Auto Rejected-After Submitting App (IScoreAutomationModel)', 'Rejected After CheckIscore',
            'Rejected I-Score حالة ائتمانية مرفوضة بناء على استعلام البنك المركزي', 'الطلب مرفوض من قبل ايسكور'] as $yes) {
            $this->assertSame('iscore_rejected', InstallmentRequest::rejectionStatus($yes), $yes);
        }
        // Owner 2026-12-17: irregular payment is «مرفوض اي سكور» too
        foreach (['غير منتظم في السداد', 'غير منتظمه بالسداد مش هينفع نقدمه', 'Non -regular Payment عميل غير منتظم', 'Non-regular Payment تاخير حاد في السداد', 'Written_Off', 'متعثر',
            'Auto Reject-After Submitting App (Delay Dues For Active App)'] as $yes) {
            $this->assertSame('iscore_rejected', InstallmentRequest::rejectionStatus($yes), $yes);
        }
        foreach (['دخل غير منتظم', 'العمل غير منتظم', 'انتظام ٦شهور سداد'] as $no) {
            $this->assertSame('rejected', InstallmentRequest::rejectionStatus($no), $no);
        }
        foreach (['جنائي', 'رفض جنائي', 'Criminal record'] as $yes) {
            $this->assertSame('criminal_rejected', InstallmentRequest::rejectionStatus($yes), $yes);
        }
        $this->assertSame('credit_rejected', InstallmentRequest::rejectionStatus('Credit Confirmation Call حالة ائتمانية مرفوضة'));
        $this->assertSame('rejected', InstallmentRequest::rejectionStatus('مفيش دخل'));
    }

    public function test_the_old_irregular_payment_rejects_move_to_iscore_quietly_and_back(): void
    {
        Queue::fake();
        $request = $this->request();
        $set = fn (string $status, string $reason) => \Illuminate\Support\Facades\DB::table('installment_requests')->where('id', $request->id)
            ->update(['status' => $status, 'checks_report' => json_encode([$reason]), 'status_updated_at' => '2026-01-01 10:00:00']);
        $migration = require database_path('migrations/2026_12_17_230000_move_irregular_payment_rejects_to_iscore.php');

        $set('rejected', 'Non -regular Payment غير منتظم في السداد');
        $migration->up();
        $this->assertSame('iscore_rejected', $request->fresh()->status);
        $this->assertSame('2026-01-01 10:00:00', (string) $request->fresh()->status_updated_at);
        $migration->down();
        $this->assertSame('rejected', $request->fresh()->status);

        $set('rejected', 'وظيفه مرفوضه');
        $migration->up();
        $this->assertSame('rejected', $request->fresh()->status);

        $set('iscore_rejected', 'مرفوض ايسكور'); // a real I-Score one stays on rollback
        $migration->down();
        $this->assertSame('iscore_rejected', $request->fresh()->status);
        Queue::assertNotPushed(SendWhatsappStatusNotification::class);
    }

    public function test_the_reason_words(): void
    {
        foreach (['لم يستدل علية', 'Rejected السبب: Non-resident لم يستدل علي العميل', 'غير مقيم لاكثر من استعلام', 'Unreachable Customer لم يستدل على العميل'] as $yes) {
            $this->assertTrue(InstallmentRequest::isNotFoundReason($yes), $yes);
        }
        foreach (['حالة ائتمانية مرفوضة', 'حاله اتمانيه مرفوضه', 'Credit Confirmation Call حاة ائتمانية مرفوضة', 'حاله ائتماننبه مرفوضه', 'بناء علي الدراسة الائتمانية حالة ائتمانية مرفوضة'] as $yes) {
            $this->assertTrue(InstallmentRequest::isCreditRejectedReason($yes), $yes);
        }
        foreach (['Credit Limit Not allowed لا يوجد حد ائتماني', 'الطلب مرفوض من قبل ايسكور', 'وظيفه مرفوضه', ''] as $no) {
            $this->assertFalse(InstallmentRequest::isCreditRejectedReason($no), $no);
            $this->assertFalse(InstallmentRequest::isNotFoundReason($no), $no);
        }
        // an old reason saved as a JSON string
        $this->assertSame('credit_rejected', InstallmentRequest::rejectionStatus(InstallmentRequest::reasonText(json_encode('Credit Confirmation Call حالة ائتمانية مرفوضة'))));
    }
}
