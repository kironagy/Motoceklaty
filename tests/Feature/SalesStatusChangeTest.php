<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource\Pages\EditDelivery;
use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-12-06: «السيلز يقدر يغير حاله الطلب بتاعته لطلب ملغي وطلب جديد بس». */
class SalesStatusChangeTest extends TestCase
{
    use RefreshDatabase;

    private function request(Staff $staff, string $status): InstallmentRequest
    {
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::create(['name' => 'امان', 'plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);

        return InstallmentRequest::create([
            'status' => $status, 'staff_id' => $staff->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'محمد علي حسن', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567',
        ]);
    }

    public function test_sales_cancel_their_own_request_with_a_reason_or_make_it_new_and_nothing_else(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $this->actingAs($staff, 'filament');
        $request = $this->request($staff, 'pending');
        $request->forceFill(['status' => 'pending'])->saveQuietly();

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'approved'])
            ->call('save');
        $this->assertSame('pending', $request->refresh()->status);

        // a cancel needs the reason the customer hears
        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'canceled', 'checks_report' => ''])
            ->call('save')
            ->assertHasFormErrors(['checks_report']);
        $this->assertSame('pending', $request->refresh()->status);

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'canceled', 'checks_report' => 'العميل مش بيرد'])
            ->call('save')
            ->assertHasNoFormErrors();
        $request->refresh();
        $this->assertSame('canceled', $request->status);
        $this->assertStringContainsString('العميل مش بيرد', (string) \App\Filament\Resources\DeliveryResource::reasonText($request->checks_report));

        // Owner 2026-12-13: «طلب جديد» is the admins'; he makes it «انتظار»
        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'new_request'])
            ->call('save');
        $this->assertSame('canceled', $request->refresh()->status);

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['status' => 'new'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('new', $request->refresh()->status);
    }

    /** Owner 2026-12-26: «عايز اخلي الموظف يقدر يحول الطلب ل تم التعديل». */
    public function test_sales_make_their_own_request_edited(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $other = Staff::create(['name' => 'X', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $request = $this->request($staff, 'transferred');

        // a normal request, then a new bot request on hold
        foreach ([['status' => 'transferred'], ['status' => 'paused', 'request_type' => 'bot', 'bot_hold_at' => now()]] as $state) {
            $request->forceFill($state)->saveQuietly();

            $this->actingAs($other, 'filament');
            $this->assertFalse(EditDelivery::maySetStatus($request, 'edited'));

            $this->actingAs($staff, 'filament');
            Livewire::test(EditDelivery::class, ['record' => $request->id])
                ->assertFormFieldExists('status', fn ($field) => array_key_exists('edited', $field->getOptions()))
                ->fillForm(['status' => 'edited'])
                ->call('save')->assertHasNoFormErrors();
            $this->assertSame('edited', $request->refresh()->status);
        }
    }

    public function test_only_his_own_request(): void
    {
        $owner = Staff::create(['name' => 'O', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $other = Staff::create(['name' => 'X', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $request = $this->request($owner, 'pending');
        $this->actingAs($other, 'filament');

        $this->assertFalse(EditDelivery::maySetStatus($request, 'canceled'));
        $this->actingAs($owner, 'filament');
        $this->assertTrue(EditDelivery::maySetStatus($request, 'canceled'));
        $this->assertFalse(EditDelivery::maySetStatus($request, 'rejected'));
    }

    public function test_the_form_opens_on_the_request_s_own_status(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $this->actingAs($staff, 'filament');
        $request = $this->request($staff, 'new_request');
        $request->forceFill(['status' => 'new_request', 'checks_report' => ['aman' => 'برجاء ارسال العنوان']])->saveQuietly();

        $page = Livewire::test(EditDelivery::class, ['record' => $request->id]);
        $this->assertSame('new_request', $page->get('data.status'));
        $request->forceFill(['status' => 'paused'])->saveQuietly();
        $this->assertSame('paused', Livewire::test(EditDelivery::class, ['record' => $request->id])->get('data.status'));
    }

    public function test_cancelling_keeps_the_reason_already_written(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $this->actingAs($staff, 'filament');
        $request = $this->request($staff, 'new_request');
        $request->forceFill(['status' => 'new_request', 'request_type' => 'bot', 'checks_report' => ['aman' => 'برجاء ارسال العنوان']])->saveQuietly();

        Livewire::test(EditDelivery::class, ['record' => $request->id])->fillForm(['status' => 'canceled'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('canceled', $request->refresh()->status);
    }

    public function test_a_new_bot_request_on_hold_can_be_cancelled_by_its_own_sales(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $this->actingAs($staff, 'filament');
        $request = $this->request($staff, 'paused');
        $request->forceFill(['status' => 'paused', 'request_type' => 'bot', 'bot_hold_at' => now()])->saveQuietly();

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->assertFormFieldExists('status', fn ($field) => array_key_exists('canceled', $field->getOptions()))
            ->fillForm(['status' => 'canceled', 'checks_report' => 'العميل مش عايز'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('canceled', $request->refresh()->status);
    }
}
