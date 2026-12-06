<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource;
use App\Jobs\SendWhatsappStatusNotification;
use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Owner 2026-12-07: request status «استلم من برا». */
class DeliveredElsewhereStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_request_can_be_marked_delivered_elsewhere_quietly(): void
    {
        Queue::fake();
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        $request = InstallmentRequest::create(['status' => 'pending', 'staff_id' => $staff->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'applicant_name' => 'محمد', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567']);

        $request->update(['status' => 'delivered_elsewhere']);

        $this->assertSame('delivered_elsewhere', $request->fresh()->status);
        $this->assertSame('استلم من برا', DeliveryResource::STATUS_LABELS['delivered_elsewhere']);
        // nothing is sent to the customer for it
        Queue::assertNotPushed(SendWhatsappStatusNotification::class);
    }
}
