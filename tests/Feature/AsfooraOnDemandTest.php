<?php

namespace Tests\Feature;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Domain\Asfoora\AsfooraAgent;
use App\Domain\Asfoora\AsfooraGuides;
use App\Domain\Asfoora\AsfooraTools;
use App\Domain\Asfoora\ReadOnlyQuery;
use App\Models\AsfooraChat;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner 2026-12-06: «عصفورة» gets a short core and a topic's instructions only when asked about it,
 * runs on her own stronger model, and what her commands did is written by the system, not by her.
 */
class AsfooraOnDemandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        \Illuminate\Support\Facades\Queue::fake();
    }

    protected function tearDown(): void
    {
        AsfooraTools::$chatId = null;
        AsfooraTools::$answerId = null;
        parent::tearDown();
    }

    private function staff(array $flags = []): Staff
    {
        return Staff::create($flags + ['name' => 'يوسف', 'email' => uniqid().'@x.test', 'password' => 'secret', 'is_admin' => false, 'is_super_admin' => false]);
    }

    private function requests(int $count, string $status, ?int $staffId = null): array
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = DB::table('installment_requests')->insertGetId([
                'applicant_name' => "عميل {$i}", 'applicant_phone' => '0100000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'installment_type' => 'امان', 'machine_id' => $machine, 'months' => 24, 'status' => $status,
                'staff_id' => $staffId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    private function say(FakeAiProvider $fake, array $text, array $calls = []): void
    {
        $fake->queue(new AiResponse($text, $calls, $calls ? 'TOOL' : 'STOP', [], 'bormaa:test', null, 1));
    }

    public function test_only_the_topics_of_his_question_ride_along_and_the_rest_are_read_on_demand(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'is_admin' => true, 'is_super_admin' => true]);
        $fake = new FakeAiProvider();
        $this->say($fake, [], [['id' => 'g', 'name' => 'guide', 'args' => ['topics' => ['watches']]], ['id' => 't', 'name' => 'table_columns', 'args' => ['tables' => ['staff', 'nope']]]]);
        $this->say($fake, ['تمام']);
        $this->app->instance(AiProvider::class, $fake);

        $answer = app(AsfooraAgent::class)->answer(AsfooraChat::create(['staff_id' => $owner->id]), 'هاتلي الطلبات المتوقفة النهارده');

        $system = $fake->requests()[0]->system;
        $this->assertStringContainsString('## تقارير الطلبات', $system);
        $this->assertStringNotContainsString('## رفع طلب جديد من الشات', $system);
        $this->assertStringNotContainsString('## المتابعات والواتساب', $system);
        // the tables by name only; their columns come from table_columns
        $this->assertStringContainsString('installment_requests', $system);
        $this->assertStringNotContainsString('installment_requests(', $system);
        $this->assertContains('reports', $answer->meta['topics']);

        $results = collect($fake->requests()[1]->contents)->last()['parts'];
        $this->assertStringContainsString('## المتابعات والواتساب', $results[0]['result']['guides']['watches']);
        $this->assertArrayHasKey('staff', $results[1]['result']['tables']);
        $this->assertSame(['nope'], $results[1]['result']['unknown']);
        $this->assertSame('medium', $fake->requests()[0]->thinkingLevel);
    }

    public function test_a_photo_brings_the_aman_and_draft_topics(): void
    {
        $this->assertSame(['aman', 'draft'], AsfooraGuides::topicsFor('بص', false, true));
        $this->assertContains('watches', AsfooraGuides::topicsFor('🔔 تقرير'));
    }

    public function test_her_own_model_comes_first_with_the_bots_behind_it(): void
    {
        config(['agent.model' => 'bormaa:gpt-5.6-luna', 'agent.fallback_models' => '', 'agent.asfoora_model' => 'bormaa:gpt-6.2-astra', 'agent.asfoora_fallback_models' => 'bormaa:gpt-6.2-sol']);
        $used = [];
        $openai = \Mockery::mock(\App\Agent\Providers\OpenAiProvider::class);
        $openai->shouldReceive('chatWith')->andReturnUsing(function ($req, $model) use (&$used) {
            $used[] = $model;
            throw new \App\Agent\Providers\AiProviderException('busy', retryable: true);
        });
        $this->app->instance(\App\Agent\Providers\OpenAiProvider::class, $openai);
        $mgr = \Mockery::mock(\App\Services\GeminiKeyManager::class)->makePartial();
        $mgr->shouldReceive('hasLiveKey')->andReturn(true);
        $this->app->instance(\App\Services\GeminiKeyManager::class, $mgr);

        try {
            app(\App\Agent\Providers\RoutingAiProvider::class)->chat(new \App\Agent\Providers\AiRequest(system: 'x', contents: [], purpose: 'asfoora'));
        } catch (\App\Agent\Providers\AiProviderException) {
        }

        $this->assertSame(['bormaa:gpt-6.2-astra', 'bormaa:gpt-6.2-sol', 'bormaa:gpt-5.6-luna'], array_slice($used, 0, 3));
    }

    public function test_what_a_command_did_is_written_by_the_system_and_seen_next_time(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'is_admin' => true, 'is_super_admin' => true]);
        $ids = $this->requests(3, 'pending', $owner->id);
        DB::table('installment_requests')->where('id', $ids[2])->update(['status' => 'rejected']);
        $this->actingAs($owner, 'filament');
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);

        $fake = new FakeAiProvider();
        $this->say($fake, [], [['id' => 'c', 'name' => 'change_status', 'args' => ['notify_customers' => true, 'items' => [
            ['id' => $ids[0], 'status' => 'rejected', 'reason' => 'غير مقيم', 'reason_from' => 'aman'],
            ['id' => $ids[1], 'status' => 'paused_aman', 'reason' => 'ورق نشاط', 'reason_from' => 'aman'],
            ['id' => $ids[2], 'status' => 'rejected'],
            ['id' => 999999, 'status' => 'rejected'],
        ]]]]);
        // she claims more than happened
        $this->say($fake, ['تم تحديث الـ62 طلب كلهم']);
        $this->say($fake, ['اتغير طلبين']);
        $this->app->instance(AiProvider::class, $fake);

        // (the numbers are in his message: a request number nobody said is not touched - AsfooraStaffAndDocumentsTest)
        $answer = app(AsfooraAgent::class)->answer($chat, "حدثلي الحالات دي: {$ids[0]} غير مقيم، {$ids[1]} ورق نشاط، {$ids[2]} و 999999 مرفوض");

        $this->assertStringContainsString('🧾 اللي اتنفذ فعلاً', $answer->content);
        $this->assertStringContainsString('اتغيرت حالة 2 طلب', $answer->content);
        $this->assertStringContainsString('مالهمش محادثة واتساب فما وصلهمش رسالة 1', $answer->content);
        $this->assertStringContainsString('كانوا أصلاً على الحالة دي 1: #'.$ids[2], $answer->content);
        $this->assertStringContainsString('مش موجودين 1: #999999', $answer->content);
        // an Aman sheet's reason is Aman's, not the showroom's note
        $this->assertSame('غير مقيم', \App\Models\InstallmentRequest::find($ids[0])->checks_report['aman'] ?? null);

        app(AsfooraAgent::class)->answer($chat, 'حدثت ايه بالظبط');
        $history = collect($fake->requests()[2]->contents)->firstWhere('role', 'model')['parts'][0]['text'];
        $this->assertStringContainsString('اللي اتنفذ فعلاً', $history);
    }

    public function test_a_transfer_goes_only_to_the_employee_named_in_his_message(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'is_admin' => true, 'is_super_admin' => true, 'name' => 'El Hawi']);
        $habiba = $this->staff(['name' => 'Habiba']);
        $sama = $this->staff(['name' => 'sama']);
        $ids = $this->requests(2, 'paused', $owner->id);
        $this->actingAs($owner, 'filament');
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'حوّلي 20 كمان لسما']);
        $answer = $chat->messages()->create(['role' => 'assistant', 'content' => '', 'meta' => ['pending' => true]]);
        AsfooraTools::$chatId = $chat->id;
        AsfooraTools::$answerId = $answer->id;

        $wrong = AsfooraTools::call('transfer_requests', ['ids' => $ids, 'to_staff' => (string) $habiba->id, 'as_written' => 'حبيبه']);
        $this->assertArrayHasKey('error', $wrong);
        $mismatch = AsfooraTools::call('transfer_requests', ['ids' => $ids, 'to_staff' => (string) $habiba->id, 'as_written' => 'sama']);
        $this->assertArrayHasKey('error', $mismatch);
        $this->assertSame(0, DB::table('installment_requests')->where('staff_id', $habiba->id)->count());

        $ok = AsfooraTools::call('transfer_requests', ['ids' => $ids, 'to_staff' => 'sama', 'as_written' => 'سما']);
        $this->assertSame(2, $ok['moved']);
        $this->assertSame(2, DB::table('installment_requests')->where('staff_id', $sama->id)->count());
    }

    public function test_a_hash_inside_a_string_is_not_a_comment(): void
    {
        $this->assertStringContainsString("CONCAT('#', id)", ReadOnlyQuery::check("select CONCAT('#', id) AS `رقم` from installment_requests"));
        $this->expectException(\InvalidArgumentException::class);
        ReadOnlyQuery::check("select '#' as x from staff # comment");
    }

    public function test_a_long_whatsapp_sheet_is_not_cut(): void
    {
        $this->assertGreaterThanOrEqual(15000, \App\Domain\Asfoora\AsfooraWhatsapp::MAX_QUESTION);
    }

    public function test_a_reason_written_on_a_request_already_in_that_status_is_told_as_such(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'is_admin' => true, 'is_super_admin' => true]);
        $ids = $this->requests(1, 'approved', $owner->id);
        $this->actingAs($owner, 'filament');

        $r = AsfooraTools::call('change_status', ['items' => [['id' => $ids[0], 'status' => 'approved', 'reason' => 'موافقة بحد 40000', 'reason_from' => 'aman']]]);

        $this->assertSame([], $r['status_changed']);
        $this->assertSame([$ids[0]], $r['reason_only']);
        $this->assertSame(0, $r['customers_messaged']);
        $this->assertStringContainsString('اتحدّث السبب بس (كانوا على نفس الحالة أصلاً، فالعميل ما بيوصلوش رسالة) 1: #'.$ids[0], AsfooraAgent::receipt('change_status', $r));
    }

    public function test_a_quiet_reject_changes_the_status_without_the_customer_s_message(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'is_admin' => true, 'is_super_admin' => true]);
        $ids = $this->requests(1, 'pending', $owner->id);
        DB::table('installment_requests')->where('id', $ids[0])->update(['whatsapp_conversation_id' => null]);
        $this->actingAs($owner, 'filament');

        $r = AsfooraTools::call('change_status', ['ids' => $ids, 'status' => 'rejected', 'reason' => 'رفض أمان', 'notify_customers' => false]);

        $this->assertSame('rejected', \App\Models\InstallmentRequest::find($ids[0])->status);
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SendWhatsappStatusNotification::class);
        $this->assertSame(0, $r['customers_messaged']);
        $this->assertStringContainsString('من غير رسالة للعميل', AsfooraAgent::receipt('change_status', $r));
    }
}
