<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource\Pages\EditDelivery;
use App\Models\Brand;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** The request form: guarantors as a repeater, and the utility receipt photo. */
class DeliveryGuarantorsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stored_guarantor_shows_as_a_row_and_survives_a_save(): void
    {
        $request = $this->request(['guarantor_name' => 'علي حسن', 'guarantor_phone' => '01011111111']);

        $page = Livewire::test(EditDelivery::class, ['record' => $request->id]);
        $rows = array_values($page->get('data.guarantors'));

        $this->assertSame('علي حسن', $rows[0]['name']);

        $page->call('save')->assertHasNoFormErrors();

        $request->refresh();
        $this->assertSame('علي حسن', $request->guarantor_name);
        $this->assertSame('01011111111', $request->guarantors[0]['phone']);
    }

    public function test_guarantors_and_the_utility_receipt_are_saved(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $request = $this->request();

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm([
                'utility_receipt_file' => UploadedFile::fake()->image('receipt.jpg'),
                'guarantors' => [
                    ['name' => 'أول', 'phone' => '01011111111', 'guarantor_id_image' => [UploadedFile::fake()->image('id.jpg')]],
                    ['name' => 'تاني', 'phone' => '01022222222'],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $request->refresh();
        $this->assertStringStartsWith('installments/utility_receipts/', $request->utility_receipt_file);
        $this->assertCount(2, $request->guarantors);
        $this->assertSame('أول', $request->guarantor_name);
        $this->assertStringStartsWith('installments/guarantors/', $request->guarantor_id_image);

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->assertSee('تحميل وصل المرافق')
            ->set('data.guarantors', [])
            ->call('save')
            ->assertHasNoFormErrors();

        $request->refresh();
        $this->assertEmpty($request->guarantors);
        $this->assertNull($request->guarantor_name);
        $this->assertNull($request->guarantor_id_image);
    }

    public function test_an_employee_can_get_account_statement_photos_and_pdf(): void
    {
        Storage::fake(config('filament.default_filesystem_disk'));
        $request = $this->request(['work_status' => 'employee']);

        Livewire::test(EditDelivery::class, ['record' => $request->id])
            ->fillForm(['account_statement_files' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->create('b.pdf', 100, 'application/pdf')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $files = array_values($request->refresh()->account_statement_files);
        $this->assertCount(2, $files);
        $this->assertStringStartsWith('installments/account_statements/', $files[0]);
        $this->assertStringEndsWith('.pdf', $files[1]);
    }

    private function request(array $extra = []): InstallmentRequest
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $this->actingAs($staff, 'filament');

        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);
        InstallmentSystem::create(['name' => 'امان', 'plans' => [['months' => 24, 'interest' => 50]], 'administrative_fees' => 7, 'is_active' => true]);

        return InstallmentRequest::create($extra + [
            'status' => 'new', 'staff_id' => $staff->id, 'installment_type' => 'امان', 'months' => 24,
            'machine_id' => $machine->id, 'machine_installment_price' => 75000, 'deposit' => 15000,
            'applicant_name' => 'حسن محمد', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567',
        ]);
    }
}
