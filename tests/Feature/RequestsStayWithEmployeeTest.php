<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Owner 2027-01-02: no request is pulled from its employee, whatever its status. */
class RequestsStayWithEmployeeTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_status_moves_a_request_away_from_its_employee(): void
    {
        Queue::fake();
        $employee = Staff::create(['name' => 'E', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        foreach (array_unique(array_column(InstallmentRequest::PARKING_ACCOUNTS, 0)) as $email) {
            Staff::create(['name' => $email, 'email' => $email, 'password' => 'secret']);
        }
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::create(['name' => 'امان', 'plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);
        $request = InstallmentRequest::create([
            'status' => 'pending', 'staff_id' => $employee->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'محمد علي حسن', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567',
        ]);

        foreach (array_keys(InstallmentRequest::PARKING_ACCOUNTS) as $status) {
            $request->update(['status' => $status]);
            $this->assertSame($status, $request->refresh()->status);
            $this->assertSame($employee->id, (int) $request->staff_id, $status);
        }
    }

    public function test_the_job_that_pulled_requests_is_gone(): void
    {
        $this->assertArrayNotHasKey('requests:transfer-expired-paused', Artisan::all());
        foreach (app(Schedule::class)->events() as $event) {
            $this->assertStringNotContainsString('transfer-expired', (string) $event->command);
        }
    }
}
