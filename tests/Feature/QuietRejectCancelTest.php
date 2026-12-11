<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource\Pages\EditDelivery;
use App\Filament\Resources\DeliveryResource\Pages\ListDeliveries;
use App\Jobs\SendWhatsappStatusNotification;
use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-12-11: a reject / cancel tells the customer only when staff switch the message on. */
class QuietRejectCancelTest extends TestCase
{
    use RefreshDatabase;

    private Staff $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->admin = Staff::create(['name' => 'A', 'email' => uniqid().'@x.com', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $this->actingAs($this->admin, 'filament');
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::create(['name' => 'امان', 'plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);
    }

    private function request(): InstallmentRequest
    {
        return InstallmentRequest::create([
            'status' => 'pending', 'staff_id' => $this->admin->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => Machine::first()->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'محمد علي حسن', 'applicant_phone' => '0106010'.random_int(1000, 9999), 'applicant_national_id' => '2990101'.random_int(1000000, 9999999),
        ]);
    }

    private function messages(string $status): int
    {
        return Queue::pushed(SendWhatsappStatusNotification::class, fn ($job) => $job->status === $status)->count();
    }

    public function test_the_form_sends_the_reject_message_only_when_switched_on(): void
    {
        $quiet = $this->request();
        Livewire::test(EditDelivery::class, ['record' => $quiet->id])
            ->fillForm(['status' => 'rejected', 'checks_report' => 'رفض أمان'])
            ->assertFormFieldIsVisible('notify_customer')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('rejected', $quiet->refresh()->status);
        $this->assertSame(0, $this->messages('rejected'));

        $loud = $this->request();
        Livewire::test(EditDelivery::class, ['record' => $loud->id])
            ->fillForm(['status' => 'canceled', 'checks_report' => 'العميل مش عايز', 'notify_customer' => true])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(1, $this->messages('canceled'));

        // other statuses still tell him as before
        $approved = $this->request();
        Livewire::test(EditDelivery::class, ['record' => $approved->id])
            ->fillForm(['status' => 'approved'])
            ->assertFormFieldIsHidden('notify_customer')
            ->call('save');
        $this->assertSame(1, $this->messages('approved'));
    }

    public function test_the_bulk_change_follows_the_switch(): void
    {
        $a = $this->request();
        $b = $this->request();

        Livewire::test(ListDeliveries::class)
            ->callTableBulkAction('bulk_change_status', [$a, $b], data: ['status' => 'rejected', 'notify_customer' => false]);
        $this->assertSame(['rejected', 'rejected'], [$a->refresh()->status, $b->refresh()->status]);
        $this->assertSame(0, $this->messages('rejected'));

        Livewire::test(ListDeliveries::class)
            ->callTableBulkAction('bulk_change_status', [$a, $b], data: ['status' => 'canceled', 'notify_customer' => true]);
        $this->assertSame(2, $this->messages('canceled'));
    }
}
