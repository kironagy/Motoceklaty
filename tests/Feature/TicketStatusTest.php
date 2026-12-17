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

/** Owner 2026-12-17: request status «تيكت» - rejected because he has a rejected request before. */
class TicketStatusTest extends TestCase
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

    public function test_a_reject_for_a_rejected_request_before_becomes_ticket_and_he_hears_the_reject(): void
    {
        Queue::fake();
        $request = $this->request();

        $request->update(['status' => 'rejected', 'checks_report' => ['aman' => 'أمان قال: عفواً العميل لدية طلب مرفوض من قبل لذلك لا يمكن عمل طلب تقسيط له الأن.']]);

        $this->assertSame('ticket', $request->fresh()->status);
        $this->assertSame('تيكت', DeliveryResource::STATUS_LABELS['ticket']);
        Queue::assertPushed(SendWhatsappStatusNotification::class, fn ($job) => $job->status === 'ticket');
        $this->assertStringContainsString('ما وافقتش على طلب التقسيط', app(StaffDecisionService::class)->message($request->fresh(), 'ticket', 'لدية طلب مرفوض من قبل'));
    }

    public function test_the_reason_written_after_the_reject_moves_it_too(): void
    {
        Queue::fake();
        $request = $this->request();
        $request->update(['status' => 'rejected']);
        $this->assertSame('rejected', $request->fresh()->status);

        $request->update(['checks_report' => ['العميل عنده طلب مرفوض قبل كده عند أمان']]);

        $this->assertSame('ticket', $request->fresh()->status);
    }

    public function test_other_rejects_stay_rejected(): void
    {
        Queue::fake();
        $request = $this->request();

        $request->update(['status' => 'rejected', 'checks_report' => ['الطلب مرفوض من قبل ايسكور']]);

        // not «تيكت»: an I-Score reject (its own status since 2026-12-17)
        $this->assertSame('iscore_rejected', $request->fresh()->status);
    }

    public function test_the_reason_words(): void
    {
        foreach ([
            'أمان قال: عفواً العميل لدية طلب مرفوض من قبل لذلك لا يمكن عمل طلب تقسيط له الأن.',
            'العميل عنده طلب مرفوض قبل كده عند أمان',
            'مرفوض ايسكور | العميل لديه طلب مرفوض من قبل لذلك',
            'Rejected السبب: Missing Document مرفوض بناء علي الطلب السابق 26116833483',
        ] as $yes) {
            $this->assertTrue(InstallmentRequest::isPriorRejectionReason($yes), $yes);
        }

        foreach ([
            'الطلب مرفوض من قبل ايسكور',
            'الطلب مرفوض من قبل الاي سكور',
            'وظيفه مرفوضه',
            'مرفوض ايسكور',
            '',
        ] as $no) {
            $this->assertFalse(InstallmentRequest::isPriorRejectionReason($no), $no);
        }
    }
}
