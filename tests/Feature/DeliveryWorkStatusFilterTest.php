<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource\Pages\ListDeliveries;
use App\Models\InstallmentRequest;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** The requests list shows one work status at a time - for hitler only (owner 2026-12-23). */
class DeliveryWorkStatusFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_work_status_lists_only_its_requests(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret', 'is_super_admin' => true, 'is_hitler' => true]);
        $brand = DB::table('brands')->insertGetId(['name' => 'b', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'm', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);

        $requests = collect(['employee', 'pension', 'self_employed', 'no_income_proof', null])->map(fn ($work, $i) => InstallmentRequest::find(
            DB::table('installment_requests')->insertGetId([
                'applicant_name' => 'عميل '.$i, 'applicant_phone' => '0100000000'.$i, 'installment_type' => 'امان', 'machine_id' => $machine,
                'months' => 24, 'status' => 'pending', 'staff_id' => $staff->id, 'work_status' => $work, 'created_at' => now(), 'updated_at' => now(),
            ])));
        $this->actingAs($staff, 'filament');
        $this->actingAs($staff);

        foreach (['table', 'cards'] as $mode) {
            $page = Livewire::test(ListDeliveries::class, ['mode' => $mode])->assertCanSeeTableRecords($requests);

            foreach ($requests as $request) {
                $page->filterTable('work_status', $request->work_status ?? '__none__')
                    ->assertCanSeeTableRecords([$request])
                    ->assertCanNotSeeTableRecords($requests->reject(fn ($r) => $r->is($request)));
            }
        }

        // anyone else: no filter, and a filter typed in the link changes nothing
        $admin = Staff::create(['name' => 'A', 'email' => uniqid().'@x.com', 'password' => 'secret', 'is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($admin, 'filament');
        $this->actingAs($admin);

        $page = Livewire::withQueryParams(['tableFilters' => ['work_status' => ['value' => 'pension']]])->test(ListDeliveries::class, ['mode' => 'table']);
        $this->assertArrayNotHasKey('work_status', $page->instance()->getTable()->getFilters());
        $page->assertCanSeeTableRecords($requests);
    }
}
