<?php

namespace Tests\Feature\Agent;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Agent\Runtime\AgentRunner;
use App\Domain\Applications\WorkProfiles;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Machine;
use App\Models\Staff;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * توفير التوكنز 2026-12-16: تسجيل شغله والأداة اللي محتاجاه في نفس الخطوة
 * بيوفر نداء كامل للموديل. التسجيل بيتنفذ الأول دايمًا، ولو ما عدّاش زي ما هو
 * الأداة التانية ما بتتنفذش في الخطوة دي - زي ما كان بيحصل لما كانوا ورا بعض.
 */
class WorkProfileSameStepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agent.runtime.max_model_calls' => 5,
            'agent.runtime.max_tool_calls' => 10,
            'agent.runtime.wall_clock_seconds' => 30,
            'agent.fallback.message' => 'حصل عطل بسيط',
            'agent.handoff.max_failed_turns' => 2,
        ]);
    }

    private function conversation(string $says): WhatsappConversation
    {
        $staff = Staff::create(['name' => 'S', 'email' => 'a'.uniqid().'@x.com', 'password' => 'secret']);
        $bot = WhatsappBot::create(['staff_id' => $staff->id, 'name' => 'B', 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true]);
        $conversation = WhatsappConversation::create(['whatsapp_bot_id' => $bot->id, 'phone' => '2011', 'status' => 'open']);
        $customer = Customer::create(['whatsapp_bot_id' => $bot->id, 'jid' => '2011@s.whatsapp.net', 'phone' => '2011']);
        $conversation->update(['customer_id' => $customer->id]);
        WhatsappMessage::create(['whatsapp_conversation_id' => $conversation->id, 'direction' => 'incoming', 'sender_type' => 'customer', 'type' => 'text', 'text' => $says]);

        return $conversation;
    }

    private function turnFor(WhatsappConversation $conversation): object
    {
        $id = DB::table('whatsapp_message_jobs')->insertGetId([
            'whatsapp_bot_id' => $conversation->whatsapp_bot_id,
            'whatsapp_conversation_id' => $conversation->id,
            'status' => 'processing', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('whatsapp_message_jobs')->find($id);
    }

    private function fake(): FakeAiProvider
    {
        $fake = new FakeAiProvider();
        $this->app->instance(AiProvider::class, $fake);

        return $fake;
    }

    private function response(array $toolCalls): AiResponse
    {
        return new AiResponse([], $toolCalls, 'STOP', ['input_tokens' => 10, 'output_tokens' => 5], 'gemini-test', null, 12);
    }

    private function machine(): Machine
    {
        $brand = Brand::create(['name' => 'Bajaj', 'image' => 'b.jpg']);

        return Machine::create(['name' => 'بوكسر 150', 'brand_id' => $brand->id, 'cash_price' => 50000, 'is_active' => true, 'availability' => 'in_stock', 'type' => 'normal']);
    }

    private function work(string $evidence): array
    {
        return ['evidence' => $evidence, 'occupation' => 'شغال حر', 'work_stated' => true, 'customer_type' => 'self_employed',
            'work_type' => 'other', 'working_now' => 'yes', 'relation_to_workplace' => 'independent', 'insured' => 'unknown', 'applicant_gender' => 'male'];
    }

    /** نتايج الأدوات اللي رجعت للموديل في النداء التاني. */
    private function toolResults(FakeAiProvider $fake, int $request): array
    {
        $results = [];

        foreach ($fake->requests()[$request]->contents as $turn) {
            foreach ($turn['parts'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'tool_result') {
                    $results[$part['name'] ?? '?'] = $part['result'] ?? null;
                }
            }
        }

        return $results;
    }

    public function test_the_work_is_recorded_first_even_when_listed_after_the_tool_that_needs_it(): void
    {
        $conversation = $this->conversation('انا شغال حر');
        $machine = $this->machine();

        $fake = $this->fake();
        $fake->queue($this->response([
            ['id' => 't1', 'name' => 'get_installment_offer', 'args' => ['motorcycle_id' => $machine->id, 'customer_type' => 'self_employed']],
            ['id' => 't2', 'name' => 'record_work_profile', 'args' => $this->work('انا شغال حر')],
        ]));
        $fake->queue($this->response([['id' => 't3', 'name' => 'send_reply', 'args' => ['messages' => ['تمام']]]]));

        $result = app(AgentRunner::class)->run($this->turnFor($conversation));

        $this->assertSame(['تمام'], $result['messages']);
        $this->assertCount(2, $fake->requests());
        $this->assertSame('self_employed', app(WorkProfiles::class)->get($conversation->id)['customer_type'] ?? null);

        $results = $this->toolResults($fake, 1);
        $this->assertTrue((bool) data_get($results, 'record_work_profile.ok'));
        $this->assertNotSame('WORK_PROFILE_FIRST', data_get($results, 'get_installment_offer.error.code'));
    }

    public function test_a_failed_work_record_holds_the_tool_that_needs_it_in_the_same_step(): void
    {
        $conversation = $this->conversation('عايز اقسط المكنة');
        $machine = $this->machine();

        $fake = $this->fake();
        $fake->queue($this->response([
            // evidence he never wrote: the record is refused
            ['id' => 't1', 'name' => 'record_work_profile', 'args' => $this->work('انا موظف في شركة كبيرة')],
            ['id' => 't2', 'name' => 'get_installment_offer', 'args' => ['motorcycle_id' => $machine->id, 'customer_type' => 'self_employed']],
            ['id' => 't3', 'name' => 'send_reply', 'args' => ['messages' => ['القسط كذا']]],
        ]));
        $fake->queue($this->response([['id' => 't4', 'name' => 'send_reply', 'args' => ['messages' => ['حضرتك بتشتغل إيه؟']]]]));

        $result = app(AgentRunner::class)->run($this->turnFor($conversation));

        $this->assertSame(['حضرتك بتشتغل إيه؟'], $result['messages']);
        $this->assertCount(2, $fake->requests());

        $results = $this->toolResults($fake, 1);
        $this->assertFalse((bool) data_get($results, 'record_work_profile.ok'));
        $this->assertSame('WORK_PROFILE_FIRST', data_get($results, 'get_installment_offer.error.code'));
        $this->assertSame('WORK_PROFILE_FIRST', data_get($results, 'send_reply.error.code'));
    }

    public function test_a_type_other_than_the_recorded_one_is_held(): void
    {
        $conversation = $this->conversation('انا شغال حر');
        $machine = $this->machine();

        $fake = $this->fake();
        $fake->queue($this->response([
            ['id' => 't1', 'name' => 'record_work_profile', 'args' => $this->work('انا شغال حر')],
            ['id' => 't2', 'name' => 'get_installment_offer', 'args' => ['motorcycle_id' => $machine->id, 'customer_type' => 'employee']],
        ]));
        $fake->queue($this->response([['id' => 't3', 'name' => 'send_reply', 'args' => ['messages' => ['تمام']]]]));

        app(AgentRunner::class)->run($this->turnFor($conversation));

        $this->assertSame('WORK_PROFILE_FIRST', data_get($this->toolResults($fake, 1), 'get_installment_offer.error.code'));
    }
}
