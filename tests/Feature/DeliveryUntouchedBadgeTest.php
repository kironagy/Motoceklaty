<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource;
use App\Filament\Resources\DeliveryResource\Pages\ListDeliveries;
use App\Models\InstallmentRequest;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** «متفتحش» on the requests list: 3 days with no action, in every status (owner 2026-12-30). */
class DeliveryUntouchedBadgeTest extends TestCase
{
    use RefreshDatabase;

    private Staff $staff;

    private int $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret', 'is_super_admin' => true, 'is_hitler' => true]);
        $brand = DB::table('brands')->insertGetId(['name' => 'b', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $this->machine = DB::table('machines')->insertGetId(['name' => 'm', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->staff, 'filament');
        $this->actingAs($this->staff);
    }

    private function request(array $data = []): InstallmentRequest
    {
        return InstallmentRequest::find(DB::table('installment_requests')->insertGetId($data + [
            'applicant_name' => 'عميل', 'applicant_phone' => '01000000000', 'installment_type' => 'امان', 'machine_id' => $this->machine,
            'months' => 24, 'status' => 'pending', 'staff_id' => $this->staff->id,
            'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]));
    }

    private function log(InstallmentRequest $request, array $attributes, ?int $causer, $at): void
    {
        DB::table('activity_log')->insert([
            'log_name' => 'installment_request', 'description' => 'updated', 'event' => 'updated',
            'subject_type' => InstallmentRequest::class, 'subject_id' => $request->id,
            'causer_type' => $causer ? Staff::class : null, 'causer_id' => $causer,
            'properties' => json_encode(['attributes' => $attributes, 'old' => $attributes]), 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function untouched(InstallmentRequest $request): bool
    {
        return InstallmentRequest::withRecentAction()->find($request->id)->isUntouched();
    }

    public function test_every_status_shows_it_in_the_table_and_the_cards(): void
    {
        foreach (array_keys(DeliveryResource::STATUS_LABELS) as $status) {
            $this->assertTrue($this->untouched($this->request(['status' => $status])), $status);
        }

        foreach (['table', 'cards'] as $mode) {
            Livewire::test(ListDeliveries::class, ['mode' => $mode])->assertSee('متفتحش');
        }
    }

    public function test_a_new_or_handled_request_does_not_show_it(): void
    {
        $this->request(['created_at' => now()->subDays(2)]);
        $this->request(['status_updated_at' => now()->subDay()]);
        $this->log($this->request(), ['notes' => 'x'], $this->staff->id, now()->subDay());
        $this->log($this->request(), ['staff_id' => 5], $this->staff->id, now()->subDay());
        $this->log($this->request(), ['applicant_phone' => '010'], null, now()->subDay());

        foreach (['table', 'cards'] as $mode) {
            Livewire::test(ListDeliveries::class, ['mode' => $mode])->assertDontSee('متفتحش');
        }
    }

    public function test_old_actions_and_the_systems_own_move_do_not_hide_it(): void
    {
        $old = $this->request(['status_updated_at' => now()->subDays(4)]);
        $this->log($old, ['notes' => 'x'], $this->staff->id, now()->subDays(4));
        $this->assertTrue($this->untouched($old));

        $parked = $this->request();
        $this->log($parked, ['staff_id' => 5], null, now()->subHour());
        $this->assertTrue($this->untouched($parked));

        // a real action on it takes the mark off
        $old->update(['notes' => 'كلمته']);
        $this->assertFalse($this->untouched($old));
    }
}
