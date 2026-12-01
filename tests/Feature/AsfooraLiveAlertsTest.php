<?php

namespace Tests\Feature;

use App\Domain\Asfoora\AsfooraTools;
use App\Models\AsfooraChat;
use App\Models\AsfooraWatch;
use App\Models\Attendance;
use App\Models\Staff;
use App\Models\WhatsappBot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 2026-12-01: «عايز أي موظف يبصم تبعتلي تقولي فلان بصم» - at once, not on a schedule. */
class AsfooraLiveAlertsTest extends TestCase
{
    use RefreshDatabase;

    private Staff $owner;

    private Staff $mahmoud;

    private Staff $walaa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'services.whatsapp.worker_url' => 'http://worker.test', 'services.whatsapp.bot_token' => 'tok']);
        Http::fake(['worker.test/*' => Http::response(['ok' => true])]);
        $this->owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $this->mahmoud = Staff::create(['name' => 'Mahmoud', 'email' => 'm@x.test', 'password' => 'secret']);
        $this->walaa = Staff::create(['name' => 'Walaa', 'email' => 'w@x.test', 'password' => 'secret']);
        $bot = WhatsappBot::create(['name' => 'عصفورة', 'staff_id' => $this->owner->id, 'whatsapp_phone_number_id' => 'asf', 'is_active' => true, 'mode' => 'asfoora']);
        $this->actingAs($this->owner, 'filament');
        AsfooraTools::$chatId = AsfooraChat::create(['staff_id' => $this->owner->id, 'whatsapp_jid' => '5551@lid', 'whatsapp_bot_id' => $bot->id])->id;
    }

    /** @return list<string> the WhatsApp messages sent */
    private function said(): array
    {
        // the test's terminate() runs every earlier after-response callback again; the worker drops a repeated client_id
        return Http::recorded()->unique(fn ($p) => $p[0]->data()['client_id'] ?? '')->map(fn ($p) => $p[0]->data()['message'] ?? null)->filter()->values()->all();
    }

    public function test_every_clock_in_and_out_reaches_him_at_once(): void
    {
        AsfooraTools::call('live_alerts', ['event' => 'attendance']);

        $a = Attendance::create(['staff_id' => $this->mahmoud->id, 'attendance_date' => now()->toDateString(), 'check_in_at' => now()->setTime(13, 22)]);
        $this->app->terminate();
        $this->assertStringContainsString('🟢 Mahmoud بصم حضور', $this->said()[0]);
        $this->assertSame('5551@lid', Http::recorded()[0][0]->data()['jid']);

        $a->update(['check_out_at' => now()->setTime(21, 5)]);
        $a->update(['notes' => 'x']); // another save is not another alert
        $this->app->terminate();
        $this->assertCount(2, $this->said());
        $this->assertStringContainsString('🔴 Mahmoud بصم انصراف', $this->said()[1]);
        $this->assertSame(1, \App\Models\Notification::where('user_id', $this->owner->id)->where('message', 'like', '%حضور%')->count());
    }

    public function test_only_the_employees_he_named_and_it_stops_when_he_says(): void
    {
        AsfooraTools::call('live_alerts', ['event' => 'attendance', 'staff' => [$this->walaa->id]]);
        Attendance::create(['staff_id' => $this->mahmoud->id, 'attendance_date' => now()->toDateString(), 'check_in_at' => now()]);
        $this->app->terminate();
        $this->assertSame([], $this->said());

        AsfooraTools::call('live_alerts', ['event' => 'attendance', 'on' => false]);
        Attendance::create(['staff_id' => $this->walaa->id, 'attendance_date' => now()->toDateString(), 'check_in_at' => now()]);
        $this->app->terminate();
        $this->assertSame([], $this->said());
        $this->assertSame(0, AsfooraWatch::where('is_active', true)->count());
    }

    public function test_the_scheduled_watcher_never_runs_a_live_alert(): void
    {
        AsfooraTools::call('live_alerts', ['event' => 'attendance']);
        $this->assertNull(AsfooraWatch::sole()->next_run_at);
        $this->assertSame(0, AsfooraWatch::where('next_run_at', '<=', now())->count());
        $this->assertStringContainsString('لحظتها', AsfooraWatch::sole()->describe());
    }
}
