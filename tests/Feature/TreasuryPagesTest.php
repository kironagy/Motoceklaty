<?php

namespace Tests\Feature;

use App\Filament\Resources\TreasuryExpenseResource;
use App\Filament\Resources\TreasuryExpenseResource\Pages\{EditTreasuryExpense, ListTreasuryExpenses, ViewTreasuryExpense};
use App\Models\{EmployeeAdvanceRequest, Inventory, Letter, Product, Staff, TreasuryExpense, Warehouse};
use App\Support\Treasury;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-12-17: the treasury's new look - a month at a time, with the same figures as before. */
class TreasuryPagesTest extends TestCase
{
    use RefreshDatabase;

    private Staff $owner;

    private Warehouse $a;

    private Warehouse $b;

    private TreasuryExpense $december;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 12:00:00');

        $this->owner = Staff::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret', 'is_hitler' => true]);
        $this->a = Warehouse::create(['name' => 'Showroom A']);
        $this->b = Warehouse::create(['name' => 'Showroom B']);
        $this->actingAs($this->owner, 'filament');

        // cash: paid + fees; installment: paid only
        $this->letter($this->a, 'Cash Customer', ['cash' => 50000, 'paid' => 50000, 'admin_fees' => 1000]);
        $this->letter($this->a, 'Installment Customer', ['cash' => null, 'paid' => 4000, 'admin_fees' => 700, 'remaining' => 300]);
        $this->letter($this->a, 'November Customer', ['paid' => 9000], '2026-11-30 23:59:00');

        $this->december = $this->expense($this->a, '2026-12-05', ['Rent' => 2000, 'Tea' => 50.5]);
        $this->expense($this->a, '2026-11-02', ['November item' => 10000]);
        $this->expense($this->b, '2026-12-31', ['B item' => 700]);
    }

    public function test_the_figures_of_a_month(): void
    {
        $december = Treasury::totals([$this->a->id, $this->b->id], Treasury::parseMonth('2026-12'));

        $this->assertEquals(['income' => 55700.0, 'deposits' => 0.0, 'remaining' => 300.0, 'sales' => 2, 'expenses' => 2050.5, 'items' => 2, 'balance' => 53649.5], $december[$this->a->id]);
        $this->assertEquals(-700.0, $december[$this->b->id]['balance']);
        $this->assertEquals(-1000.0, Treasury::totals([$this->a->id], Treasury::parseMonth('2026-11'))[$this->a->id]['balance']);
        $this->assertSame(['2026-12', '2026-11'], Treasury::months([$this->a->id])->map->format('Y-m')->all());
    }

    public function test_the_list_shows_the_total_and_follows_the_month(): void
    {
        $this->get(TreasuryExpenseResource::getUrl('index'))->assertOk()->assertSee('treasury.css', false);

        Livewire::test(ListTreasuryExpenses::class)
            ->assertSee('52,949.50')->assertSee('Showroom A')->assertSee('Showroom B')
            ->set('month', '2026-11')->assertSee('-1,000')->assertSee('من غير حركة')
            ->set('month', "2026-99' OR 1=1")->assertSee('52,949.50');
    }

    public function test_opening_the_list_creates_no_record_and_the_button_creates_one(): void
    {
        $page = Livewire::test(ListTreasuryExpenses::class);
        $this->assertSame(3, TreasuryExpense::count());

        $page->call('openToday', $this->a->id)->assertRedirect();
        Livewire::test(ListTreasuryExpenses::class)->call('openToday', $this->a->id);
        $this->assertSame(1, TreasuryExpense::whereDate('expense_date', '2026-12-17')->count());
    }

    public function test_the_details_open_on_the_records_month_and_switch(): void
    {
        Livewire::test(ViewTreasuryExpense::class, ['record' => $this->december->id])
            ->assertSee('53,649.50')->assertSee('Rent')->assertSee('Cash Customer')->assertSee('مرتجع')
            ->assertDontSee('November item')
            ->set('month', '2026-11')->assertSee('November item')->assertSee('November Customer')->assertDontSee('Rent');
    }

    public function test_a_showroom_user_sees_and_opens_only_his_showroom(): void
    {
        $staff = Staff::create(['name' => 'Clerk', 'email' => 'c@x.test', 'password' => 'secret', 'warehouse_id' => $this->a->id,
            'permissions' => ['TreasuryExpenseResource' => ['view', 'show']]]);
        $this->actingAs($staff, 'filament');

        Livewire::test(ListTreasuryExpenses::class)->assertSee('Showroom A')->assertDontSee('Showroom B')->assertDontSee('صرف / إيداع')
            ->call('openToday', $this->a->id)->assertForbidden();
        Livewire::test(ListTreasuryExpenses::class)->call('openToday', $this->b->id)->assertForbidden();

        $this->get(TreasuryExpenseResource::getUrl('view', ['record' => $this->december]))->assertOk()->assertDontSee('letters/', false);
        $this->get(TreasuryExpenseResource::getUrl('view', ['record' => TreasuryExpense::where('warehouse_id', $this->b->id)->first()]))->assertNotFound();
    }

    public function test_the_edit_page_still_saves_the_items(): void
    {
        $editor = Livewire::test(EditTreasuryExpense::class, ['record' => $this->december->id])->assertSuccessful();
        $key = array_key_first($editor->get('data.items'));
        $editor->set("data.items.{$key}.amount", 2500)->call('save')->assertHasNoFormErrors();

        $this->assertEquals(2550.5, $this->december->fresh()->total_amount);
    }

    public function test_a_deposit_is_income(): void
    {
        $this->december->deposits()->create(['title' => 'Owner top up', 'amount' => 1000, 'created_by' => $this->owner->id]);

        $totals = Treasury::totals([$this->a->id], Treasury::parseMonth('2026-12'))[$this->a->id];
        $this->assertEquals([56700.0, 1000.0, 54649.5], [$totals['income'], $totals['deposits'], $totals['balance']]);

        Livewire::test(ViewTreasuryExpense::class, ['record' => $this->december->id])
            ->assertSee('Owner top up')->assertSee('54,649.50')->assertSee('المسحوب من الشركة')
            ->assertSee('/admin/letters/', false)->assertDontSee('print-sale', false);
    }

    public function test_an_advance_follows_its_item_into_the_salary(): void
    {
        $clerk = Staff::create(['name' => 'Clerk', 'email' => 'c@x.test', 'password' => 'secret', 'is_showroom_employee' => true]);
        $item = $this->december->items()->create(['category' => 'advance', 'employee_id' => $clerk->id, 'amount' => 500, 'created_by' => $this->owner->id]);

        $this->assertSame('سلف - Clerk', $item->expense_item);
        $advance = EmployeeAdvanceRequest::sole();
        $this->assertEquals([$clerk->id, 500, 'approved', '2026-12-05'], [$advance->staff_id, $advance->amount, $advance->status, $advance->request_date->toDateString()]);

        $item->update(['amount' => 800]);
        $this->december->update(['expense_date' => '2026-11-05']);
        $this->assertEquals([800, '2026-11-05'], [$advance->fresh()->amount, $advance->fresh()->request_date->toDateString()]);

        $item->update(['category' => 'parts']);
        $this->assertSame(0, EmployeeAdvanceRequest::count());

        $item->update(['category' => 'advance', 'employee_id' => $clerk->id]);
        $this->december->delete();
        $this->assertSame(0, EmployeeAdvanceRequest::count());
    }

    public function test_the_page_adds_a_category_item_and_a_deposit(): void
    {
        Livewire::test(EditTreasuryExpense::class, ['record' => $this->december->id])
            ->set('data.items.new', ['category' => 'transport', 'amount' => 100, 'created_by' => $this->owner->id])
            ->set('data.deposits.new', ['title' => 'Top up', 'amount' => 300, 'created_by' => $this->owner->id])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame('نقل', $this->december->items()->latest('id')->first()->expense_item);
        $this->assertSame('Top up', $this->december->deposits()->sole()->title);
        $this->assertEquals(2150.5, $this->december->fresh()->total_amount);
    }

    public function test_the_payment_type_decides_cash_and_the_installment_deal_is_spelled_out(): void
    {
        // new sales have no «كاش» amount: the type says what they are
        $this->letter($this->a, 'Typed Cash', ['payment_type' => 'cash', 'paid' => 3000, 'admin_fees' => 200]);
        $this->letter($this->a, 'Typed Installment', ['payment_type' => 'installment', 'withdrawn_amount' => 28000, 'paid' => 21960, 'admin_fees' => 1960, 'remaining' => 0]);

        $totals = Treasury::totals([$this->a->id], Treasury::parseMonth('2026-12'))[$this->a->id];
        $this->assertEquals(55700 + 3200 + 23920, $totals['income']);

        Livewire::test(ViewTreasuryExpense::class, ['record' => $this->december->id])
            ->assertSee('المسحوب من الشركة')->assertSee('28,000')->assertSee('أخدته من العميل')->assertSee('الإجمالي في الخزنة')->assertSee('23,920')
            ->assertSee('المدفوع')->assertSee('مفيش باقي');
    }

    private function letter(Warehouse $warehouse, string $customer, array $money, string $at = '2026-12-03 10:00:00'): void
    {
        $product = Product::firstOrCreate(['name' => 'Machine']);
        $inventory = Inventory::firstOrCreate(['warehouse_id' => $warehouse->id, 'product_id' => $product->id]);
        $letter = Letter::create(['inventory_id' => $inventory->id, 'warehouse_id' => $warehouse->id, 'customer_name' => $customer] + $money);
        $letter->forceFill(['created_at' => $at])->save();
    }

    private function expense(Warehouse $warehouse, string $date, array $items): TreasuryExpense
    {
        $expense = TreasuryExpense::create(['staff_id' => $this->owner->id, 'warehouse_id' => $warehouse->id, 'expense_date' => $date, 'total_amount' => array_sum($items)]);
        foreach ($items as $name => $amount) {
            $expense->items()->create(['expense_item' => $name, 'amount' => $amount, 'created_by' => $this->owner->id]);
        }

        return $expense;
    }
}
