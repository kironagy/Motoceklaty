<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource\Pages\EditDelivery;
use App\Filament\Resources\DeliveryResource\Pages\ListDeliveries;
use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-12-30: «رقم طلب امان» is required when a request goes «تحت الاستعلام», not on older ones. */
class AmanRefRequiredTest extends TestCase
{
    use RefreshDatabase;

    private Staff $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = Staff::create(['name' => 'A', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $this->admin->forceFill(['is_admin' => true, 'is_super_admin' => true])->save();
        $this->actingAs($this->admin, 'filament');
    }

    private function request(string $status, string $type = 'امان', string $phone = '01060104481', string $nid = '29901011234567'): InstallmentRequest
    {
        $brand = Brand::firstOrCreate(['name' => 'هوجان'], ['image' => 'x.png']);
        $machine = Machine::firstOrCreate(['name' => 'Z250'], ['brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::firstOrCreate(['name' => $type], ['plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);
        $request = InstallmentRequest::create([
            'staff_id' => $this->admin->id, 'installment_type' => $type, 'months' => 24,
            'machine_id' => $machine->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'محمد علي حسن', 'applicant_phone' => $phone, 'applicant_national_id' => $nid,
        ]);
        $request->forceFill(['status' => $status])->saveQuietly();

        return $request;
    }

    public function test_moving_to_inquiry_needs_the_number(): void
    {
        $request = $this->request('new_request');

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->assertFormFieldIsHidden('aman_ref')
            ->fillForm(['status' => 'pending'])
            ->assertFormFieldIsVisible('aman_ref')
            ->call('save')->assertHasFormErrors(['aman_ref' => 'required']);
        $this->assertSame('new_request', $request->refresh()->status);

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'pending'])
            ->fillForm(['aman_ref' => '26116832162'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['pending', '26116832162'], [$request->refresh()->status, $request->aman_ref]);

        // once written it is not emptied
        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['aman_ref' => ''])
            ->call('save')->assertHasFormErrors(['aman_ref' => 'required']);
    }

    public function test_an_older_request_under_inquiry_saves_without_it(): void
    {
        $request = $this->request('pending');

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->assertFormFieldIsVisible('aman_ref')
            ->fillForm(['notes' => 'كلمت العميل'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('كلمت العميل', $request->refresh()->notes);
    }

    public function test_another_company_does_not_need_it(): void
    {
        $request = $this->request('new_request', 'مايلو');

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'pending'])
            ->assertFormFieldIsHidden('aman_ref')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('pending', $request->refresh()->status);
    }

    public function test_the_bulk_change_leaves_requests_without_a_number(): void
    {
        $without = $this->request('new_request');
        $with = $this->request('new_request', 'امان', '01060104482', '29901011234568');
        $with->forceFill(['aman_ref' => '555'])->saveQuietly();

        Livewire::test(ListDeliveries::class)
            ->callTableBulkAction('bulk_change_status', [$without, $with], data: ['status' => 'pending']);

        $this->assertSame('new_request', $without->refresh()->status);
        $this->assertSame('pending', $with->refresh()->status);
    }
}
