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

/** Owner 2026-11-28: ranking on this month's requests, parked requests his only, his bot requests, Asfoora in the log. */
class OwnerRequests20261128Test extends TestCase
{
    use RefreshDatabase;

    private function request(Staff $staff, array $extra = []): InstallmentRequest
    {
        $brand = Brand::firstOrCreate(['name' => 'هوجان'], ['image' => 'x.png']);
        $machine = Machine::firstOrCreate(['name' => 'Z250'], ['brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::firstOrCreate(['name' => 'امان'], ['plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);

        return InstallmentRequest::create($extra + [
            'status' => 'new_request', 'request_type' => 'normal', 'staff_id' => $staff->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'محمد علي حسن', 'applicant_phone' => '0106010'.random_int(1000, 9999), 'applicant_national_id' => '2990101'.random_int(1000000, 9999999),
        ]);
    }

    private function staff(array $extra = []): Staff
    {
        return Staff::create($extra + ['name' => 'S'.uniqid(), 'email' => uniqid().'@x.com', 'password' => 'secret']);
    }

    public function test_the_ranking_counts_this_months_requests_and_old_ones_apart(): void
    {
        Queue::fake();
        $walaa = $this->staff(['name' => 'Walaa']);
        $hawi = $this->staff(['name' => 'Hawi']);
        $this->request($walaa);
        foreach (range(1, 3) as $i) {
            $this->request($walaa, ['status' => 'pending'])->forceFill(['created_at' => now()->subMonths(2)])->saveQuietly();
        }
        $this->request($hawi);
        $this->request($hawi);

        $widget = new \App\Filament\Widgets\StaffRequestsOverview();
        $data = (fn () => $this->buildViewData())->call($widget);
        $list = collect($data['staffList'])->keyBy('name');
        $this->assertSame(1, $list['Hawi']['rank']);
        $this->assertSame(1, $list['Walaa']['total']);
        $this->assertSame(3, $list['Walaa']['old']['total']);
        $this->assertSame(3, $list['Walaa']['old']['pending']);
        $this->assertStringContainsString('request_age', urldecode($list['Walaa']['old']['links']['total']));
    }

    public function test_only_the_owner_takes_a_parked_request(): void
    {
        Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $hold = $this->staff(['name' => 'متوقف', 'email' => 'hold@motogate.com']);
        $employee = $this->staff(['is_admin' => true]);
        $parked = $this->request($hold, ['status' => 'paused']);

        $this->actingAs($employee, 'filament');
        $this->assertSame('asked', \App\Domain\Applications\RequestTransfer::move($parked, $employee, $employee));
        $this->assertSame($hold->id, $parked->fresh()->staff_id);
        $parked->fresh()->update(['staff_id' => $employee->id]);
        $this->assertSame($hold->id, $parked->fresh()->staff_id);

        $this->actingAs($owner, 'filament');
        $this->assertSame('moved', \App\Domain\Applications\RequestTransfer::move($parked->fresh(), $employee, $owner));
        $this->assertSame($employee->id, $parked->fresh()->staff_id);
    }

    public function test_the_owners_bot_requests_land_as_new_requests(): void
    {
        Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $employee = $this->staff();
        $mine = $this->request($owner, ['status' => 'paused', 'request_type' => 'bot', 'bot_hold_at' => now()]);
        $theirs = $this->request($employee, ['status' => 'paused', 'request_type' => 'bot', 'bot_hold_at' => now()]);
        $this->assertSame('new_request', $mine->fresh()->status);
        $this->assertNull($mine->fresh()->bot_hold_at);
        $this->assertSame('paused', $theirs->fresh()->status);
    }

    public function test_an_asfoora_action_shows_in_the_requests_log(): void
    {
        Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $to = $this->staff();
        $request = $this->request($owner);
        $this->actingAs($owner, 'filament');

        \App\Domain\Asfoora\AsfooraTools::call('transfer_requests', ['ids' => [$request->id], 'to_staff' => (string) $to->id]);
        $this->assertSame($to->id, $request->fresh()->staff_id);
        $log = \Spatie\Activitylog\Models\Activity::where('subject_id', $request->id)->latest('id')->first();
        $this->assertSame('asfoora', $log->properties['via']);
        $this->assertSame($owner->id, $log->causer_id);

        // a change by hand is not marked
        $request->fresh()->update(['notes' => 'x']);
        $this->assertNull(\Spatie\Activitylog\Models\Activity::where('subject_id', $request->id)->latest('id')->first()->properties['via'] ?? null);
    }
}
