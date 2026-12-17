<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\WhatsappBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Owner 2026-12-17: ~200 «أرقام واتساب واقفة» messages a day on 01028887119. A down bot is said when it
 * goes down (or goes down again after it came back), and the same down bot at most twice a day.
 */
class WhatsappSessionAlertsTest extends TestCase
{
    use RefreshDatabase;

    private array $live = [];

    private WhatsappBot $habiba;

    private WhatsappBot $yousef;

    private WhatsappBot $healthy;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gemini.alerts.whatsapp_number' => '201028887119', 'services.whatsapp.worker_url' => 'http://worker.test', 'services.whatsapp.bot_token' => 'tok']);
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.test', 'password' => 'secret']);
        $bot = fn ($name) => WhatsappBot::create(['staff_id' => $staff->id, 'name' => $name, 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true]);
        $this->habiba = $bot('حبيبة');
        $this->yousef = $bot('يوسف');
        $this->healthy = $bot('شغال');
        $this->live = [$this->habiba->id => true, $this->yousef->id => true, $this->healthy->id => true];
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/status')) {
                return Http::response(['sessions' => collect($this->live)->map(fn ($up, $id) => ['bot_id' => (string) $id, 'connected' => $up, 'status' => $up ? 'connected' : 'logged_out'])->values()->all()]);
            }

            return Http::response(['ok' => true]);
        });
    }

    private function check(): void
    {
        $this->artisan('whatsapp:watch-sessions')->assertSuccessful();
    }

    /** @return list<string> */
    private function alerts(): array
    {
        return Http::recorded()->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/send-message'))->map(fn ($pair) => $pair[0]['message'])->values()->all();
    }

    public function test_a_down_bot_is_said_once_not_every_check(): void
    {
        $this->live[$this->habiba->id] = false;
        // a whole day of checks every 5 minutes, the bot down all day
        for ($i = 0; $i < 6 * 12; $i++) {
            $this->check();
            $this->travel(5)->minutes();
        }

        $this->assertCount(1, $this->alerts(), 'six hours down: one alert');
        $this->assertStringContainsString('حبيبة', $this->alerts()[0]);
        $this->assertSame('201028887119@s.whatsapp.net', Http::recorded()->first(fn ($p) => str_ends_with($p[0]->url(), '/send-message'))[0]['jid']);
    }

    public function test_still_down_is_reminded_at_most_twice_a_day(): void
    {
        $this->travelTo(now('Africa/Cairo')->startOfDay()->addHour());
        $this->live[$this->habiba->id] = false;
        for ($i = 0; $i < 22 * 12; $i++) {
            $this->check();
            $this->travel(5)->minutes();
        }

        $this->assertCount(2, $this->alerts(), 'down 22 hours: the alert and one reminder');
        $this->assertStringContainsString('لسه واقف من', $this->alerts()[1]);
    }

    public function test_another_bot_going_down_is_a_new_alert_naming_only_it(): void
    {
        $this->live[$this->habiba->id] = false;
        $this->check();
        $this->travel(10)->minutes();
        $this->live[$this->yousef->id] = false;
        $this->check();
        $this->travel(5)->minutes();
        $this->check();

        $this->assertCount(2, $this->alerts());
        $this->assertStringContainsString('• يوسف', $this->alerts()[1]);
        $this->assertStringNotContainsString('• حبيبة', $this->alerts()[1]);
        $this->assertStringContainsString('ولسه واقفين من قبل: حبيبة', $this->alerts()[1]);
    }

    public function test_the_same_bot_down_again_after_it_came_back_is_new_but_flapping_stops_at_the_cap(): void
    {
        $this->live[$this->habiba->id] = false;
        $this->check();
        $this->travel(5)->minutes();
        $this->live[$this->habiba->id] = true;
        $this->check();
        $this->travel(5)->minutes();
        $this->live[$this->habiba->id] = false;
        $this->check();
        $this->assertCount(2, $this->alerts(), 'down again after it came back: said again');

        // it keeps dropping and coming back: nothing more today
        for ($i = 0; $i < 20; $i++) {
            $this->travel(5)->minutes();
            $this->live[$this->habiba->id] = $i % 2 === 0;
            $this->check();
        }
        $this->assertCount(2, $this->alerts());

        // a new day: down again is said again
        $this->travelTo(now('Africa/Cairo')->addDay()->startOfDay()->addHours(9));
        $this->live[$this->habiba->id] = true;
        $this->check();
        $this->live[$this->habiba->id] = false;
        $this->check();
        $this->assertCount(3, $this->alerts());
    }

    public function test_quiet_alerts_and_no_connected_bot_send_nothing_and_a_failed_send_is_tried_again(): void
    {
        $this->live[$this->habiba->id] = false;
        $this->artisan('whatsapp:watch-sessions --quiet-alerts')->assertSuccessful();
        $this->assertSame([], $this->alerts());

        // every bot down: nothing to send it through - not counted, said once one is back
        $this->live = array_map(fn () => false, $this->live);
        $this->check();
        $this->assertSame([], $this->alerts());
        $this->live[$this->healthy->id] = true;
        $this->travel(5)->minutes();
        $this->check();
        $this->assertCount(1, $this->alerts());
        $this->assertStringContainsString('حبيبة', $this->alerts()[0]);
        $this->assertStringContainsString('يوسف', $this->alerts()[0]);
    }
}
