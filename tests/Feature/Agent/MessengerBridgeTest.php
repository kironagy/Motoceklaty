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
}
