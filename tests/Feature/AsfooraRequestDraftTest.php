<?php

namespace Tests\Feature;

use App\Domain\Asfoora\AsfooraTools;
use App\Domain\Asfoora\RequestDraft;
use App\Domain\Documents\DocumentPipeline;
use App\Models\AsfooraChat;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\MessageMedia;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner 2026-11-30: he files a request through «عصفورة» - photos read, what is missing said, filed after his «ارفع». */
class AsfooraRequestDraftTest extends TestCase
{
    use RefreshDatabase;

    private const NID = '29901011234567';

    private function media(string $name): MessageMedia
    {
        $path = 'asfoora-uploads/1/'.$name;
        Storage::disk('public')->put($path, 'img');

        return MessageMedia::create(['message_id' => null, 'media_type' => 'image', 'mime' => 'image/jpeg', 'disk' => 'public', 'path' => $path, 'size' => 3, 'original_filename' => $name, 'analysis' => ['source' => 'asfoora']]);
    }

    public function test_photos_are_read_what_is_missing_is_said_and_it_is_filed_only_after_a_confirmed_summary(): void
    {
        Queue::fake();
        Storage::fake('public');
        $owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $this->actingAs($owner, 'filament');
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر 150', 'brand_id' => $brand, 'installment_price' => 60000, 'created_at' => now(), 'updated_at' => now()]);
        InstallmentSystem::create(['name' => 'امان - الجيزة', 'plans' => [['months' => 12, 'interest' => 30], ['months' => 24, 'interest' => 50]], 'is_active' => true]);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        AsfooraTools::$chatId = $chat->id;

        $front = $this->media('front.jpg');
        $back = $this->media('back.jpg');
        $this->mock(DocumentPipeline::class, function ($m) use ($front) {
            $m->shouldReceive('readForForm')->andReturnUsing(fn ($media) => $media->id === $front->id
                ? ['type' => 'national_id_front', 'legibility' => 'clear', 'confidence' => 0.9, 'fields' => ['full_name' => 'محمد علي حسن', 'national_id' => self::NID]]
                : ['type' => 'national_id_back', 'legibility' => 'unreadable', 'confidence' => 0.4, 'fields' => []]);
        });

        $draft = RequestDraft::open($chat->id, $owner->id);
        RequestDraft::addMedia($draft, [$front, $back]);
        RequestDraft::readPending($draft->fresh());

        $s = AsfooraTools::call('request_draft', []);
        $this->assertSame('محمد علي حسن', $s['summary']['اسم العميل'] ?? null, json_encode($s, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::NID, $s['summary']['الرقم القومي']);
        $this->assertSame(['البطاقة (وش)', 'البطاقة (ضهر)'], array_column($s['photos'], 'place'));
        $this->assertContains('البطاقة (ضهر): الصورة مش واضحة', $s['warnings']);
        $this->assertContains('رقم التليفون', $s['missing']);
        $this->assertContains('المكنة', $s['missing']);
        $this->assertFalse($s['complete']);

        $u = AsfooraTools::call('request_draft_update', ['fields' => ['applicant_phone' => '0101234', 'months' => 36, 'installment_type' => 'الجيزة', 'machine_id' => 'بوكسر']]);
        $this->assertArrayHasKey('applicant_phone', $u['errors']);
        $this->assertStringContainsString('12، 24', $u['errors']['months'] ?? '');

        AsfooraTools::call('request_draft_update', ['fields' => [
            'applicant_phone' => '٠١٠٦٠١٠٤٤٨١', 'months' => 24, 'deposit' => '5,000', 'work_status' => 'دخل حر', 'free_work_name' => 'سواق توك توك',
            'applicant_building_number' => '5', 'applicant_street' => 'التحرير', 'applicant_branch_street' => 'الهرم', 'applicant_governorate' => 'الجيزة',
            'applicant_area' => 'فيصل', 'applicant_landmark' => 'جنب الجامع', 'applicant_floor' => '2', 'applicant_apartment' => '4',
        ]]);

        AsfooraTools::$answerId = 10;
        $s = AsfooraTools::call('request_draft', []);
        $this->assertTrue($s['complete'], json_encode($s['missing'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('بوكسر 150', $s['summary']['المكنة']);
        $this->assertSame('امان - الجيزة', $s['summary']['نظام التقسيط']);

        // the same answer that showed the summary cannot file it
        $this->assertFalse(AsfooraTools::call('request_draft_submit', [])['ok']);

        // a change after the summary needs a new one
        AsfooraTools::$answerId = 11;
        AsfooraTools::call('request_draft_update', ['fields' => ['deposit' => '6000']]);
        $this->assertFalse(AsfooraTools::call('request_draft_submit', [])['ok']);
        AsfooraTools::call('request_draft', []);

        AsfooraTools::$answerId = 12;
        $r = AsfooraTools::call('request_draft_submit', []);
        $this->assertTrue($r['ok'], json_encode($r, JSON_UNESCAPED_UNICODE));
        $request = InstallmentRequest::find($r['request_id']);
        $this->assertSame($owner->id, (int) $request->staff_id);
        $this->assertSame('normal', $request->request_type);
        $this->assertSame('new_request', $request->status);
        $this->assertSame('01060104481', $request->applicant_phone);
        $this->assertEquals(6000, (float) $request->deposit);
        $this->assertEquals(60000, (float) $request->machine_installment_price);
        $this->assertStringContainsString('التحرير', $request->applicant_address);
        $this->assertStringStartsWith('installments/applicants/', $request->applicant_id_image);
        Storage::disk('public')->assertExists($request->applicant_id_image);
        Queue::assertPushed(\App\Jobs\SendNewRequestSms::class);

        // the same customer again: it is blocked
        AsfooraTools::$answerId = 13;
        AsfooraTools::call('request_draft', ['new' => true]);
        $again = AsfooraTools::call('request_draft_update', ['fields' => ['applicant_national_id' => self::NID]]);
        $this->assertStringContainsString("طلب #{$request->id}", implode(' ', $again['state']['blockers']));
    }

    public function test_a_watch_cannot_file_and_another_employee_gets_it(): void
    {
        $owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        AsfooraTools::$chatId = $chat->id;
        RequestDraft::open($chat->id, $owner->id);
        $this->assertArrayHasKey('error', AsfooraTools::call('request_draft_submit', []));

        Staff::create(['name' => 'Mahmoud', 'email' => 'm@x.test', 'password' => 'secret']);
        $u = AsfooraTools::call('request_draft_update', ['staff' => 'Mahmoud']);
        $this->assertSame('Mahmoud', $u['state']['summary']['هيترفع على اسم']);
    }

    /** 2026-12-01: «@endif@if» glued together broke the page for any chat with a file message. */
    public function test_the_page_shows_a_message_with_a_sheet_and_photos(): void
    {
        $owner = Staff::create(['name' => 'El Hawi', 'email' => 'h@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true, 'is_hitler' => true]);
        $chat = \App\Models\AsfooraChat::create(['staff_id' => $owner->id]);
        \App\Models\AsfooraMessage::create(['asfoora_chat_id' => $chat->id, 'role' => 'user', 'content' => 'دي صور الطلب', 'meta' => [
            'file' => ['name' => 'sheet.xlsx'],
            'images' => [['url' => '/storage/a.jpg', 'name' => 'a.jpg', 'pdf' => false], ['url' => '/storage/b.pdf', 'name' => 'b.pdf', 'pdf' => true]],
        ]]);
        $this->actingAs($owner, 'filament');

        \Livewire\Livewire::test(\App\Filament\Pages\Asfoora::class)->call('openChat', $chat->id)
            ->assertSee('sheet.xlsx')->assertSee('/storage/a.jpg')->assertSee('PDF');
    }
}
