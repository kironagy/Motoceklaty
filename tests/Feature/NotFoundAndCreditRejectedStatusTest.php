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

/** Owner 2026-12-17: reject statuses «لم يستدل عليه» and «حالة ائتمانية مرفوضة». */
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
