<?php

namespace Tests\Feature;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Domain\Conversations\DirectWhatsapp;
use App\Models\AsfooraAction;
use App\Models\AsfooraChat;
use App\Models\Staff;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 2026-12-01: «عصفورة» answers owners who mention her in the staff WhatsApp group, from her own number. */
class AsfooraWhatsappTest extends TestCase
{
    use RefreshDatabase;

    private const GROUP = '120363000000@g.us';

    private Staff $owner;

    private WhatsappBot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'services.whatsapp.worker_url' => 'http://worker.test', 'services.whatsapp.bot_token' => 'tok']);
        Http::fake(['worker.test/*' => Http::response(['ok' => true, 'wa_message_id' => 'x'])]);
        $this->owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true,
            'is_hitler' => true]);
        $this->bot = WhatsappBot::create(['name' => 'عصفورة', 'staff_id' => $this->owner->id, 'whatsapp_phone_number_id' => 'asf', 'is_active' => true,
            'session_status' => 'connected', 'mode' => 'asfoora', 'asfoora_allowed' => [['phone' => '01012345678', 'staff_id' => $this->owner->id]]]);
    }

    private function mention(array $data = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/whatsapp/asfoora-mention', $data + [
            'bot_id' => (string) $this->bot->id, 'chat_jid' => self::GROUP, 'wa_message_id' => $this->bot->id.'_M1',
            'sender_phone' => '201012345678', 'text' => '@99887766',
            'quoted' => ['text' => 'الشباب عملت ايه انهارده؟ @all', 'from_me' => false],
        ], ['X-BOT-TOKEN' => 'tok']);
    }

    /** @return list<array> what was sent to the worker */
    private function sent(): array
    {
        return Http::recorded()->map(fn ($pair) => [$pair[0]->url(), $pair[0]->data()])->values()->all();
    }

    public function test_an_owner_mention_is_answered_in_the_group_quoting_him(): void
    {
        $fake = (new FakeAiProvider())->queue(new AiResponse(['النهارده اترفع **12 طلب**.'], [], 'STOP', ['total_tokens' => 10], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);

        $this->mention()->assertOk()->assertJson(['result' => 'asked']);
        $this->app->terminate();

        $chat = AsfooraChat::sole();
        $this->assertSame([$this->owner->id, self::GROUP, $this->bot->id], [$chat->staff_id, $chat->whatsapp_jid, (int) $chat->whatsapp_bot_id]);
        $question = $chat->messages()->where('role', 'user')->value('content');
        $this->assertStringContainsString('الشباب عملت ايه انهارده؟', $question);
        $this->assertStringNotContainsString('99887766', $question);
        $this->assertStringContainsString('جروب الشغل على واتساب', $fake->lastRequest()->system);
        $this->assertStringContainsString('El Hawi', $fake->lastRequest()->system);

        [[$url, $body]] = $this->sent();
        $this->assertSame('http://worker.test/send-message', $url);
        $this->assertSame([self::GROUP, $this->bot->id.'_M1'], [$body['jid'], $body['quoted_message']]);
        $this->assertStringContainsString('12 طلب', $body['message']);
    }

    public function test_a_number_not_on_her_list_is_told_once_and_not_answered(): void
    {
        $this->mention(['sender_phone' => '201099999999'])->assertJson(['result' => 'denied']);
        $this->mention(['sender_phone' => '201099999999', 'wa_message_id' => 'M2'])->assertJson(['result' => 'denied']);

        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('المسموحلها بس', $this->sent()[0][1]['message']);
        $this->assertSame(0, AsfooraChat::count());
    }

    public function test_a_listed_employee_is_answered_as_himself_but_cannot_execute(): void
    {
        $sara = Staff::create(['name' => 'سارة', 'email' => 's@x.test', 'password' => 'secret']);
        $this->bot->update(['asfoora_allowed' => [['phone' => '01012345678', 'staff_id' => $this->owner->id], ['phone' => '+20 111 222 3333', 'staff_id' => $sara->id]]]);
        $this->app->instance(AiProvider::class, (new FakeAiProvider())->queue(new AiResponse(['تمام'], [], 'STOP', ['total_tokens' => 1], 'bormaa:test', null, 1)));

        $this->mention(['sender_phone' => '201112223333'])->assertJson(['result' => 'asked']);
        $this->app->terminate();
        $chat = AsfooraChat::sole();
        $this->assertSame($sara->id, $chat->staff_id);

        $action = AsfooraAction::create(['asfoora_chat_id' => $chat->id, 'kind' => 'aman_status', 'payload' => ['changes' => []], 'status' => 'pending']);
        $this->mention(['sender_phone' => '201112223333', 'wa_message_id' => 'M9', 'text' => 'نفّذ'])->assertJson(['result' => 'denied']);
        $this->assertSame('pending', $action->fresh()->status);
    }

    public function test_the_numbers_are_added_one_by_one_on_her_bot(): void
    {
        $this->actingAs($this->owner, 'filament');
        $this->bot->update(['asfoora_allowed' => null]);
        $page = \App\Filament\Resources\WhatsappBotResource\Pages\EditWhatsappBot::class;
        \Livewire\Livewire::test($page, ['record' => $this->bot->getRouteKey()])
            ->fillForm(['asfoora_allowed' => [['phone' => '0123', 'staff_id' => $this->owner->id]]])
            ->call('save')->assertHasFormErrors();
        \Livewire\Livewire::test($page, ['record' => $this->bot->getRouteKey()])
            ->assertFormFieldIsVisible('asfoora_allowed')
            ->fillForm(['asfoora_allowed' => [['phone' => '01012345678', 'staff_id' => $this->owner->id], ['phone' => '01198765432', 'staff_id' => $this->owner->id]]])
            ->call('save')->assertHasNoFormErrors()
            ->fillForm(['mode' => 'live'])->assertFormFieldIsHidden('asfoora_allowed');
        $this->assertSame(['01012345678', '01198765432'], array_column($this->bot->fresh()->asfoora_allowed, 'phone'));
    }

    /** Live 2026-12-01: she answered «اتشال خلاص» about a deduction without calling anything */
    public function test_a_done_with_no_command_behind_it_is_flagged(): void
    {
        $this->app->instance(AiProvider::class, (new FakeAiProvider())->queue(new AiResponse(['تمام يا صاحبي، اتشال خلاص.'], [], 'STOP', ['total_tokens' => 1], 'bormaa:test', null, 1)));

        $this->mention(['text' => 'شيل الخصم'])->assertJson(['result' => 'asked']);
        $this->app->terminate();

        $this->assertStringContainsString('ما اتنفذش أي أمر', $this->sent()[0][1]['message']);
    }

    /** Owner 2026-12-01: «عايز اقدر اكلم عصفوره برايفت» */
    public function test_a_listed_number_talks_to_her_privately(): void
    {
        $fake = (new FakeAiProvider())->queue(new AiResponse(['أيوه يا El Hawi'], [], 'STOP', ['total_tokens' => 1], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);

        $this->postJson('/api/whatsapp/incoming-message', ['bot_id' => (string) $this->bot->id, 'wa_message_id' => $this->bot->id.'_P1', 'chat_jid' => '5551@lid',
            // live 2026-12-01: the lid lookup returns the phone with its device («:0»)
            'customer_jid' => '201012345678:0@s.whatsapp.net', 'timestamp' => time(), 'type' => 'text', 'text' => 'إيه أخبار الطلبات؟'], ['X-BOT-TOKEN' => 'tok'])
            ->assertJson(['asfoora' => 'asked']);
        $this->app->terminate();

        $chat = AsfooraChat::sole();
        $this->assertSame(['5551@lid', 'واتساب خاص'], [$chat->whatsapp_jid, $chat->title]);
        $this->assertStringContainsString('الواتساب الخاص', $fake->lastRequest()->system);
        [[, $body]] = $this->sent();
        $this->assertSame(['5551@lid', $this->bot->id.'_P1', true], [$body['jid'], $body['quoted_message'], $body['instant']]);
        $this->assertSame(0, WhatsappConversation::count());
    }

    /** Owner 2026-12-01: photos go on the request he files, like the page's 📎 */
    public function test_a_photo_with_her_mention_goes_on_his_request(): void
    {
        \Illuminate\Support\Facades\Storage::fake(\App\Domain\Asfoora\RequestDraft::DISK);
        $reader = \Mockery::mock(\App\Domain\Documents\DocumentPipeline::class);
        $reader->shouldReceive('readForForm')->andReturn(['type' => 'national_id_front', 'legibility' => 'clear', 'confidence' => 0.9, 'fields' => []]);
        $this->app->instance(\App\Domain\Documents\DocumentPipeline::class, $reader);
        $this->app->instance(AiProvider::class, (new FakeAiProvider())->queue(new AiResponse(['استلمت البطاقة'], [], 'STOP', ['total_tokens' => 1], 'bormaa:test', null, 1)));

        $this->mention(['text' => '@99887766 عايز أرفع طلب', 'quoted' => null,
            'media' => [['media_type' => 'image', 'mime' => 'image/jpeg', 'filename' => 'id.jpg', 'base64' => base64_encode('jpegbytes')]]])->assertJson(['result' => 'asked']);
        $this->app->terminate();

        $draft = \App\Models\AsfooraDraft::sole();
        $this->assertCount(1, $draft->files);
        $media = \App\Models\MessageMedia::find($draft->files[0]['media_id']);
        \Illuminate\Support\Facades\Storage::disk(\App\Domain\Asfoora\RequestDraft::DISK)->assertExists($media->path);
        $this->assertSame($this->owner->id, $media->analysis['staff_id']);
        $this->assertCount(1, AsfooraChat::sole()->messages()->where('role', 'user')->value('meta')['images']);
    }

    /** Owner 2026-12-01: a voice note is heard and asked like typed words */
    public function test_a_voice_note_is_heard_then_answered(): void
    {
        $ear = \Mockery::mock(\App\Domain\Conversations\VoiceTranscriber::class);
        $ear->shouldReceive('transcribe')->once()->andReturn(\App\Domain\Conversations\TranscriptionResult::completed('كام طلب اترفع النهارده'));
        $this->app->instance(\App\Domain\Conversations\VoiceTranscriber::class, $ear);
        $fake = (new FakeAiProvider())->queue(new AiResponse(['النهارده 12 طلب'], [], 'STOP', ['total_tokens' => 1], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);

        $this->postJson('/api/whatsapp/incoming-message', ['bot_id' => (string) $this->bot->id, 'wa_message_id' => $this->bot->id.'_V1', 'chat_jid' => '201012345678@s.whatsapp.net',
            'timestamp' => time(), 'type' => 'audio', 'text' => null,
            'media' => [['media_type' => 'audio', 'mime' => 'audio/ogg; codecs=opus', 'base64' => base64_encode('oggbytes')]]], ['X-BOT-TOKEN' => 'tok'])
            ->assertJson(['asfoora' => 'asked']);
        $this->app->terminate();

        $this->assertSame('🎙️ كام طلب اترفع النهارده', AsfooraChat::sole()->messages()->where('role', 'user')->value('content'));
        $this->assertStringContainsString('12 طلب', $this->sent()[0][1]['message']);
    }

    /** Live 2026-12-01: «نفذ يا ولد، نفذ» by voice prepared the delete four times and deleted nothing */
    public function test_his_go_ahead_in_a_sentence_or_a_voice_note_runs_the_prepared_change(): void
    {
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => self::GROUP, 'whatsapp_bot_id' => $this->bot->id]);
        $sara = Staff::create(['name' => 'سارة', 'email' => 's@x.test', 'password' => 'secret']);
        $this->actingAs($this->owner, 'filament');
        \App\Domain\Asfoora\AsfooraTools::$chatId = $chat->id;
        $prep = fn () => \App\Domain\Asfoora\AsfooraTools::call('record_change', ['operations' => [['model' => 'staff', 'action' => 'delete', 'id' => $sara->id]]]);
        $first = $prep()['_action'];
        $second = $prep()['_action'];
        $this->assertSame('cancelled', AsfooraAction::find($first)->status); // the newest replaces the one before
        auth('filament')->logout();

        $ear = \Mockery::mock(\App\Domain\Conversations\VoiceTranscriber::class);
        $ear->shouldReceive('transcribe')->andReturn(\App\Domain\Conversations\TranscriptionResult::completed('نفذ يا عمي، نفذ.'));
        $this->app->instance(\App\Domain\Conversations\VoiceTranscriber::class, $ear);
        $this->mention(['text' => null, 'quoted' => ['text' => 'جهزت المسح', 'from_me' => true],
            'media' => [['media_type' => 'audio', 'mime' => 'audio/ogg', 'base64' => base64_encode('ogg')]]])->assertJson(['result' => 'asked']);
        $this->app->terminate();

        $this->assertSame('applied', AsfooraAction::find($second)->status);
        $this->assertNull(Staff::find($sara->id));
        $this->assertStringContainsString('اتنفّذ: 1', collect($this->sent())->last()[1]['message']);
        $this->assertSame(0, $chat->messages()->count()); // no new question for her
    }

    public function test_go_and_stop_words(): void
    {
        $w = \App\Domain\Asfoora\AsfooraWhatsapp::class;
        foreach (['نفذ', 'نفّذ', 'نفذ يا ولد، نفذ.', '🎙️ نفذ يا عمي، نفذ.', 'دوس بقى وامسح اليوزرات', 'تمام نفذها'] as $t) {
            $this->assertTrue($w::isGo($t), $t);
        }
        foreach (['امسح يوزر حسام تي ورودينا من على السيستم', 'لا متنفذش', 'عايز اعرف لو نفذت المسح امبارح ولا لا وليه حصل كده يعني'] as $t) {
            $this->assertFalse($w::isGo($t), $t);
        }
        $this->assertTrue($w::isStop('لا متنفذش'));
        $this->assertTrue($w::isStop('الغيها'));
    }

    public function test_a_customer_bot_in_a_group_does_nothing(): void
    {
        $this->bot->update(['mode' => 'live']);

        $this->mention()->assertJson(['result' => 'ignored']);
        $this->assertSame([], $this->sent());
    }

    public function test_her_prepared_change_waits_for_his_word(): void
    {
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => self::GROUP, 'whatsapp_bot_id' => $this->bot->id]);
        $action = AsfooraAction::create(['asfoora_chat_id' => $chat->id, 'kind' => 'aman_status', 'payload' => ['changes' => []], 'status' => 'pending']);

        $this->mention(['text' => 'الغي', 'quoted' => ['text' => 'جهزت التغيير', 'from_me' => true]])->assertJson(['result' => 'cancelled']);

        $this->assertSame('cancelled', $action->fresh()->status);
        $this->assertStringContainsString('لغيتها', $this->sent()[0][1]['message']);
    }

    public function test_her_number_never_takes_customers(): void
    {
        $this->postJson('/api/whatsapp/incoming-message', ['bot_id' => (string) $this->bot->id, 'wa_message_id' => 'P1', 'chat_jid' => '201011111111@s.whatsapp.net',
            'timestamp' => time(), 'type' => 'text', 'text' => 'عايز موتوسيكل'], ['X-BOT-TOKEN' => 'tok'])->assertJson(['asfoora' => 'denied']);
        $this->assertSame(0, WhatsappConversation::count());
        // told once a day, not answered
        $this->postJson('/api/whatsapp/incoming-message', ['bot_id' => (string) $this->bot->id, 'wa_message_id' => 'P2', 'chat_jid' => '201011111111@s.whatsapp.net',
            'timestamp' => time(), 'type' => 'text', 'text' => 'رد'], ['X-BOT-TOKEN' => 'tok'])->assertJson(['asfoora' => 'denied']);
        $this->assertCount(1, $this->sent());
        $this->assertSame(['201011111111@s.whatsapp.net', 'مش مسموحلي أرد عليك 🙏'], [$this->sent()[0][1]['jid'], $this->sent()[0][1]['message']]);
        $this->assertSame(0, AsfooraChat::count());

        // the system writing to a customer never picks her number
        $this->assertNull(DirectWhatsapp::conversation('201011111111'));
    }

    public function test_a_nudge_while_an_answer_is_being_made_is_told_where_it_stands_and_starts_nothing(): void
    {
        $chat = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => self::GROUP, 'whatsapp_bot_id' => $this->bot->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'فصلي حالات المرفوض من نوفمبر']);
        $chat->messages()->create(['role' => 'assistant', 'content' => '', 'meta' => ['pending' => true]]);
        $fake = new FakeAiProvider();
        $this->app->instance(AiProvider::class, $fake);

        $this->mention(['text' => '@99887766 لسه برضو ؟؟', 'quoted' => null])->assertJson(['result' => 'busy']);

        $this->assertSame(2, $chat->messages()->count());
        $this->assertSame([], $fake->requests());
        $sent = collect($this->sent())->firstWhere(fn ($x) => str_contains($x[0], 'send-message'));
        $this->assertStringContainsString('لسه شغالة على سؤالك «فصلي حالات المرفوض من نوفمبر»', $sent[1]['message']);

        // a real question is asked as usual
        $this->assertNull(\App\Domain\Asfoora\AsfooraWhatsapp::busyWith($chat, 'وكمان هاتلي طلبات حبيبة'));
    }

    public function test_her_whatsapp_answers_go_to_their_own_queue(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->mention()->assertJson(['result' => 'asked']);
        \Illuminate\Support\Facades\Queue::assertPushedOn('asfoora', \App\Jobs\AnswerAsfooraOnWhatsapp::class);
    }
}
