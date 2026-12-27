<?php

namespace Tests\Feature\Agent;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Domain\Messenger\MessengerBridge;
use App\Models\WhatsappConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MessengerBridgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.runtime.max_model_calls' => 6,
            'agent.runtime.max_tool_calls' => 10,
            'agent.runtime.wall_clock_seconds' => 30,
        ]);
    }

    private function reply(FakeAiProvider $fake, string $text): void
    {
        $fake->queue(new AiResponse([], [['id' => 't'.uniqid(), 'name' => 'send_reply', 'args' => ['messages' => [$text]]]], 'STOP', ['input_tokens' => 10, 'output_tokens' => 5], 'gemini-test', null, 10));
    }

    public function test_a_messenger_user_gets_the_whatsapp_agent_reply_in_one_kept_conversation(): void
    {
        Http::fake();
        $fake = new FakeAiProvider();
        $this->app->instance(AiProvider::class, $fake);
        $this->reply($fake, 'أهلاً بيك، تحت أمرك');
        $this->reply($fake, 'تمام');

        $bridge = app(MessengerBridge::class);
        $first = $bridge->turn('1234567890', 'Ahmed Ali', 'عايز موتوسيكل');
        $second = $bridge->turn('1234567890', 'Ahmed Ali', 'كاش');

        $this->assertNull($first['error']);
        $this->assertSame(['أهلا بيك، تحت أمرك'], $first['reply']);
        $this->assertSame(['تمام'], $second['reply']);
        $this->assertFalse($first['handed_off']);
        $this->assertSame(1, WhatsappConversation::where('phone', 'fb-1234567890')->count());
        $this->assertFalse((bool) $bridge->bot()->is_active);
        Http::assertNothingSent();
    }

    public function test_a_handed_off_messenger_user_waits_for_staff_until_mgsc_resumes_him(): void
    {
        $fake = new FakeAiProvider();
        $this->app->instance(AiProvider::class, $fake);
        $bridge = app(MessengerBridge::class);
        $bridge->conversation('555', null)->update(['status' => 'awaiting_agent']);

        $silent = $bridge->turn('555', null, 'انا عايز فلوسي');
        $this->assertTrue($silent['handed_off']);
        $this->assertSame([], $silent['reply']);

        $this->reply($fake, 'تحت أمرك');
        $back = $bridge->turn('555', null, 'تمام شكرا', resume: true);
        $this->assertFalse($back['handed_off']);
        $this->assertSame(['تحت أمرك'], $back['reply']);
    }

    public function test_the_command_reads_json_and_prints_the_result_between_markers(): void
    {
        $this->artisan('messenger:turn')->expectsOutputToContain('BAD_INPUT')->assertFailed();
    }

    public function test_messenger_chats_count_for_the_chosen_bots_staff_and_stay_with_their_first_bot(): void
    {
        $fake = new FakeAiProvider();
        $this->app->instance(AiProvider::class, $fake);
        foreach (range(1, 3) as $_) {
            $this->reply($fake, 'تمام');
        }

        $walaa = \App\Models\Staff::create(['name' => 'Walaa', 'email' => strtolower('Walaa').'@t.test', 'password' => 'x']);
        $sama = \App\Models\Staff::create(['name' => 'Sama', 'email' => strtolower('Sama').'@t.test', 'password' => 'x']);
        $botA = \App\Models\WhatsappBot::create(['whatsapp_phone_number_id' => 'Wa12', 'name' => 'بوت ولاء', 'staff_id' => $walaa->id, 'is_active' => true]);
        $botB = \App\Models\WhatsappBot::create(['whatsapp_phone_number_id' => 'Wa16', 'name' => 'بوت سما', 'staff_id' => $sama->id, 'is_active' => true]);

        $bridge = app(MessengerBridge::class);
        $this->assertEqualsCanonicalizing([$botA->id, $botB->id], MessengerBridge::choosableBots()->pluck('id')->all());

        $first = $bridge->turn('42', null, 'السلام عليكم', forBotId: $botA->id);
        $this->assertSame('ماسنجر - بوت ولاء', $first['bot']);
        $conv = WhatsappConversation::where('phone', 'fb-42')->firstOrFail();
        $this->assertSame($walaa->id, \App\Models\WhatsappBot::find($conv->whatsapp_bot_id)->staff_id);
        $this->assertFalse((bool) \App\Models\WhatsappBot::find($conv->whatsapp_bot_id)->is_active);

        // the owner switched to Sama's bot the next day: an old customer stays with Walaa, a new one goes to Sama
        $this->assertSame('ماسنجر - بوت ولاء', $bridge->turn('42', null, 'عايز اقسط', forBotId: $botB->id)['bot']);
        $this->assertSame('ماسنجر - بوت سما', $bridge->turn('43', null, 'السلام عليكم', forBotId: $botB->id)['bot']);
        $this->assertSame(1, WhatsappConversation::where('phone', 'fb-42')->count());

        // twins are never offered as a choice
        $this->assertEqualsCanonicalizing([$botA->id, $botB->id], MessengerBridge::choosableBots()->pluck('id')->all());
    }
}
