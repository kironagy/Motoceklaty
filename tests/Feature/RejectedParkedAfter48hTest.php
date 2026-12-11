<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Owner 2026-12-11: a rejected request moves to «مرفوض» after 48 hours, not the moment it is rejected. */
class RejectedParkedAfter48hTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_rejected_request_stays_with_its_employee_for_48_hours(): void
    {
        Queue::fake();
        $employee = Staff::create(['name' => 'E', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $parking = Staff::create(['name' => 'مرفوض', 'email' => 'reject@motogate.com', 'password' => 'secret']);
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::create(['name' => 'امان', 'plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);
        $request = InstallmentRequest::create([
            'status' => 'pending', 'staff_id' => $employee->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'محمد علي حسن', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567',
        ]);

        $request->update(['status' => 'rejected']);
        $this->assertSame($employee->id, (int) $request->refresh()->staff_id);

        $this->artisan('requests:transfer-expired-paused')->assertSuccessful();
        $this->assertSame($employee->id, (int) $request->refresh()->staff_id);

        $this->travel(49)->hours();
        $this->artisan('requests:transfer-expired-paused')->assertSuccessful();
        $this->assertSame($parking->id, (int) $request->refresh()->staff_id);
    }
}
