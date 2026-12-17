<?php

namespace Tests\Feature;

use App\Filament\Resources\TreasuryExpenseResource;
use App\Filament\Resources\TreasuryExpenseResource\Pages\{EditTreasuryExpense, ListTreasuryExpenses, ViewTreasuryExpense};
use App\Models\{Inventory, Letter, Product, Staff, TreasuryExpense, Warehouse};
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

        $this->assertEquals(['income' => 55000.0, 'remaining' => 300.0, 'sales' => 2, 'expenses' => 2050.5, 'items' => 2, 'balance' => 52949.5], $december[$this->a->id]);
        $this->assertEquals(-700.0, $december[$this->b->id]['balance']);
        $this->assertEquals(-1000.0, Treasury::totals([$this->a->id], Treasury::parseMonth('2026-11'))[$this->a->id]['balance']);
        $this->assertSame(['2026-12', '2026-11'], Treasury::months([$this->a->id])->map->format('Y-m')->all());
    }

    public function test_the_list_shows_the_total_and_follows_the_month(): void
    {
        $this->get(TreasuryExpenseResource::getUrl('index'))->assertOk()->assertSee('treasury.css', false);

        Livewire::test(ListTreasuryExpenses::class)
            ->assertSee('52,249.50')->assertSee('Showroom A')->assertSee('Showroom B')
            ->set('month', '2026-11')->assertSee('-1,000')->assertSee('من غير حركة')
            ->set('month', "2026-99' OR 1=1")->assertSee('52,249.50');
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
            ->assertSee('52,949.50')->assertSee('Rent')->assertSee('Cash Customer')->assertSee('مرتجع')
            ->assertDontSee('November item')
            ->set('month', '2026-11')->assertSee('November item')->assertSee('November Customer')->assertDontSee('Rent');
    }

    public function test_a_showroom_user_sees_and_opens_only_his_showroom(): void
    {
        $staff = Staff::create(['name' => 'Clerk', 'email' => 'c@x.test', 'password' => 'secret', 'warehouse_id' => $this->a->id,
            'permissions' => ['TreasuryExpenseResource' => ['view', 'show']]]);
        $this->actingAs($staff, 'filament');

        Livewire::test(ListTreasuryExpenses::class)->assertSee('Showroom A')->assertDontSee('Showroom B')->assertDontSee('صرف النهارده')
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
