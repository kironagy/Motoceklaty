<?php

namespace Tests\Feature;

use App\Console\Commands\ProcessWhatsappMessageJobs;
use App\Domain\Bots\BotDelays;
use App\Domain\Bots\NumberWarmup;
use App\Domain\Bots\ReminderPacer;
use App\Models\Customer;
use App\Models\Staff;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 2027-01-02: bot 96's new number was banned after a jump in customers and a 9:00 burst of reminders. */
class NumberWarmupTest extends TestCase
{
    use RefreshDatabase;

    private WhatsappBot $bot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Africa/Cairo')->setTime(12, 0));
        config(['services.whatsapp.worker_url' => 'http://worker.test', 'services.whatsapp.bot_token' => 'tok',
            'agent.delivery.warmup_daily_customers' => [3, 6]]);
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.test', 'password' => 'secret']);
        $this->bot = WhatsappBot::create(['staff_id' => $staff->id, 'name' => 'B', 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true]);
    }

    private function seen(?string $phone): WhatsappBot
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['sessions' => [['bot_id' => (string) $this->bot->id, 'connected' => true, 'status' => 'connected', 'phone' => $phone]]])]);
        $this->artisan('whatsapp:watch-sessions', ['--quiet-alerts' => true])->assertSuccessful();

        return $this->bot->refresh();
    }

    private function conversation(bool $answered): int
    {
        $phone = '2010'.random_int(10000000, 99999999);
        $customer = Customer::create(['whatsapp_bot_id' => $this->bot->id, 'jid' => $phone.'@s.whatsapp.net', 'phone' => $phone]);
        $id = WhatsappConversation::create(['whatsapp_bot_id' => $this->bot->id, 'customer_id' => $customer->id, 'phone' => $phone, 'status' => 'open'])->id;
        if ($answered) {
            DB::table('whatsapp_messages')->insert(['whatsapp_conversation_id' => $id, 'whatsapp_bot_id' => $this->bot->id, 'direction' => 'outgoing',
                'delivery_status' => 'sent', 'text' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function turn(int $conversationId): int
    {
        return DB::table('whatsapp_message_jobs')->insertGetId(['whatsapp_bot_id' => $this->bot->id, 'whatsapp_conversation_id' => $conversationId,
            'from' => $conversationId.'@s.whatsapp.net', 'status' => 'pending', 'attempts' => 0, 'process_after' => now()->subSecond(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function claim(): ?object
    {
        return (new \ReflectionMethod(ProcessWhatsappMessageJobs::class, 'claimNextJob'))->invoke(app(ProcessWhatsappMessageJobs::class));
    }

    public function test_a_number_seen_first_or_changed_starts_a_warm_up_and_a_relink_does_not(): void
    {
        $this->assertSame(1, NumberWarmup::for($this->seen('201000000001'))['day']);

        $this->travel(25)->hours();
        $this->assertSame(['day' => 2, 'days' => 2, 'per_day' => 6, 'per_hour' => 5], NumberWarmup::for($this->seen('201000000001')));

        $this->travel(25)->hours();
        $this->assertNull(NumberWarmup::for($this->seen('201000000001')), 'the two days are over');
        $this->assertNull(NumberWarmup::for($this->seen(null)), 'a worker that does not say the number changes nothing');

        $this->assertSame(1, NumberWarmup::for($this->seen('201000000002'))['day'], 'another number on the same bot');
    }

    public function test_a_number_working_before_this_is_not_slowed_down(): void
    {
        $this->bot->update(['linked_phone_since' => now()->subMonths(2)]);

        $this->assertNull(NumberWarmup::for($this->seen('201000000001')));
        $this->assertSame('201000000001', $this->bot->linked_phone);
    }

    public function test_at_the_cap_new_customers_wait_and_started_conversations_go_on(): void
    {
        $this->seen('201000000001');
        $known = $this->conversation(true);
        $this->conversation(true);
        $first = $this->turn($this->conversation(false));
        $this->assertSame($first, $this->claim()?->id, '2 of 3: a new customer is taken');
        DB::table('whatsapp_message_jobs')->where('id', $first)->update(['status' => 'done', 'locked_at' => null]);

        $this->conversation(true);
        $new = $this->turn($this->conversation(false));
        $this->assertNull($this->claim(), '3 of 3: the next new customer waits');

        $going = $this->turn($known);
        $this->assertSame($going, $this->claim()?->id, 'who was already answered is still answered');
        DB::table('whatsapp_message_jobs')->where('id', $going)->update(['status' => 'done', 'locked_at' => null]);

        $this->assertStringContainsString('وصل لحد التسخين', collect(app(BotDelays::class)->blockers($this->bot))->pluck('title')->implode('|'));

        $this->travel(25)->hours();
        $this->assertSame($new, $this->claim()?->id, 'he is answered when the day frees');
    }

    public function test_a_morning_of_reminders_is_spread_and_capped_per_number(): void
    {
        config(['agent.reminders.gap_minutes' => 10, 'agent.reminders.max_per_day' => 5]);
        $pacer = app(ReminderPacer::class);
        $other = WhatsappBot::create(['staff_id' => $this->bot->staff_id, 'name' => 'C', 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true]);

        $at = [];
        for ($minute = 0; $minute < 600; $minute++) {
            if ($pacer->allows($this->bot)) {
                $pacer->record($this->bot);
                $at[] = $minute;
                $this->assertTrue($pacer->allows($other), 'each number has its own count');
            }
            $this->travel(1)->minutes();
        }

        $this->assertCount(5, $at);
        foreach (range(1, 4) as $i) {
            $this->assertGreaterThanOrEqual(10, $at[$i] - $at[$i - 1]);
        }
        $this->travel(1)->days();
        $this->assertTrue($pacer->allows($this->bot));
    }

    public function test_a_new_number_sends_fewer_reminders_and_a_warned_one_none(): void
    {
        $this->seen('201000000001');
        $pacer = app(ReminderPacer::class);
        $pacer->record($this->bot);
        $this->travel(30)->minutes();
        $this->assertFalse($pacer->allows($this->bot), 'the warm-up gap is longer');
        $this->travel(40)->minutes();
        $this->assertTrue($pacer->allows($this->bot));

        $this->bot->update(['wa_limit_level' => 'first_warning', 'wa_limit_until' => now()->addDay()]);
        $this->assertFalse($pacer->allows($this->bot));
    }
}
