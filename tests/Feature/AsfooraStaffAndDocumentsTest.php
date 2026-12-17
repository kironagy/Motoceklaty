<?php

namespace Tests\Feature;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Domain\Asfoora\AsfooraAgent;
use App\Domain\Asfoora\AsfooraTools;
use App\Jobs\SendOwnerWhatsapp;
use App\Models\AsfooraChat;
use App\Models\Staff;
use App\Models\WhatsappBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Owner 2026-12-17: asked «الطلبات دي مع مين من الموظفين» she answered about request numbers nobody had
 * said; and «ابعتيلي صورة بطاقة العميل» - the photo itself on WhatsApp.
 */
class AsfooraStaffAndDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = '120363000000@g.us';

    private Staff $owner;

    private Staff $habiba;

    private WhatsappBot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'services.whatsapp.worker_url' => 'http://worker.test', 'services.whatsapp.bot_token' => 'tok']);
        Http::fake(['worker.test/*' => Http::response(['ok' => true, 'wa_message_id' => 'x'])]);
        Storage::fake('public');
        Storage::fake('local');
        $this->owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $this->habiba = Staff::create(['name' => 'Habiba', 'email' => 'habiba@x.test', 'password' => 'secret']);
        $this->bot = WhatsappBot::create(['name' => 'عصفورة', 'staff_id' => $this->owner->id, 'whatsapp_phone_number_id' => 'asf', 'is_active' => true,
            'session_status' => 'connected', 'mode' => 'asfoora', 'asfoora_allowed' => [['phone' => '01012345678', 'staff_id' => $this->owner->id]]]);
    }

    private function request(array $values = []): int
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('installment_requests')->insertGetId($values + [
            'applicant_name' => 'عبدالله سيد', 'applicant_phone' => '01110996574', 'installment_type' => 'امان', 'machine_id' => $machine,
            'months' => 24, 'status' => 'approved', 'staff_id' => $this->habiba->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ai(AiResponse ...$responses): FakeAiProvider
    {
        $fake = new FakeAiProvider();
        foreach ($responses as $r) {
            $fake->queue($r);
        }
        $this->app->instance(AiProvider::class, $fake);

        return $fake;
    }

    private static function tool(string $name, array $args): AiResponse
    {
        return new AiResponse([], [['id' => 'c'.uniqid(), 'name' => $name, 'args' => $args]], 'TOOL', ['total_tokens' => 10], 'bormaa:test', null, 1);
    }

    private static function say(string $text): AiResponse
    {
        return new AiResponse([$text], [], 'STOP', ['total_tokens' => 10], 'bormaa:test', null, 1);
    }

    /** @return list<array> what reached the worker at this endpoint */
    private function posted(string $endpoint): array
    {
        return Http::recorded()->filter(fn ($p) => str_ends_with($p[0]->url(), $endpoint))->map(fn ($p) => $p[0]->data())->values()->all();
    }

    /** the tool results the AI got in its last call */
    private static function lastToolResults(FakeAiProvider $fake): array
    {
        $tool = collect($fake->lastRequest()->contents)->last(fn ($c) => $c['role'] === 'tool');

        return array_map(fn ($p) => $p['result'], $tool['parts'] ?? []);
    }

    // ---- «الطلبات دي مع مين» ----

    public function test_request_numbers_nobody_said_are_not_looked_up_and_she_is_told_to_ask(): void
    {
        $id = $this->request();
        $fake = $this->ai(self::tool('requests_with_history', ['ids' => [$id, 6919]]), self::say('أنهي طلبات؟ ابعتلي أرقامها.'));
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id]);
        $this->actingAs($this->owner, 'filament');

        $answer = app(AsfooraAgent::class)->answer($chat, 'الطلبات دي مع مين من الموظفين');

        $result = self::lastToolResults($fake)[0];
        $this->assertStringContainsString('ما تخترعيش أرقام طلبات', $result['error']);
        $this->assertStringContainsString('#'.$id, $result['error']);
        $this->assertArrayNotHasKey('requests', $result, 'nothing was looked up');
        $this->assertNotNull($answer->meta['tools'][0]['error']);
        // the rules ride with every question
        $this->assertStringContainsString('اسأليه «أنهي طلبات؟»', $fake->lastRequest()->system);
        $this->assertStringContainsString('مش متأكدة', $fake->lastRequest()->system);
    }

    public function test_numbers_from_the_chat_are_looked_up_and_the_current_employee_comes_from_staff_id(): void
    {
        $id = $this->request();
        $fake = $this->ai(self::tool('requests_with_history', ['ids' => [$id]]), self::say("#{$id} مع Habiba."));
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id]);
        $chat->messages()->create(['role' => 'assistant', 'content' => "الموافقات: #{$id}"]);
        $this->actingAs($this->owner, 'filament');

        app(AsfooraAgent::class)->answer($chat, 'الطلبات دي مع مين من الموظفين');

        $result = self::lastToolResults($fake)[0];
        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame('Habiba', $result['requests'][0]['current_staff']);
    }

    public function test_numbers_a_tool_returned_are_known(): void
    {
        $id = $this->request();
        $fake = $this->ai(self::tool('list_requests', ['search' => 'عبدالله']), self::tool('request_details', ['id' => $id]), self::say('تمام'));
        $this->actingAs($this->owner, 'filament');

        app(AsfooraAgent::class)->answer(AsfooraChat::create(['staff_id' => $this->owner->id]), 'طلب عبدالله سيد مع مين');

        $result = self::lastToolResults($fake)[0];
        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame('Habiba', $result['request']['staff_name']);
    }

    public function test_invented_ids_finds_each_kind_of_argument(): void
    {
        $contents = [['role' => 'user', 'parts' => [['type' => 'text', 'text' => 'غيّر 5113 و 4303']]],
            ['role' => 'tool', 'parts' => [['type' => 'tool_result', 'id' => 'x', 'name' => 'list_requests', 'result' => ['requests' => [['id' => 7083]]]]]]];

        $this->assertSame([], AsfooraAgent::inventedIds('requests_with_history', ['ids' => [5113, 4303, 7083]], $contents));
        $this->assertSame([6919], AsfooraAgent::inventedIds('requests_with_history', ['ids' => [5113, 6919]], $contents));
        $this->assertSame([999], AsfooraAgent::inventedIds('request_details', ['id' => 999], $contents));
        $this->assertSame([888], AsfooraAgent::inventedIds('change_status', ['items' => [['id' => 5113, 'status' => 'approved'], ['id' => 888, 'status' => 'approved']]], $contents));
        $this->assertSame([777], AsfooraAgent::inventedIds('send_request_documents', ['id' => 777], $contents));
        // a number inside a bigger one is not the same number
        $this->assertSame([511], AsfooraAgent::inventedIds('request_details', ['id' => 511], $contents));
        // tools without request numbers are never stopped
        $this->assertSame([], AsfooraAgent::inventedIds('run_sql', ['query' => 'select 6919'], $contents));
        // her own call (already in the contents) is not where a number came from
        $contents[] = ['role' => 'model', 'parts' => [['type' => 'tool_call', 'id' => 'y', 'name' => 'request_details', 'args' => ['id' => 6919]]]];
        $this->assertSame([6919], AsfooraAgent::inventedIds('request_details', ['id' => 6919], $contents));
    }

    public function test_numbers_in_his_photos_are_not_second_guessed(): void
    {
        $id = $this->request();
        $fake = $this->ai(self::tool('requests_with_history', ['ids' => [$id]]), self::say('تمام'));
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'شوف الكشف ده', 'meta' => ['images' => [['media_id' => 0, 'name' => 'x.jpg']]]]);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'شفته']);
        $this->actingAs($this->owner, 'filament');

        app(AsfooraAgent::class)->answer($chat, 'الطلبات دي مع مين');

        $this->assertArrayNotHasKey('error', self::lastToolResults($fake)[0]);
    }

    public function test_a_reply_to_her_own_message_in_the_group_carries_that_message(): void
    {
        // live: akera answered her message to El Hawi; akera's own chat with her had no list in it
        $fake = $this->ai(self::say('#6668 مع Habiba'));

        $this->postJson('/api/whatsapp/asfoora-mention', ['bot_id' => (string) $this->bot->id, 'chat_jid' => self::GROUP, 'wa_message_id' => 'M1',
            'sender_phone' => '201012345678', 'text' => 'الطلبات دي مع مين من الموظفين',
            'quoted' => ['text' => "أصحاب الطلبات:\n- #6668 — هاني\n- #4303 — سعيد", 'from_me' => true]], ['X-BOT-TOKEN' => 'tok'])->assertJson(['result' => 'asked']);

        $question = AsfooraChat::sole()->messages()->where('role', 'user')->value('content');
        $this->assertStringContainsString('على رسالة منك إنتِ', $question);
        $this->assertStringContainsString('#6668', $question);
        $this->assertStringContainsString('#4303', $fake->requests()[0]->contents[0]['parts'][0]['text']);
    }

    public function test_a_nudge_answering_her_own_message_is_still_a_nudge(): void
    {
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => self::GROUP, 'whatsapp_bot_id' => $this->bot->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'تقرير الشهر']);
        $chat->messages()->create(['role' => 'assistant', 'content' => '', 'meta' => ['pending' => true]]);

        $this->postJson('/api/whatsapp/asfoora-mention', ['bot_id' => (string) $this->bot->id, 'chat_jid' => self::GROUP, 'wa_message_id' => 'M2',
            'sender_phone' => '201012345678', 'text' => 'لسه؟', 'quoted' => ['text' => 'تقرير امبارح', 'from_me' => true]], ['X-BOT-TOKEN' => 'tok'])
            ->assertJson(['result' => 'busy']);
    }

    // ---- «ابعتيلي صورة بطاقة العميل» ----

    public function test_she_sends_the_id_card_photos_to_the_whatsapp_chat_he_asked_in(): void
    {
        Storage::disk('public')->put('installments/applicants/front.jpg', 'jpg');
        Storage::disk('public')->put('installments/applicants/back.png', 'png');
        $id = $this->request(['applicant_id_image' => 'installments/applicants/front.jpg', 'applicant_id_back_image' => 'installments/applicants/back.png']);
        $this->ai(self::tool('send_request_documents', ['id' => $id]), self::say('بعتلك صور البطاقة وش وضهر.'));

        $this->postJson('/api/whatsapp/asfoora-mention', ['bot_id' => (string) $this->bot->id, 'chat_jid' => self::GROUP, 'wa_message_id' => 'M3',
            'sender_phone' => '201012345678', 'text' => "ابعتيلي صورة بطاقة العميل بتاع طلب {$id}"], ['X-BOT-TOKEN' => 'tok'])->assertJson(['result' => 'asked']);

        [$media] = $this->posted('/send-media-items');
        $this->assertSame(self::GROUP, $media['jid']);
        $this->assertCount(2, $media['media_items']);
        $this->assertSame(['image', 'image/jpeg', "طلب #{$id} - بطاقة العميل (وش)"], [$media['media_items'][0]['type'], $media['media_items'][0]['mime'], $media['media_items'][0]['caption']]);
        $this->assertSame('image/png', $media['media_items'][1]['mime']);
        $this->assertStringEndsWith('/storage/installments/applicants/front.jpg', $media['media_items'][0]['url']);

        $answer = AsfooraChat::sole()->messages()->where('role', 'assistant')->latest('id')->first();
        $this->assertStringContainsString('🧾 اللي اتنفذ فعلاً', $answer->content);
        $this->assertStringContainsString('بطاقة العميل (ضهر)', $answer->content);
        $this->assertStringNotContainsString('ما اتنفذش أي أمر', $answer->content);
        $text = collect($this->posted('/send-message'))->last()['message'];
        $this->assertStringContainsString('بعتلك صور البطاقة', $text);
    }

    public function test_from_the_page_the_photos_go_to_his_numbers_and_what_is_missing_is_said(): void
    {
        Queue::fake([SendOwnerWhatsapp::class]);
        $this->owner->update(['notify_whatsapp' => '01012345678']);
        Storage::disk('public')->put('installments/applicants/front.jpg', 'jpg');
        $id = $this->request(['applicant_id_image' => 'installments/applicants/front.jpg']);
        AsfooraTools::$chatId = AsfooraChat::create(['staff_id' => $this->owner->id])->id;
        $this->actingAs($this->owner, 'filament');

        $r = AsfooraTools::call('send_request_documents', ['id' => $id, 'documents' => ['id_front', 'id_back']]);

        $this->assertSame(["طلب #{$id} - بطاقة العميل (وش)"], $r['sent']);
        $this->assertSame(['بطاقة العميل (ضهر)'], $r['missing']);
        $this->assertSame('01012345678', $r['sent_to']);
        Queue::assertPushed(SendOwnerWhatsapp::class, fn ($job) => $job->text === '' && count($job->media) === 1 && $job->phone === '201012345678');
        $this->assertStringContainsString('مش موجود على الطلب: بطاقة العميل (ضهر)', AsfooraAgent::receipt('send_request_documents', $r));
    }

    public function test_a_photo_only_the_bot_has_is_copied_where_whatsapp_can_fetch_it(): void
    {
        Queue::fake([SendOwnerWhatsapp::class]);
        $this->owner->update(['notify_whatsapp' => '01012345678']);
        $id = $this->request();
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.test', 'password' => 'secret']);
        $bot = WhatsappBot::create(['staff_id' => $staff->id, 'name' => 'B', 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true]);
        $conversation = \App\Models\WhatsappConversation::create(['whatsapp_bot_id' => $bot->id, 'phone' => '2011', 'status' => 'open']);
        $customer = \App\Models\Customer::create(['whatsapp_bot_id' => $bot->id, 'jid' => '2011@s.whatsapp.net', 'phone' => '2011']);
        $type = \App\Models\CustomerType::create(['key' => 'employee', 'label' => 'موظف', 'is_active' => true]);
        $application = \App\Models\Application::create(['customer_id' => $customer->id, 'origin_conversation_id' => $conversation->id, 'customer_type_id' => $type->id,
            'status' => 'submitted', 'installment_request_id' => $id]);
        $message = \App\Models\WhatsappMessage::create(['whatsapp_conversation_id' => $conversation->id, 'direction' => 'incoming', 'sender_type' => 'customer', 'type' => 'image']);
        Storage::disk('local')->put('wa/back.jpg', 'jpg');
        $media = \App\Models\MessageMedia::create(['message_id' => $message->id, 'media_type' => 'image', 'mime' => 'image/jpeg', 'disk' => 'local', 'path' => 'wa/back.jpg', 'size' => 3, 'sha256' => uniqid()]);
        \App\Models\ApplicationDocument::create(['application_id' => $application->id, 'media_id' => $media->id, 'party' => 'applicant', 'status' => 'accepted', 'detected_type_key' => 'national_id_back', 'attempts' => 1]);
        AsfooraTools::$chatId = AsfooraChat::create(['staff_id' => $this->owner->id])->id;
        $this->actingAs($this->owner, 'filament');

        $r = AsfooraTools::call('send_request_documents', ['id' => $id, 'documents' => ['id_back']]);

        $this->assertSame(["طلب #{$id} - بطاقة العميل (ضهر)"], $r['sent']);
        Queue::assertPushed(SendOwnerWhatsapp::class, function ($job) {
            $path = $job->media[0]['path'];

            return str_starts_with($path, SendOwnerWhatsapp::REPORTS_DIR.'/') && Storage::disk('public')->get($path) === 'jpg';
        });
    }

    public function test_nothing_found_nothing_sent_and_only_an_owner_can_ask(): void
    {
        $id = $this->request();
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => self::GROUP, 'whatsapp_bot_id' => $this->bot->id]);
        AsfooraTools::$chatId = $chat->id;

        // not an owner
        $this->actingAs($this->habiba, 'filament');
        $this->assertArrayHasKey('error', AsfooraTools::call('send_request_documents', ['id' => $id]));

        $this->actingAs($this->owner, 'filament');
        $r = AsfooraTools::call('send_request_documents', ['id' => $id]);
        $this->assertStringContainsString('ما اتبعتش حاجة', $r['error']);
        $this->assertSame(['بطاقة العميل (وش)', 'بطاقة العميل (ضهر)'], $r['missing']);
        $this->assertStringContainsString('No request #99999', AsfooraTools::call('send_request_documents', ['id' => 99999])['error']);
        // a file the request names but that is not on the disk is missing, not «sent»
        DB::table('installment_requests')->where('id', $id)->update(['applicant_id_image' => 'installments/applicants/gone.jpg']);
        $this->assertArrayHasKey('error', AsfooraTools::call('send_request_documents', ['id' => $id, 'documents' => ['id_front']]));
        $this->assertSame([], $this->posted('/send-media-items'));
        $this->assertStringStartsWith('- ما اتنفذش', AsfooraAgent::receipt('send_request_documents', $r));
    }

    public function test_the_worker_refusing_the_photos_is_said_as_not_sent(): void
    {
        config(['services.whatsapp.worker_url' => 'http://down.test']);
        Http::fake(['down.test/*' => Http::response(['ok' => false], 500)]);
        Storage::disk('public')->put('installments/applicants/front.jpg', 'jpg');
        $id = $this->request(['applicant_id_image' => 'installments/applicants/front.jpg']);
        AsfooraTools::$chatId = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => self::GROUP, 'whatsapp_bot_id' => $this->bot->id])->id;
        $this->actingAs($this->owner, 'filament');

        $r = AsfooraTools::call('send_request_documents', ['id' => $id]);

        $this->assertStringContainsString('ما اتبعتش حاجة', $r['error']);
    }

    public function test_she_cannot_say_she_sent_photos_without_sending_them(): void
    {
        $this->ai(self::say('تمام، بعتلك الصور على الواتساب.'));
        $this->actingAs($this->owner, 'filament');

        $answer = app(AsfooraAgent::class)->answer(AsfooraChat::create(['staff_id' => $this->owner->id]), 'ابعتيلي صورة البطاقة');

        $this->assertStringContainsString('ما اتنفذش أي أمر في الرد ده', $answer->content);
    }
}
