<?php

namespace Tests\Feature;

use App\Domain\Asfoora\AsfooraTools;
use App\Models\AsfooraAction;
use App\Models\AsfooraChat;
use App\Models\EmployeeAdvanceRequest;
use App\Models\Staff;
use App\Models\TreasuryExpense;
use App\Models\TreasuryExpenseItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 2026-12-01: «عايز اقدر اتحكم ف اي حاجه ف السيستم من خلال عصفوره» - prepared, applied on «نفّذ». */
class AsfooraRecordChangesTest extends TestCase
{
    use RefreshDatabase;

    private Staff $owner;

    private Staff $mahmoud;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        $this->owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $this->mahmoud = Staff::create(['name' => 'Mahmoud', 'email' => 'm@x.test', 'password' => 'secret', 'monthly_salary' => 6000]);
        $this->actingAs($this->owner, 'filament');
        AsfooraTools::$chatId = AsfooraChat::create(['staff_id' => $this->owner->id])->id;
    }

    private function prepare(array $ops): array
    {
        return AsfooraTools::call('record_change', ['operations' => $ops]);
    }

    public function test_an_approval_waits_for_his_word_and_records_who_decided(): void
    {
        $advance = EmployeeAdvanceRequest::create(['staff_id' => $this->mahmoud->id, 'amount' => 500, 'request_date' => '2026-12-01', 'reason' => 'ظروف']);

        $r = $this->prepare([['model' => 'advance', 'action' => 'update', 'id' => $advance->id, 'fields' => ['status' => 'approved', 'amount' => 700]]]);

        $this->assertSame('pending', $advance->fresh()->status);
        $this->assertStringContainsString('pending ← approved', $r['preview'][0]);
        $action = AsfooraAction::findOrFail($r['_action']);

        $result = AsfooraTools::applyAction($action, $this->owner->id);

        $this->assertSame(1, $result['done']);
        $advance->refresh();
        $this->assertSame(['approved', 700.0, $this->owner->id], [$advance->status, (float) $advance->amount, (int) $advance->reviewed_by]);
        $this->assertSame('applied', $action->fresh()->status);

        // owner 2026-12-01: the log says who asked, through her
        $log = \Spatie\Activitylog\Models\Activity::where('subject_type', EmployeeAdvanceRequest::class)->sole();
        $this->assertSame([$this->owner->id, 'asfoora', 'approved', 'pending'], [(int) $log->causer_id, $log->properties['via'], $log->properties['attributes']['status'], $log->properties['old']['status']]);
    }

    public function test_protected_fields_and_other_tools_jobs_are_refused(): void
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('installment_requests')->insertGetId(['applicant_name' => 'عميل', 'applicant_phone' => '01000000001', 'installment_type' => 'امان', 'machine_id' => $machine,
            'months' => 24, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertStringContainsString('change_status', $this->prepare([['model' => 'request', 'action' => 'update', 'id' => $id, 'fields' => ['status' => 'paused']]])['error']);
        $this->assertStringContainsString('password', $this->prepare([['model' => 'staff', 'action' => 'update', 'id' => $this->mahmoud->id, 'fields' => ['password' => 'x']]])['error']);
        $this->assertArrayHasKey('error', $this->prepare([['model' => 'staff', 'action' => 'update', 'id' => $this->mahmoud->id, 'fields' => ['is_hitler' => 1]]]));
        $this->assertArrayHasKey('error', $this->prepare([['model' => 'staff', 'action' => 'delete', 'id' => $this->owner->id]])); // never an owner
        $this->assertArrayHasKey('error', $this->prepare([['model' => 'payments', 'action' => 'create', 'fields' => ['x' => 1]]]));
        $this->assertSame(0, AsfooraAction::count());

        // a plain field of a request is fine
        $r = $this->prepare([['model' => 'request', 'action' => 'update', 'id' => $id, 'fields' => ['applicant_phone' => '01000000009']]]);
        AsfooraTools::applyAction(AsfooraAction::findOrFail($r['_action']), $this->owner->id);
        $this->assertSame('01000000009', DB::table('installment_requests')->where('id', $id)->value('applicant_phone'));
    }

    public function test_an_expense_and_its_items_go_together(): void
    {
        $warehouse = DB::table('warehouses')->insertGetId(['name' => 'العمرانية', 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->prepare([
            ['model' => 'expense', 'action' => 'create', 'fields' => ['staff_id' => $this->owner->id, 'warehouse_id' => $warehouse, 'total_amount' => 150, 'expense_date' => '2026-12-01']],
            ['model' => 'expense_item', 'action' => 'create', 'fields' => ['treasury_expense_id' => '@0', 'expense_item' => 'شاي', 'amount' => 50]],
            ['model' => 'expense_item', 'action' => 'create', 'fields' => ['treasury_expense_id' => '@0', 'expense_item' => 'مواصلات', 'amount' => 100]],
        ]);
        $this->assertSame(0, TreasuryExpense::count());

        AsfooraTools::applyAction(AsfooraAction::findOrFail($r['_action']), $this->owner->id);

        $expense = TreasuryExpense::sole();
        // a model with its own log is marked too, and not logged twice
        $logs = \Spatie\Activitylog\Models\Activity::where('subject_type', TreasuryExpense::class)->where('subject_id', $expense->id)->where('event', 'created')->get();
        $this->assertCount(1, $logs);
        $this->assertSame('asfoora', $logs[0]->properties['via']);
        $this->assertSame([$expense->id, $expense->id], TreasuryExpenseItem::pluck('treasury_expense_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_a_record_changed_since_the_preview_is_left_alone(): void
    {
        $advance = EmployeeAdvanceRequest::create(['staff_id' => $this->mahmoud->id, 'amount' => 500, 'request_date' => '2026-12-01', 'reason' => 'x']);
        $r = $this->prepare([['model' => 'advance', 'action' => 'update', 'id' => $advance->id, 'fields' => ['amount' => 700]]]);
        $advance->update(['amount' => 600]); // someone edited it meanwhile

        $result = AsfooraTools::applyAction(AsfooraAction::findOrFail($r['_action']), $this->owner->id);

        $this->assertSame([0, ['advance #'.$advance->id]], [$result['done'], $result['skipped']]);
        $this->assertSame(600.0, (float) $advance->fresh()->amount);
    }

    public function test_a_watch_cannot_prepare_and_a_missing_piece_cannot_move(): void
    {
        $this->assertArrayHasKey('error', AsfooraTools::call('move_machine', ['inventory_item_id' => 999, 'to_warehouse_id' => 1]));
        auth('filament')->logout();
        $this->assertArrayHasKey('error', $this->prepare([['model' => 'bonus', 'action' => 'create', 'fields' => ['staff_id' => $this->mahmoud->id, 'amount' => 100]]]));
    }

    public function test_the_page_shows_the_prepared_change_with_its_button(): void
    {
        $advance = EmployeeAdvanceRequest::create(['staff_id' => $this->mahmoud->id, 'amount' => 500, 'request_date' => '2026-12-01', 'reason' => 'x']);
        $r = $this->prepare([['model' => 'advance', 'action' => 'update', 'id' => $advance->id, 'fields' => ['status' => 'approved']]]);
        $chat = AsfooraChat::findOrFail(AsfooraTools::$chatId);
        $chat->messages()->create(['role' => 'user', 'content' => 'وافق على سلفة محمود']);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'جهزت الموافقة', 'meta' => ['action_id' => $r['_action']]]);

        \Livewire\Livewire::test(\App\Filament\Pages\Asfoora::class)->call('openChat', $chat->id)
            ->assertSee('تغيير في السيستم')->assertSee('تعديل طلب سلفة #'.$advance->id)
            ->call('applyAction', $r['_action']);

        $this->assertSame('approved', $advance->fresh()->status);
    }

    /** Owner 2026-12-01: «امسح يوزر حسام تي ورودينا» - and he is told what goes with them */
    public function test_an_employee_is_deleted_on_his_word_after_being_told_what_goes_with_him(): void
    {
        EmployeeAdvanceRequest::create(['staff_id' => $this->mahmoud->id, 'amount' => 500, 'request_date' => '2026-12-01', 'reason' => 'x']);
        \App\Models\EmployeeBonus::create(['staff_id' => $this->mahmoud->id, 'amount' => 100, 'bonus_date' => '2026-12-01', 'reason' => 'x']);

        $r = $this->prepare([['model' => 'staff', 'action' => 'delete', 'id' => $this->mahmoud->id]]);

        $this->assertStringContainsString('1 سلفة، 1 مكافأة', $r['preview'][0]);
        $this->assertNotNull(Staff::find($this->mahmoud->id));
        AsfooraTools::applyAction(AsfooraAction::findOrFail($r['_action']), $this->owner->id);
        $this->assertNull(Staff::find($this->mahmoud->id));
    }

    /** Live 2026-12-01: deleting Hossam T took his WhatsApp bot with its customers; Rodina's failed on a request's application */
    public function test_a_deleted_employees_bot_moves_to_the_owner_with_its_customers(): void
    {
        $bot = \App\Models\WhatsappBot::create(['name' => 'بوت محمود', 'staff_id' => $this->mahmoud->id, 'whatsapp_phone_number_id' => 'b1', 'is_active' => true]);
        $customer = \App\Models\Customer::create(['whatsapp_bot_id' => $bot->id, 'jid' => '201000000001@s.whatsapp.net', 'phone' => '201000000001']);

        $r = $this->prepare([['model' => 'staff', 'action' => 'delete', 'id' => $this->mahmoud->id]]);
        $this->assertStringContainsString('هيتنقل باسمك', $r['preview'][0]);
        AsfooraTools::applyAction(AsfooraAction::findOrFail($r['_action']), $this->owner->id);

        $this->assertNull(Staff::find($this->mahmoud->id));
        $this->assertSame($this->owner->id, (int) $bot->fresh()->staff_id);
        $this->assertNotNull(\App\Models\Customer::find($customer->id));
    }

    public function test_an_employee_with_treasury_expenses_is_not_deleted_from_here(): void
    {
        DB::table('treasury_expenses')->insert(['staff_id' => $this->mahmoud->id, 'total_amount' => 10, 'expense_date' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertStringContainsString('treasury expenses', $this->prepare([['model' => 'staff', 'action' => 'delete', 'id' => $this->mahmoud->id]])['error']);
    }

    /** Live 2026-12-05: «امسحهم» on tricycle models still on requests - the database would cascade them away */
    public function test_a_machine_on_requests_is_not_deleted_and_an_unused_one_is(): void
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'CMG', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $used = DB::table('machines')->insertGetId(['name' => 'Cmg tiger', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $unused = DB::table('machines')->insertGetId(['name' => 'G- Max', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('installment_requests')->insert(['applicant_name' => 'عميل', 'applicant_phone' => '01000000001', 'installment_type' => 'امان', 'machine_id' => $used, 'months' => 24, 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertStringContainsString('1 installment requests', $this->prepare([['model' => 'machine', 'action' => 'delete', 'id' => $used]])['error']);

        $r = $this->prepare([['model' => 'machine', 'action' => 'delete', 'id' => $unused]]);
        \App\Domain\Asfoora\RecordChanges::apply(AsfooraAction::find($r['_action']), $this->owner->id);
        $this->assertSame([1, 0], [DB::table('machines')->where('id', $used)->count(), DB::table('machines')->where('id', $unused)->count()]);
        $this->assertSame(1, DB::table('installment_requests')->count());
    }

    /** Live 2026-12-01: in the page too, a typed «نفذ» runs her prepared change instead of a new question */
    public function test_his_word_in_the_page_runs_the_prepared_change(): void
    {
        $advance = EmployeeAdvanceRequest::create(['staff_id' => $this->mahmoud->id, 'amount' => 500, 'request_date' => '2026-12-01', 'reason' => 'x']);
        $r = $this->prepare([['model' => 'advance', 'action' => 'update', 'id' => $advance->id, 'fields' => ['status' => 'approved']]]);

        \Livewire\Livewire::test(\App\Filament\Pages\Asfoora::class)->call('openChat', AsfooraTools::$chatId)->set('question', 'نفذ يا ولد')->call('ask');

        $this->assertSame(['approved', 'applied'], [$advance->fresh()->status, AsfooraAction::find($r['_action'])->status]);
        $this->assertStringContainsString('اتنفّذ: 1', AsfooraChat::find(AsfooraTools::$chatId)->messages()->where('role', 'assistant')->latest('id')->value('content'));
    }
}
