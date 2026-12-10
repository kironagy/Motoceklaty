<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource;
use App\Models\InstallmentRequest;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 2026-12-10: a paused request moved to an employee stays editable by him after 48 hours. */
class PausedRequestNoLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_old_paused_request_is_still_editable_by_its_employee(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $brand = DB::table('brands')->insertGetId(['name' => 'b', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'm', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('installment_requests')->insertGetId([
            'applicant_name' => 'عميل', 'applicant_phone' => '01000000001', 'installment_type' => 'امان', 'machine_id' => $machine,
            'months' => 24, 'status' => 'paused', 'staff_id' => $staff->id, 'employee_editable' => false,
            'status_updated_at' => now()->subDays(5), 'staff_assigned_at' => now()->subDays(4),
            'created_at' => now()->subDays(6), 'updated_at' => now()->subDays(4),
        ]);
        $this->actingAs($staff, 'filament');

        $this->assertTrue(DeliveryResource::canEdit(InstallmentRequest::find($id)));
    }
}
