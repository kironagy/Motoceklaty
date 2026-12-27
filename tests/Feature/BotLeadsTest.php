<?php

namespace Tests\Feature;

use App\Domain\Bots\BotLeads;
use App\Filament\Resources\WhatsappBotResource\Pages\{BotActivityPage, ListWhatsappBots};
use App\Models\{Brand, Customer, DynamicForm, FormLink, Handoff, InstallmentRequest, Machine, Staff, WhatsappBot, WhatsappConversation, WhatsappMessage};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** Owner 2026-12-27: per bot and day - the requests filed, and who wrote without applying, with his number and the reason. */
class BotLeadsTest extends TestCase
{
    use RefreshDatabase;

    private WhatsappBot $bot;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-27 15:00:00');

        $owner = Staff::create(['name' => 'Owner', 'email' => uniqid().'@x.test', 'password' => 'secret']);
        $owner->forceFill(['is_hitler' => true])->save();
        $this->actingAs($owner, 'filament');
        $this->bot = $this->bot('بوت التقرير');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bot(string $name): WhatsappBot
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.test', 'password' => 'secret']);

        return WhatsappBot::create(['staff_id' => $staff->id, 'name' => $name, 'whatsapp_phone_number_id' => uniqid(), 'is_active' => true]);
    }

    /** a customer who wrote and was answered, two hours ago */
    private function chat(string $name, string $said = 'عايز اقسط', ?string $reply = 'تمام يا فندم', array $extra = [], ?WhatsappBot $bot = null, ?string $jid = null): WhatsappConversation
    {
        $bot ??= $this->bot;
        $phone = '20100000'.str_pad((string) ++$this->n, 4, '0', STR_PAD_LEFT);
        $jid ??= $phone.'@s.whatsapp.net';
        $digits = explode('@', $jid)[0];
        $customer = Customer::create(['whatsapp_bot_id' => $bot->id, 'jid' => $jid, 'phone' => $digits, 'push_name' => $name]);
        $chat = WhatsappConversation::create($extra + ['whatsapp_bot_id' => $bot->id, 'customer_id' => $customer->id, 'phone' => $digits, 'status' => 'open']);
        $this->message($chat, 'incoming', 'customer', $said, now()->subHours(2));
        if ($reply !== null) {
            $this->message($chat, 'outgoing', 'bot', $reply, now()->subHours(2)->addMinute());
        }

        return $chat;
    }

    private function message(WhatsappConversation $chat, string $direction, string $sender, string $text, $at, string $delivery = 'sent'): void
    {
        WhatsappMessage::create(['whatsapp_conversation_id' => $chat->id, 'whatsapp_bot_id' => $chat->whatsapp_bot_id, 'wa_message_id' => uniqid('', true),
            'direction' => $direction, 'sender_type' => $sender, 'type' => 'text', 'text' => $text, 'message' => $text,
            'delivery_status' => $direction === 'outgoing' ? $delivery : null])->forceFill(['created_at' => $at])->save();
    }

    private function request(array $data, $at = null): InstallmentRequest
    {
        $request = InstallmentRequest::create($data + ['machine_id' => $this->machine()->id, 'installment_type' => 'S', 'months' => 12, 'request_type' => 'bot', 'applicant_name' => 'مقدم', 'applicant_phone' => '0111'.random_int(1000000, 9999999), 'status' => 'paused']);
        if ($at) {
            $request->forceFill(['created_at' => $at])->saveQuietly();
        }

        return $request;
    }

    private function machine(): Machine
    {
        return Machine::firstOrCreate(['name' => 'Boxer'], ['brand_id' => Brand::firstOrCreate(['name' => 'Bajaj'], ['image' => 'b.jpg'])->id,
            'cash_price' => 50000, 'installment_price' => 55000, 'is_active' => true, 'availability' => 'in_stock', 'type' => 'normal']);
    }

    private function link(WhatsappConversation $chat, array $data, array $answers = []): FormLink
    {
        $form = DynamicForm::firstOrCreate(['name' => 'طلب']);
        $version = $form->hasMany(\App\Models\DynamicFormVersion::class)->firstOrCreate(['version' => 1], ['schema' => ['sections' => [['key' => 's', 'title' => 's', 'items' => [
            ['type' => 'text', 'data' => ['key' => 'name', 'label' => 'الاسم', 'required' => true, 'binding' => 'applicant.name']],
            ['type' => 'phone', 'data' => ['key' => 'phone', 'label' => 'الموبايل', 'required' => true, 'binding' => 'applicant.phone']],
            ['type' => 'document', 'data' => ['key' => 'id_front', 'label' => 'وش البطاقة', 'required' => true, 'binding' => 'applicant.id_front']],
        ]]]]]);
        $link = FormLink::create($data + ['token' => uniqid('', true), 'dynamic_form_version_id' => $version->id, 'customer_id' => $chat->customer_id,
            'whatsapp_conversation_id' => $chat->id, 'status' => 'sent', 'purpose' => 'apply', 'expires_at' => now()->addDays(7)]);
        foreach ($answers as $key => $value) {
            $link->answers()->create(['field_key' => $key, 'value' => $value]);
        }

        return $link;
    }

    private function tool(WhatsappConversation $chat, string $tool): void
    {
        $trace = DB::table('ai_traces')->insertGetId(['conversation_id' => $chat->id, 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ai_trace_steps')->insert(['trace_id' => $trace, 'seq' => 1, 'kind' => 'tool_call', 'tool_name' => $tool, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function report($day = null): array
    {
        return app(BotLeads::class)->report($this->bot, $day ?? today());
    }

    public function test_who_applied_is_counted_and_only_the_rest_are_leads(): void
    {
        $this->request(['whatsapp_conversation_id' => $this->chat('قدم')->id]);
        $before = $this->chat('قديم');
        $this->request(['whatsapp_conversation_id' => $before->id], now()->subDays(5));
        // staff filed it from the dashboard: only the phone ties it to his chat
        $byStaff = $this->chat('رفعه موظف');
        $this->request(['request_type' => 'normal', 'applicant_phone' => '0'.substr($byStaff->phone, 2)]);
        // he wrote yesterday, his form arrived today
        $late = $this->chat('امبارح');
        WhatsappMessage::where('whatsapp_conversation_id', $late->id)->update(['created_at' => now()->subDay()]);
        $this->request(['whatsapp_conversation_id' => $late->id]);
        $deleted = $this->chat('اتمسح');
        $this->request(['whatsapp_conversation_id' => $deleted->id])->delete();
        $lead = $this->chat('ماقدمش');
        $this->chat('simulator', jid: 'sim-1');
        $other = $this->bot('بوت تاني');
        $this->request(['whatsapp_conversation_id' => $this->chat('مش بتاعنا', bot: $other)->id]);

        $report = $this->report();
        $this->assertSame([5, 2, 2, 0, 1], [$report['customers'], $report['requests'], $report['applied_same_day'], $report['applied_later'], $report['applied_before']]);
        $this->assertEqualsCanonicalizing([$deleted->id, $lead->id], $report['leads']->pluck('id')->all());
        $this->assertSame('request_deleted', $report['leads']->firstWhere('id', $deleted->id)['reason']);
        $this->assertSame([$this->bot->id => 2, $other->id => 1], app(BotLeads::class)->requestTotals());

        // yesterday: he applied after it, so he is no lead there
        $yesterday = $this->report(today()->subDay());
        $this->assertSame([1, 0, 1, 0], [$yesterday['customers'], $yesterday['requests'], $yesterday['applied_later'], $yesterday['leads']->count()]);
    }

    public function test_the_reason_is_what_the_system_recorded(): void
    {
        $profile = \App\Domain\Applications\WorkProfiles::clean(['applicant_nationality' => 'foreign', 'work_stated' => true, 'occupation' => 'شيف', 'evidence' => 'شيف']);
        $age = ['age_eligibility' => ['customer' => ['age' => 18, 'status' => 'not_eligible', 'checked_at' => now()->toIso8601String(), 'reasons' => [['code' => 'AGE_OUT_OF_RANGE', 'params' => ['min' => 21, 'max' => 62]]]]]];
        $expected = [];
        $expect = function (string $reason, WhatsappConversation $chat) use (&$expected) {
            $expected[$chat->id] = $reason;

            return $chat;
        };

        $this->link($started = $expect('form_started', $this->chat('a')), ['status' => 'in_progress', 'first_opened_at' => now()], ['name' => 'كريم سامي']);
        $this->link($expect('form_opened', $this->chat('b')), ['status' => 'opened', 'first_opened_at' => now()]);
        $this->link($expect('form_not_opened', $this->chat('c')), []);
        $this->link($expect('form_closed', $this->chat('d')), ['status' => 'expired', 'expires_at' => now()->subHour()]);
        $aged = $expect('age', $this->chat('e', extra: ['state' => $age]));
        $expect('refused', $this->chat('f', extra: ['state' => ['work_profile' => $profile]]));
        $expect('no_reply', $this->chat('g', reply: null));
        $failed = $expect('send_failed', $this->chat('h', reply: null));
        $this->message($failed, 'outgoing', 'bot', 'رد', now()->subHour(), 'failed');
        Handoff::create(['conversation_id' => $expect('wants_staff', $this->chat('i'))->id, 'reason' => 'call_request', 'note' => 'بعد العصر', 'source' => 'ai', 'opened_at' => now()]);
        Handoff::create(['conversation_id' => $expect('cash', $this->chat('j'))->id, 'reason' => 'cash_purchase_confirmed', 'source' => 'ai', 'opened_at' => now()]);
        $this->tool($expect('price', $this->chat('k')), 'get_installment_offer');
        $this->tool($expect('requirements', $this->chat('l')), 'get_application_requirements');
        $silent = $expect('silent', $this->chat('m', reply: 'أهلا بيك. بتشتغل إيه؟'));
        $expect('one_message', $this->chat('n'));
        $this->message($expect('inquiry', $this->chat('o')), 'incoming', 'customer', 'شكرا', now()->subHours(3));

        $leads = $this->report()['leads']->keyBy('id');
        $this->assertEquals($expected, $leads->map(fn ($l) => $l['reason'])->sortKeys()->all());
        $this->assertStringContainsString('33%', $leads[$started->id]['detail']);
        $this->assertStringContainsString('وش البطاقة', $leads[$started->id]['detail']);
        $this->assertSame('السن اللي قاله 18 سنة والمسموح من 21 لـ 62', $leads[$aged->id]['detail']);
        $this->assertSame('آخر سؤال: بتشتغل إيه؟', $leads[$silent->id]['detail']);
    }

    public function test_a_hidden_whatsapp_id_is_never_shown_as_his_phone(): void
    {
        $hidden = $this->chat('مخفي', jid: '123456789012345@lid');
        $wrote = $this->chat('كتب رقمه', jid: '223456789012345@lid');
        $this->link($wrote, ['status' => 'in_progress'], ['phone' => '01012345678']);
        $messenger = $this->chat('ماسنجر', jid: 'fb-12345678901234@messenger');
        $known = $this->chat('معروف', jid: '323456789012345@lid', extra: ['real_phone' => '201098765432']);

        $phones = $this->report()['leads']->pluck('phone', 'id');
        $this->assertNull($phones[$hidden->id]);
        $this->assertNull($phones[$messenger->id]);
        $this->assertSame('01012345678', $phones[$wrote->id]);
        $this->assertSame('01098765432', $phones[$known->id]);
    }

    public function test_the_tab_filters_opens_the_chat_and_moves_between_days(): void
    {
        $this->chat('سليم المستني', reply: null);
        $asked = $this->chat('حازم الساكت', reply: 'بتشتغل إيه؟');

        Livewire::test(BotActivityPage::class, ['record' => $this->bot->id])
            ->set('tab', 'leads')
            ->assertSee('سليم المستني')->assertSee('البوت ماردش عليه')->assertSee('01000000001')
            ->call('pickReason', 'silent')
            ->assertSee('حازم الساكت')->assertDontSee('سليم المستني')
            ->call('openChat', $asked->id)->assertSee('عايز اقسط')
            ->set('search', '01000000001')->assertSee('مفيش عميل بالبحث ده')
            ->call('shiftDay', -1)->assertSet('reason', '')->assertSet('chat', null)
            ->set('search', '')->assertSee('مفيش عملاء من غير طلب في اليوم ده');
        Livewire::test(ListWhatsappBots::class)->assertSee('طلب اترفع النهارده');
    }

    public function test_the_day_downloads_as_excel(): void
    {
        $this->chat('=HYPERLINK("http://x")', '=1+1');
        $this->request(['whatsapp_conversation_id' => $this->chat('قدم')->id, 'applicant_name' => 'محمود فتحي']);
        Livewire::test(BotActivityPage::class, ['record' => $this->bot->id])->set('tab', 'leads')
            ->call('exportLeads')->assertFileDownloaded('تقرير بوت التقرير 2026-12-27.xlsx');

        $path = app(BotLeads::class)->excel($this->bot, today());
        $reader = new Reader();
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        unlink($path);

        $this->assertSame(['عملاء من غير طلب', 'الطلبات المرفوعة', 'ملخص اليوم'], array_keys($sheets));
        $this->assertCount(2, $sheets['عملاء من غير طلب']);
        $lead = $sheets['عملاء من غير طلب'][1];
        $this->assertSame(["'=HYPERLINK(\"http://x\")", '01000000001', 'بعت رسالة واحدة بس'], array_slice($lead, 0, 3));
        $this->assertSame("'=1+1", $lead[4]);
        $this->assertSame('محمود فتحي', $sheets['الطلبات المرفوعة'][1][1]);
        $this->assertSame(['عملاء من غير طلب', 1], $sheets['ملخص اليوم'][6]);
    }
}
