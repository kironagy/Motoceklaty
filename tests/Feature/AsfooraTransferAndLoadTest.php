<?php

namespace Tests\Feature;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Domain\Asfoora\AsfooraAgent;
use App\Domain\Asfoora\AsfooraTools;
use App\Models\AsfooraChat;
use App\Models\AsfooraMemory;
use App\Models\InstallmentRequest;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner 2026-12-19: 20 «متوقف» requests for Habiba came out 6 stuck, 11 rejected and 3 waiting, and
 * «معاها كام» was 101 once and 50 a minute later.
 */
class AsfooraTransferAndLoadTest extends TestCase
{
    use RefreshDatabase;

    private Staff $owner;

    private Staff $habiba;

    private Staff $sama;

    private Staff $hold;

    private AsfooraChat $chat;

    private int $machine;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        $staff = fn ($name, $email, $more = []) => Staff::create($more + ['name' => $name, 'email' => $email, 'password' => 'secret']);
        $this->owner = $staff('akera', 'a@x.test', ['is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $this->habiba = $staff('Habiba', 'habiba@x.test');
        $this->sama = $staff('sama', 'sama@x.test');
        $this->hold = Staff::where('email', 'hold@motogate.com')->first() ?? $staff('متوقف', 'hold@motogate.com');
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $this->machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $this->chat = AsfooraChat::create(['staff_id' => $this->owner->id]);
        $this->actingAs($this->owner, 'filament');
    }

    /** @return list<int> */
    private function requests(int $count, string $status, Staff $staff, array $more = []): array
    {
        return array_map(fn () => DB::table('installment_requests')->insertGetId($more + ['applicant_name' => 'عميل', 'applicant_phone' => '01000000000',
            'installment_type' => 'امان', 'machine_id' => $this->machine, 'months' => 24, 'status' => $status, 'staff_id' => $staff->id,
            'created_at' => now(), 'updated_at' => now()]), range(1, $count));
    }

    private function transfer(string $question, array $ids, array $args = []): array
    {
        $this->chat->messages()->create(['role' => 'user', 'content' => $question]);
        AsfooraTools::$chatId = $this->chat->id;
        AsfooraTools::$answerId = $this->chat->messages()->create(['role' => 'assistant', 'content' => '', 'meta' => ['pending' => true]])->id;

        return AsfooraTools::call('transfer_requests', $args + ['ids' => $ids, 'to_staff' => (string) $this->habiba->id, 'as_written' => 'حبيبة']);
    }

    private function held(Staff $staff): int
    {
        return InstallmentRequest::where('staff_id', $staff->id)->count();
    }

    public function test_the_stuck_account_does_not_hand_over_rejected_or_waiting_ones_as_stuck(): void
    {
        $paused = $this->requests(6, 'paused', $this->hold);
        $other = [...$this->requests(2, 'rejected', $this->hold), ...$this->requests(1, 'new', $this->hold)];
        $question = '🎙️ عايزك تحول لحبيبة عشرين طلب من يوزر متوقف، مش من طلبات الناس.';

        $r = $this->transfer($question, [...$paused, ...$other]);

        $this->assertStringContainsString('Nothing was moved', $r['error']);
        $this->assertStringContainsString('رفض 2', $r['error']);
        $this->assertStringContainsString('انتظار 1', $r['error']);
        $this->assertStringContainsString('paused, paused_aman', $r['error']);
        $this->assertSame(0, $this->held($this->habiba));

        $ok = $this->transfer($question, $paused);
        $this->assertSame([6, ['متوقف' => 6]], [$ok['moved'], $ok['moved_statuses']]);
        $this->assertStringContainsString('حالاتهم: متوقف 6', AsfooraAgent::receipt('transfer_requests', $ok));
    }

    public function test_a_colleagues_requests_are_not_taken_unless_he_named_her(): void
    {
        $ids = $this->requests(3, 'paused', $this->sama);

        $r = $this->transfer('🎙️ حولي عشرين طلب ومتوقف على حبيبة شرمون.', $ids);
        $this->assertStringContainsString('sama 3', $r['error']);
        // neither the word «متوقف» nor a name he never wrote is the employee's name
        $this->assertArrayHasKey('error', $this->transfer('حولي 3 متوقف على حبيبة', $ids, ['from_as_written' => 'متوقف']));
        $this->assertArrayHasKey('error', $this->transfer('حولي 3 متوقف على حبيبة', $ids, ['from_as_written' => 'سما']));
        $this->assertSame(0, $this->held($this->habiba));

        $this->assertSame(3, $this->transfer('حولي المتوقف اللي مع سما على حبيبة', $ids, ['from_as_written' => 'سما'])['moved']);
    }

    public function test_numbers_he_wrote_a_list_he_saw_and_an_undo_are_moved_as_they_are(): void
    {
        [$a] = $this->requests(1, 'rejected', $this->sama);
        $this->assertSame(1, $this->transfer("حول {$a} متوقف لحبيبة", [$a])['moved']);

        [$b] = $this->requests(1, 'paused', $this->sama);
        $this->chat->messages()->create(['role' => 'assistant', 'content' => "المتوقف مع سما: #{$b}"]);
        $this->assertSame(1, $this->transfer('حوليهم لحبيبة', [$b])['moved']);

        $c = $this->requests(2, 'rejected', $this->sama);
        $this->assertSame(2, $this->transfer('ورجّع الطلبات المتوقفة لحبيبة تاني زي ماكانت', $c)['moved']);
    }

    public function test_a_move_the_system_refused_is_not_counted_as_done(): void
    {
        [$ok, $stays] = $this->requests(2, 'paused', $this->hold);
        InstallmentRequest::saving(function ($r) use ($stays) {
            if ($r->id === $stays) {
                $r->staff_id = $r->getOriginal('staff_id');
            }
        });

        $r = $this->transfer('حولي 2 متوقف لحبيبة', [$ok, $stays]);

        $this->assertSame([1, [$stays]], [$r['moved'], $r['refused_by_system']]);
        $this->assertSame(['متوقف' => 1], $r['moved_statuses']);
        $this->assertStringContainsString('السيستم رفض تحويلهم 1: #'.$stays, AsfooraAgent::receipt('transfer_requests', $r));
    }

    public function test_the_status_words(): void
    {
        $s = fn ($t) => AsfooraTools::statusesIn($t);
        $this->assertSame(['paused', 'paused_aman'], $s('حولي 20 طلب ومتوقف'));
        $this->assertSame(['paused_aman'], $s('المتوقف امان'));
        $this->assertContains('credit_rejected', $s('الطلبات المرفوضة'));
        $this->assertSame(['not_found', 'rejected'], $s('مرفوضه لم يستدل ع العميل او غير مقيم'));
        $this->assertSame(['paused', 'paused_aman'], $s('المتوقف مش المرفوض'));
        $this->assertSame([], $s('موافق حول'));
        $this->assertSame([], $s('حول لسما 10 طلبات'));
    }

    public function test_what_she_has_is_one_number_whatever_is_asked(): void
    {
        $this->requests(5, 'paused', $this->habiba);
        $this->requests(3, 'pending', $this->habiba, ['created_at' => now()->subMonths(2)]);
        $this->requests(4, 'canceled', $this->habiba);
        $this->requests(2, 'iscore_rejected', $this->habiba);
        $this->requests(1, 'paused', $this->habiba, ['request_type' => 'fake']);

        $load = AsfooraTools::call('staff_load', ['staff' => (string) $this->habiba->id]);
        $this->assertSame([8, 6], [$load['open'], $load['finished']]);
        $this->assertSame(['متوقف' => 5, 'تحت الاستعلام' => 3], $load['open_by_status']);
        // the month's report carries it too, so she sees both
        $month = AsfooraTools::call('requests_report', ['staff' => (string) $this->habiba->id, 'from' => now()->startOfMonth()->toDateString()]);
        $this->assertSame(8, $month['staff_load_now']['open']);

        AsfooraMemory::create(['content' => 'أي سؤال عن الطلبات = الشهر الحالي']);
        $fake = (new FakeAiProvider())
            ->queue(new AiResponse([], [['id' => 'c', 'name' => 'staff_load', 'args' => ['staff' => (string) $this->habiba->id]]], 'TOOL', [], 'bormaa:test', null, 1))
            ->queue(new AiResponse(['حبيبة معاها 14 طلب.'], [], 'STOP', [], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);
        $answer = app(AsfooraAgent::class)->answer($this->chat, 'حبيبة معاها كام طلب دلوقتي');

        $this->assertStringContainsString('📌 من السيستم', $answer->content);
        $this->assertStringContainsString('8 طلب شغال', $answer->content);
        $this->assertStringContainsString('أي فترة في الحاجات دي للتقارير بس', $fake->lastRequest()->system);
    }

    public function test_a_list_of_the_stuck_account_says_its_statuses(): void
    {
        $this->requests(2, 'paused', $this->hold);
        $this->requests(3, 'rejected', $this->hold);

        $r = AsfooraTools::call('list_requests', ['staff' => (string) $this->hold->id, 'limit' => 1]);

        $this->assertSame([5, 1], [$r['total_matching'], $r['shown']]);
        $this->assertSame(['رفض' => 3, 'متوقف' => 2], $r['by_status']);
    }
}
