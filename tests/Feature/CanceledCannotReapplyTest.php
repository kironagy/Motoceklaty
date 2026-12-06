<?php

namespace Tests\Feature;

use App\Agent\Tools\SendApplicationLinkTool;
use App\Domain\Applications\ApplicationService;
use App\Domain\Applications\StaffDecisionService;
use App\Models\InstallmentRequest;
use App\Models\Staff;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 2026-12-06: a request the showroom cancels tells him why, and he can't apply with us again. */
class CanceledCannotReapplyTest extends TestCase
{
    use RefreshDatabase;

    private function chatWithRequest(array $checks): array
    {
        $staff = Staff::create(['name' => 'Bot staff', 'email' => uniqid().'@x.test', 'password' => 'secret']);
        $bot = WhatsappBot::create(['staff_id' => $staff->id, 'name' => 'بوت', 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true, 'session_status' => 'connected']);
        $chat = WhatsappConversation::create(['whatsapp_bot_id' => $bot->id, 'phone' => '201012345678', 'status' => 'open']);
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('installment_requests')->insertGetId([
            'machine_id' => $machine, 'months' => 24, 'applicant_name' => 'محمد', 'applicant_phone' => '01012345678', 'status' => 'canceled', 'installment_type' => 'امان',
            'whatsapp_conversation_id' => $chat->id, 'checks_report' => json_encode($checks, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$chat, InstallmentRequest::find($id)];
    }

    public function test_the_cancel_notice_gives_the_reason_and_closes_the_door(): void
    {
        [, $request] = $this->chatWithRequest(['staff' => 'الرقم غلط']);

        $text = app(StaffDecisionService::class)->message($request, 'canceled', 'الرقم غلط');

        $this->assertStringContainsString('اتلغى', $text);
        $this->assertStringContainsString('السبب: الرقم غلط', $text);
        $this->assertStringContainsString('مش هينفع تقدّم طلب تقسيط تاني معانا', $text);
        $this->assertStringNotContainsString('تبدأ طلب جديد', $text);
    }

    public function test_the_bot_sends_no_new_link_after_the_showroom_canceled(): void
    {
        [$chat, $request] = $this->chatWithRequest(['staff' => 'الرقم غلط']);
        $tool = app(SendApplicationLinkTool::class);

        $this->assertTrue(SendApplicationLinkTool::canceledByShowroom($request));
        $this->assertFalse($tool->maySendLink($chat, newApplication: true));
    }

    public function test_a_customer_who_canceled_himself_may_ask_again(): void
    {
        [$chat, $request] = $this->chatWithRequest(['customer' => ApplicationService::CUSTOMER_CANCEL_NOTE]);

        $this->assertFalse(SendApplicationLinkTool::canceledByShowroom($request));
        $this->assertTrue(app(SendApplicationLinkTool::class)->maySendLink($chat, newApplication: true));
    }
}
