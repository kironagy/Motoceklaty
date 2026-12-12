<?php

namespace Tests\Feature;

use App\Agent\Runtime\AgentRunner;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\WhatsappBot;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Support\BranchListReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner 2026-12-12: «الفكرة ف حد ذاتها ان العميل مش بيتبعتله لوكيشن». */
class BranchLocationAlwaysSentTest extends TestCase
{
    use RefreshDatabase;

    private WhatsappConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Branch::create(['governorate' => 'الجيزة', 'city' => 'العمرانية', 'name' => 'فرع العمرانية', 'address' => '٢٨ ش ترعة الزمر', 'map_url' => 'https://maps.app.goo.gl/5b2YAaAbzdf8mam48', 'is_active' => true, 'sort' => 1]);
        Branch::create(['governorate' => 'القاهرة', 'city' => 'المطرية', 'name' => 'فرع جسر السويس', 'address' => 'ش متحف المطرية', 'map_url' => 'https://maps.app.goo.gl/kfC22wfnDA9Esec76', 'is_active' => true, 'sort' => 2]);
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        $bot = WhatsappBot::create(['staff_id' => $staff->id, 'name' => 'B', 'whatsapp_phone_number_id' => 'w'.uniqid(), 'is_active' => true]);
        $this->conversation = WhatsappConversation::create(['whatsapp_bot_id' => $bot->id, 'phone' => '201000000000', 'status' => 'open']);
    }

    private function said(string $text): void
    {
        WhatsappMessage::create(['whatsapp_conversation_id' => $this->conversation->id, 'whatsapp_bot_id' => $this->conversation->whatsapp_bot_id,
            'direction' => 'incoming', 'sender_type' => 'customer', 'delivery_status' => 'received', 'text' => $text, 'message' => $text]);
    }

    private function reply(array $messages): array
    {
        $method = new \ReflectionMethod(AgentRunner::class, 'withLocation');

        return $method->invoke(app(AgentRunner::class), (object) ['id' => 1, 'whatsapp_conversation_id' => $this->conversation->id], ['messages' => $messages])['messages'];
    }

    public function test_he_asks_where_we_are(): void
    {
        foreach (['ياريت تبعتلي اللوكيشن', 'المكان فين بالظبط', 'المعرض فين لوسمحت', 'وفين مكانكم', 'ممكن اعرف عنوان المعرض فين', 'عايز لوكيشن الفرع بس ممكن', 'خلاص تمام ابعث لي بس اللوكيشن واجي لك'] as $asked) {
            $this->assertTrue(BranchListReply::asksWhereWeAre($asked), $asked);
        }
        foreach (['حضرتك ابعث لك اللوكيشن', 'بعتلك اللوكيشن بتاعي', 'اكتب العنوان في الاستمارة ازاي', 'عايز دايو ٤ قسط'] as $not) {
            $this->assertFalse(BranchListReply::asksWhereWeAre($not), $not);
        }
    }

    public function test_a_reply_that_names_a_location_without_its_link(): void
    {
        $this->assertTrue(BranchListReply::claimsALocation('اتفضل يا باشا لوكيشن فرع جسر السويس'));
        $this->assertTrue(BranchListReply::claimsALocation("*فرع العمرانية*\nاللوكيشن:\nالمواعيد: السبت"));
        $this->assertFalse(BranchListReply::claimsALocation('تقصد لوكيشن أنهي فرع يا باشا؟'));
        $this->assertFalse(BranchListReply::claimsALocation('اللوكيشن: https://maps.app.goo.gl/kfC22wfnDA9Esec76'));
    }

    public function test_the_named_branch_link_goes_with_a_reply_that_had_none(): void
    {
        $this->said('ياريت تبعتلي اللوكيشن بتاع جسر السويس');

        $out = $this->reply(['اتفضل يا باشا لوكيشن فرع جسر السويس']);

        $this->assertStringContainsString('https://maps.app.goo.gl/kfC22wfnDA9Esec76', $out[0]);
        $this->assertStringNotContainsString('5b2YAaAbzdf8mam48', $out[0]);
    }

    public function test_where_are_you_answered_with_prices_gets_every_branch(): void
    {
        $this->said('المكان فين بظبط');

        $out = $this->reply(['دايو ٤ كاش بـ41,000.']);

        $this->assertStringStartsWith('دايو ٤ كاش', $out[0]);
        $this->assertStringContainsString('kfC22wfnDA9Esec76', $out[0]);
        $this->assertStringContainsString('5b2YAaAbzdf8mam48', $out[0]);
    }

    public function test_nothing_is_added_when_he_did_not_ask(): void
    {
        $this->said('عايز دايو ٤ قسط');

        $this->assertSame(['تمام يا باشا'], $this->reply(['تمام يا باشا']));
    }

    public function test_a_held_back_location_goes_with_his_next_reply(): void
    {
        $this->conversation->update(['state' => ['held_location' => true]]);
        $this->said('تمام');

        $out = $this->reply(['تمام يا باشا، مستنيك.']);

        $this->assertStringContainsString('maps.app.goo.gl', $out[0]);
        $this->assertArrayNotHasKey('held_location', (array) $this->conversation->fresh()->state);
    }

    public function test_empty_location_lines_are_filled(): void
    {
        $this->said('المعرض فين');

        $out = $this->reply(["عندنا 2 فروع:\n\n*فرع العمرانية*\nالعنوان: ٢٨ ش ترعة الزمر\nاللوكيشن:\nالمواعيد: السبت"]);

        $this->assertStringNotContainsString("اللوكيشن:\n", $out[0]);
        $this->assertSame(1, substr_count($out[0], "5b2YAaAbzdf8mam48"));
        $this->assertStringContainsString('اللوكيشن: https://maps.app.goo.gl/5b2YAaAbzdf8mam48', $out[0]);
    }
}
