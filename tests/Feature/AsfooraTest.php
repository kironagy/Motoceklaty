<?php

namespace Tests\Feature;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\AiResponse;
use App\Agent\Providers\FakeAiProvider;
use App\Domain\Asfoora\AsfooraAgent;
use App\Domain\Asfoora\AsfooraExcel;
use App\Domain\Asfoora\ReadOnlyQuery;
use App\Filament\Pages\Asfoora;
use App\Models\AsfooraChat;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 2026-11-26: «عصفورة» only reads, only for is_hitler, and its Excel holds every row. */
class AsfooraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
    }

    private function staff(array $flags = []): Staff
    {
        return Staff::create($flags + ['name' => 'يوسف', 'email' => uniqid().'@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true]);
    }

    private function requests(int $count, string $status, ?int $staffId = null): void
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 1; $i <= $count; $i++) {
            DB::table('installment_requests')->insert([
                'applicant_name' => "عميل {$i}", 'applicant_phone' => '0100000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'installment_type' => 'امان', 'machine_id' => $machine, 'months' => 24, 'status' => $status,
                'staff_id' => $staffId, 'checks_report' => json_encode('ناقص ورق', JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_the_query_guard_refuses_anything_but_one_plain_read(): void
    {
        foreach ([
            "update staff set name = 'x'", 'select 1; delete from staff', 'select * from staff -- x', 'select * from staff /* x */',
            'select password from staff', 'select * from gemini_api_keys', 'select * from aman_tokens', 'select sleep(3)',
            "select * into outfile '/tmp/x' from staff", 'with x as (select 1) delete from staff', 'select * from information_schema.tables',
            'select * from staff for update', 'select benchmark(1000, md5(1))', "select load_file('/etc/passwd')",
        ] as $sql) {
            try {
                ReadOnlyQuery::check($sql);
                $this->fail("not refused: {$sql}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // a word inside a string is only data
        $this->assertSame(['x' => 'update me'], ReadOnlyQuery::run("select 'update me' as x")['rows'][0]);
    }

    public function test_reads_never_return_a_password_and_cannot_write(): void
    {
        $this->staff();
        $row = ReadOnlyQuery::run('select * from staff')['rows'][0];
        $this->assertArrayHasKey('name', $row);
        $this->assertArrayNotHasKey('password', $row);
        $this->assertArrayNotHasKey('remember_token', $row);

        // even a write that got past the guard fails inside its READ ONLY transaction
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('START TRANSACTION READ ONLY');
            try {
                DB::statement("update staff set name = 'x'");
                $this->fail('the read only transaction let a write through');
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            } finally {
                DB::statement('ROLLBACK');
            }
        }
        $this->assertSame(0, DB::table('staff')->where('name', 'x')->count());
    }

    public function test_it_answers_from_a_tool_and_its_excel_has_every_row(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $this->requests(70, 'paused', $owner->id);
        $this->requests(5, 'approved', $owner->id);

        $fake = new FakeAiProvider();
        $fake->queue(new AiResponse([], [['id' => 'c1', 'name' => 'list_requests', 'args' => ['statuses' => ['paused']]]], 'TOOL', ['total_tokens' => 10], 'bormaa:test', null, 1));
        $fake->queue(new AiResponse(['عندك **70 طلب متوقف**، أولهم #75. الباقي في ملف الإكسيل.'], [], 'STOP', ['total_tokens' => 10], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);

        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $answer = app(AsfooraAgent::class)->answer($chat, 'الطلبات المتوقفة');

        $this->assertStringContainsString('70 طلب', $answer->content);
        $this->assertArrayNotHasKey('pending', $answer->meta);
        // the AI got one page of them and the real total
        $result = json_decode((string) json_encode($fake->requests()[1]->contents[2]['parts'][0]['result']), true);
        $this->assertSame(70, $result['total_matching']);
        $this->assertCount(30, $result['requests']);
        // the AI never sees the database's own clock - it gets today's date
        $this->assertStringContainsString(now()->toDateString(), $fake->requests()[0]->system);

        // the file is the whole list, run again
        $path = AsfooraExcel::write($answer, 'الطلبات المتوقفة');
        $zip = new \ZipArchive();
        $zip->open($path);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);
        // the header + all 70 requests
        $this->assertSame(1 + 70, substr_count($sheet, '<row '));
        $this->assertStringContainsString('rightToLeft="true"', $sheet);

        $this->assertStringContainsString('/admin/deliveries/75/edit', Asfoora::render_answer($answer->content));
    }

    public function test_the_history_tells_who_uploaded_who_took_it_and_who_it_was_taken_from(): void
    {
        $mariam = $this->staff(['name' => 'مريم']);
        $beso = $this->staff(['name' => 'beso']);
        $manga = $this->staff(['name' => 'Manga']);
        $hold = Staff::create(['name' => 'متوقف', 'email' => 'hold@motogate.com', 'password' => 'secret']);
        $this->requests(2, 'paused');
        [$taken, $kept] = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        DB::table('installment_requests')->where('id', $taken)->update(['staff_id' => $hold->id,
            'checks_report' => json_encode(['aman' => 'محتاج مفردات مرتب', 'staff' => 'كلمت العميل'], JSON_UNESCAPED_UNICODE)]);
        DB::table('installment_requests')->where('id', $kept)->update(['staff_id' => $manga->id]);

        $log = fn ($id, $props) => DB::table('activity_log')->insert(['log_name' => 'default', 'description' => 'updated', 'subject_type' => 'App\\Models\\InstallmentRequest',
            'subject_id' => $id, 'event' => 'updated', 'properties' => json_encode($props), 'created_at' => now(), 'updated_at' => now()]);
        $log($taken, ['attributes' => ['staff_id' => $mariam->id, 'status' => 'new_request']]);
        $log($taken, ['attributes' => ['status' => 'paused'], 'old' => ['status' => 'new_request']]);
        $log($taken, ['attributes' => ['staff_id' => $beso->id], 'old' => ['staff_id' => $mariam->id]]);
        $log($taken, ['attributes' => ['staff_id' => $hold->id], 'old' => ['staff_id' => $beso->id]]);
        $log($kept, ['attributes' => ['staff_id' => $manga->id]]);

        $rows = collect(\App\Domain\Asfoora\AsfooraTools::call('requests_with_history', ['statuses' => ['paused']])['requests'])->keyBy('id');

        $this->assertSame('مريم', $rows[$taken]['uploaded_by']);
        $this->assertSame('مريم ← beso ← متوقف', $rows[$taken]['owners']);
        $this->assertSame('beso', $rows[$taken]['taken_from']);
        $this->assertFalse($rows[$taken]['still_with_employee']);
        $this->assertSame('محتاج مفردات مرتب', $rows[$taken]['aman_reason']);
        $this->assertSame('كلمت العميل', $rows[$taken]['staff_note']);

        $this->assertNull($rows[$kept]['taken_from']);
        $this->assertTrue($rows[$kept]['still_with_employee']);
        $this->assertSame('Manga', $rows[$kept]['current_staff']);
    }

    /** Live 2026-12-01: «فيه طلب من الـ60 اللي مع محمود اتعدل؟» - 50 came back and she guessed from one note */
    public function test_the_history_counts_each_requests_edits_and_shows_all_of_a_small_list(): void
    {
        $mahmoud = $this->staff(['name' => 'Mahmoud']);
        $this->requests(60, 'paused', $mahmoud->id);
        [$edited, $moved] = DB::table('installment_requests')->orderBy('id')->limit(2)->pluck('id')->all();
        $log = fn ($id, $props, $at) => DB::table('activity_log')->insert(['log_name' => 'default', 'description' => 'updated', 'subject_type' => 'App\\Models\\InstallmentRequest',
            'subject_id' => $id, 'event' => 'updated', 'causer_id' => $mahmoud->id, 'properties' => json_encode($props), 'created_at' => $at, 'updated_at' => $at]);
        $log($edited, ['attributes' => ['applicant_phone' => '011'], 'old' => ['applicant_phone' => '010']], '2026-11-30 10:00:00');
        $log($edited, ['attributes' => ['notes' => 'تم التعديل', 'updated_at' => 'x'], 'old' => ['notes' => null]], '2026-11-30 17:56:00');
        DB::table('activity_log')->insert(['log_name' => 'default', 'description' => 'العميل عدّل', 'subject_type' => 'App\\Models\\InstallmentRequest', 'subject_id' => $edited, 'event' => 'updated',
            'properties' => json_encode(['attributes' => ['applicant_job' => 'سواق']]), 'created_at' => '2026-11-29 10:00:00', 'updated_at' => '2026-11-29 10:00:00']);
        // a move or a status change is not an edit
        $log($moved, ['attributes' => ['staff_id' => $mahmoud->id, 'updated_at' => 'x'], 'old' => ['staff_id' => 1]], '2026-11-30 17:22:00');
        $log($moved, ['attributes' => ['status' => 'paused', 'status_updated_at' => 'x'], 'old' => ['status' => 'new_request']], '2026-11-30 17:23:00');

        $out = \App\Domain\Asfoora\AsfooraTools::call('requests_with_history', ['staff' => (string) $mahmoud->id, 'statuses' => ['paused'], 'limit' => 200]);

        $this->assertSame(60, $out['shown']);
        $this->assertSame(1, $out['summary']['edited']);
        $this->assertEquals(['Mahmoud' => 1, 'العميل' => 1], $out['summary']['edited_by']);
        $rows = collect($out['requests'])->keyBy('id');
        $this->assertSame(3, $rows[$edited]['edits']);
        $this->assertSame('Mahmoud×2، العميل×1', $rows[$edited]['edited_by']);
        $this->assertSame('Mahmoud 2026-11-30 05:56 PM', $rows[$edited]['last_edit']);
        $this->assertSame(0, $rows[$moved]['edits']);
        $this->assertNull($rows[$moved]['last_edit']);
    }

    public function test_it_sorts_requests_into_files_of_their_own_with_notes_and_colours(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $this->requests(6, 'rejected', $owner->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        DB::table('installment_requests')->where('id', $ids[5])->update(['request_type' => 'fake']);
        DB::table('installment_requests')->where('id', $ids[0])->update(['status' => 'paused_aman']);

        $fake = new FakeAiProvider();
        $fake->queue(new AiResponse([], [['id' => 'c1', 'name' => 'requests_with_history', 'args' => ['statuses' => ['rejected', 'paused_aman']]]], 'TOOL', [], 'bormaa:test', null, 1));
        $fake->queue(new AiResponse([], [['id' => 'c2', 'name' => 'make_report_files', 'args' => [
            'groups' => [
                ['title' => 'المرفوض الميت', 'ids' => [$ids[1], $ids[2]], 'notes' => [['id' => $ids[1], 'note' => 'سكور وحش']]],
                ['title' => 'ينفع نقاوح فيه', 'ids' => [$ids[0], $ids[3], $ids[4]]],
            ],
            'highlight' => [['column' => 'status', 'value' => 'متوقف امان', 'color' => 'yellow']],
        ]]], 'TOOL', [], 'bormaa:test', null, 1));
        $fake->queue(new AiResponse(['فرزتهم: 2 ميتين و3 ينفع نقاوح فيهم.'], [], 'STOP', [], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);

        $answer = app(AsfooraAgent::class)->answer(AsfooraChat::create(['staff_id' => $owner->id]), 'افرز المرفوض');

        // the test request is never in a report
        $this->assertSame(5, json_decode((string) json_encode($fake->requests()[1]->contents[2]['parts'][0]['result']), true)['total_matching']);
        // the AI got the counts back, not the rows
        $back = json_decode((string) json_encode($fake->requests()[2]->contents[4]['parts'][0]['result']), true);
        $this->assertSame([2, 3], array_column($back['files'], 'count'));
        $this->assertArrayNotHasKey('_tables', $back);

        $tables = $answer->meta['tables'];
        $this->assertSame(['المرفوض الميت', 'ينفع نقاوح فيه'], array_column($tables, 'title'));

        $sheet = function (int $only) use ($answer) {
            $path = AsfooraExcel::write($answer, 'افرز المرفوض', $only);
            $zip = new \ZipArchive();
            $zip->open($path);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml').$zip->getFromName('xl/sharedStrings.xml').$zip->getFromName('xl/styles.xml');
            $zip->close();
            unlink($path);

            return $xml;
        };
        $dead = $sheet(0);
        $this->assertSame(1 + 2, substr_count($dead, '<row '));
        $this->assertStringContainsString('سكور وحش', $dead);
        $this->assertStringContainsString('ليه في المجموعة دي', $dead);
        $alive = $sheet(1);
        $this->assertSame(1 + 3, substr_count($alive, '<row '));
        $this->assertStringContainsString('FEF08A', $alive);
        $this->assertStringContainsString('ينفع نقاوح فيه', AsfooraExcel::filename($answer, 1));
    }

    private function say(FakeAiProvider $fake, array $text, array $calls = []): void
    {
        $fake->queue(new AiResponse($text, $calls, $calls ? 'TOOL' : 'STOP', [], 'bormaa:test', null, 1));
    }

    public function test_a_big_sort_comes_in_batches_into_the_same_files(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $this->requests(4, 'rejected', $owner->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();

        $fake = new FakeAiProvider();
        $this->say($fake, [], [['id' => 'a', 'name' => 'make_report_files', 'args' => ['groups' => [['title' => 'ميت', 'ids' => [$ids[0]]], ['title' => 'ينفع', 'ids' => [$ids[1]]]]]]]);
        $this->say($fake, [], [['id' => 'b', 'name' => 'make_report_files', 'args' => ['groups' => [['title' => 'ميت', 'ids' => [$ids[2]], 'notes' => [['id' => $ids[2], 'note' => 'متعثر']]], ['title' => 'ينفع', 'ids' => [$ids[3]]]]]]]);
        $this->say($fake, ['تمام']);
        $this->app->instance(AiProvider::class, $fake);

        $answer = app(AsfooraAgent::class)->answer(AsfooraChat::create(['staff_id' => $owner->id]), 'افرز');
        $tables = collect($answer->meta['tables'])->keyBy('title');
        $this->assertEqualsCanonicalizing([$ids[0], $ids[2]], array_column($tables['ميت']['rows'], 'id'));
        $this->assertEqualsCanonicalizing([$ids[1], $ids[3]], array_column($tables['ينفع']['rows'], 'id'));
        $this->assertSame(16000, $fake->requests()[0]->maxOutputTokens);
    }

    public function test_she_remembers_what_she_is_told_and_forgets_it_on_request(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $fake = new FakeAiProvider();
        $this->say($fake, [], [['id' => 'r', 'name' => 'remember', 'args' => ['content' => 'السكور الوحش = ميت']]]);
        $this->say($fake, ['حاضر، افتكرت.']);
        $this->say($fake, ['تمام']);
        $this->app->instance(AiProvider::class, $fake);

        app(AsfooraAgent::class)->answer($chat, 'افتكري إن السكور الوحش ميت');
        $memory = \App\Models\AsfooraMemory::sole();
        $this->assertSame('السكور الوحش = ميت', $memory->content);

        app(AsfooraAgent::class)->answer($chat, 'افرز المرفوض');
        $this->assertStringContainsString($memory->id.'. السكور الوحش = ميت', $fake->requests()[2]->system);

        \App\Domain\Asfoora\AsfooraTools::call('forget', ['id' => $memory->id]);
        $this->assertSame(0, \App\Models\AsfooraMemory::count());
        // her notebook is not readable by the free query
        $this->assertArrayHasKey('error', \App\Domain\Asfoora\AsfooraTools::call('run_sql', ['query' => 'select * from asfoora_memories']));
    }

    public function test_follow_ups_become_buttons_and_charts_are_drawn(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $fake = new FakeAiProvider();
        $this->say($fake, ["النهارده 15 طلب.\n\n```chart\n{\"type\":\"bar\",\"title\":\"لكل موظف\",\"labels\":[\"حبيبة\",\"يوسف\"],\"values\":[10,5],\"previous\":[8,6]}\n```\n\n```followups\n[\"نفس التقرير لامبارح\", \"طلبات حبيبة بس\"]\n```"]);
        $this->app->instance(AiProvider::class, $fake);

        $answer = app(AsfooraAgent::class)->answer(AsfooraChat::create(['staff_id' => $owner->id]), 'تقرير النهارده');
        $this->assertSame(['نفس التقرير لامبارح', 'طلبات حبيبة بس'], $answer->meta['followups']);
        $this->assertStringNotContainsString('followups', $answer->content);

        $html = Asfoora::render_answer($answer->content);
        $this->assertStringContainsString('mg-asf-bars', $html);
        $this->assertStringContainsString('width:100%', $html);
        $this->assertStringContainsString('class="prev"', $html);
        $this->assertStringNotContainsString('```', $html);
        // a script in a chart is only text
        $this->assertStringNotContainsString('<script', Asfoora::render_answer("```chart\n{\"labels\":[\"<script>x</script>\"],\"values\":[1]}\n```"));
    }

    public function test_a_period_is_compared_with_the_one_before(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'name' => 'حبيبة']);
        $this->requests(3, 'new', $owner->id);
        DB::table('installment_requests')->limit(1)->update(['created_at' => now()->subDays(7)]);

        $r = \App\Domain\Asfoora\AsfooraTools::call('requests_report', ['from' => now()->subDays(6)->toDateString(), 'to' => now()->toDateString(), 'compare' => true]);
        $this->assertSame(['group' => 'حبيبة', 'count' => 2, 'previous' => 1, 'change' => 1], $r['groups'][0]);
        $this->assertSame(1, $r['previous_total']);
    }

    public function test_the_daily_report_reaches_every_owner(): void
    {
        $a = $this->staff(['is_hitler' => true]);
        $b = $this->staff(['is_hitler' => true]);
        $this->staff();
        // a parking account carries is_hitler but is nobody
        $this->staff(['is_hitler' => true, 'email' => 'hold@motogate.com', 'name' => 'متوقف']);
        $fake = new FakeAiProvider();
        $this->say($fake, ["امبارح اترفع **12 طلب**.\n\nحاجتين تعرفهم: ..."]);
        $this->app->instance(AiProvider::class, $fake);

        $this->artisan('asfoora:daily-report', ['--date' => '2026-11-25'])->assertSuccessful();

        $this->assertStringContainsString('2026-11-25', $fake->requests()[0]->contents[0]['parts'][0]['text']);
        foreach ([$a, $b] as $owner) {
            $chat = AsfooraChat::where('staff_id', $owner->id)->sole();
            $this->assertSame('📅 تقرير يوم 2026-11-25', $chat->title);
            $this->assertStringContainsString('12 طلب', $chat->messages()->where('role', 'assistant')->value('content'));
            $this->assertSame(1, \App\Models\Notification::where('user_id', $owner->id)->count());
        }
        $this->assertSame(2, \App\Models\Notification::count());
    }

    private function amanSheet(array $rows, bool $monthly = false): string
    {
        $path = 'asfoora-files/test-'.uniqid().'.xlsx';
        \Illuminate\Support\Facades\Storage::disk('local')->makeDirectory('asfoora-files');
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile(\Illuminate\Support\Facades\Storage::disk('local')->path($path));
        if ($monthly) {
            // live 2026-11-27: his sheet starts with a dashboard, and each month has a title and totals above the header
            $writer->getCurrentSheet()->setName('Dashboard');
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['لوحة المتابعة']));
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['الشهر', 'الاسم في الشيت', 'إجمالي الطلبات']));
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['11-2026', 'x', 5]));
            $writer->addNewSheetAndMakeItCurrent();
        }
        $writer->getCurrentSheet()->setName('11-2026');
        if ($monthly) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['متابعة طلبات التمويل - نوفمبر']));
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['إجمالي الطلبات', '', 'طلبات Active', '', 'إجمالي مبالغ Active']));
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['=COUNTA(A5:A1004)', '', '=COUNTIF(D5:D1004,"Active")']));
        }
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['اسم العميل ', 'اسم المعرض ', 'رقم الطلب ', 'حاله الطلب ', 'المبلغ ', 'المتبقي ', 'تاريخ الطلب ', 'كومنت ']));
        foreach ($rows as $r) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($r));
        }
        $writer->close();

        return $path;
    }

    public function test_aman_sheet_changes_are_prepared_then_applied_only_on_the_owners_press(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $this->requests(5, 'pending', $owner->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $names = ['أحمد عبد الموجود محمد', 'محمد سعد علي حسن', 'كريم عادل سيد', 'سامي فؤاد', 'وليد جبر'];
        foreach ($ids as $i => $id) {
            DB::table('installment_requests')->where('id', $id)->update(['applicant_name' => $names[$i], 'created_at' => '2026-11-05 10:00:00']);
        }
        DB::table('aman_uploads')->insert(['installment_request_id' => $ids[1], 'staff_id' => $owner->id, 'type' => 'upload', 'status' => 'uploaded', 'aman_ref' => '26116830050', 'created_at' => now(), 'updated_at' => now()]);

        $path = $this->amanSheet([
            ['احمد عبدالموجود محمد', 'موتوجيت', '26116830011', 'active', '57000', '55000', '11/05/2026', ''],          // by name (spelt differently) → Active = استلم المكنة (owner 2026-11-27)
            ['اسم تاني خالص', 'موتو جيت', '26116830050', 'Rejected ', '', '', '11/04/2026', 'حاله ائتمانيه مرفوضه'],    // by Aman's number → rejected
            ['كريم عادل سيد', 'موتوجيت', '26116830099', 'توقيع ', '40000', '40000', '11/06/2026', ''],                   // → موافقة (owner 2026-11-27: توقيع = not taken yet)
            ['سامي فؤاد', 'العدوي', '26116830100', 'Rejected', '', '', '11/06/2026', 'سكور'],                           // another showroom → ignored
            ['وليد جبر', 'موتوجيت', '26116830101', 'Whatever', '', '', '11/06/2026', ''],                               // unknown status → review
            ['حد مش عندنا', 'موتوجيت', '26116839999', 'Rejected', '', '', '11/06/2026', 'x'],                          // not found
        ]);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'غيري حالات موتو جيت', 'meta' => ['file' => ['name' => 'aman.xlsx', 'path' => $path]]]);
        \App\Domain\Asfoora\AsfooraTools::$chatId = $chat->id;

        $r = \App\Domain\Asfoora\AsfooraTools::call('aman_sheet_changes', []);
        $this->assertSame(3, $r['to_change']);
        $this->assertSame(1, $r['other_showrooms']);
        $this->assertSame(1, $r['need_review']);
        $this->assertSame(1, $r['not_found']);
        // nothing changed yet
        $this->assertSame(5, DB::table('installment_requests')->where('status', 'pending')->count());

        $action = \App\Models\AsfooraAction::sole();
        DB::table('installment_requests')->where('id', $ids[2])->update(['status' => 'paused']); // changed meanwhile
        $this->actingAs($owner, 'filament');
        $result = \App\Domain\Asfoora\AmanSheetSync::apply($action, $owner->id);

        $this->assertSame(2, $result['done']);
        $this->assertSame([$ids[2]], $result['skipped']);
        $approved = \App\Models\InstallmentRequest::find($ids[0]);
        $this->assertSame('delivered', $approved->status);
        $this->assertStringContainsString('اتنفّذ عند أمان (Active) بمبلغ 57,000', $approved->checks_report['aman']);
        $this->assertSame($owner->id, $approved->status_updated_by);
        $rejected = \App\Models\InstallmentRequest::find($ids[1]);
        $this->assertSame('rejected', $rejected->status);
        $this->assertStringContainsString('حاله ائتمانيه مرفوضه', $rejected->checks_report['aman']);
        $this->assertSame('paused', \App\Models\InstallmentRequest::find($ids[2])->status);
        $this->assertSame('pending', \App\Models\InstallmentRequest::find($ids[4])->status);
        $this->assertSame('applied', $action->fresh()->status);
        // the customers hear it like from staff
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendWhatsappStatusNotification::class, 2);
    }

    public function test_many_requests_are_sorted_in_batches_by_a_separate_call(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $this->requests(4, 'rejected', $owner->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        // two requests share Aman's words: that reason is sorted once, for both
        foreach (['سكور وحش', 'سكور وحش', 'ناقص مفردات', 'كلام مش واضح'] as $i => $why) {
            DB::table('installment_requests')->where('id', $ids[$i])->update(['checks_report' => json_encode(['aman' => $why], JSON_UNESCAPED_UNICODE)]);
        }
        $fake = new FakeAiProvider();
        // three different reasons (newest first: كلام / ناقص / سكور); the third is left unlabelled and never dropped
        $fake->queue(new AiResponse(["```json\n".json_encode(['items' => [['k' => 2, 'group' => 'ميت', 'note' => 'سكور'], ['k' => 1, 'group' => 'ينفع', 'note' => 'ورق ناقص']]])."\n```"], [], 'STOP', [], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);

        $r = \App\Domain\Asfoora\AsfooraTools::call('sort_requests', ['statuses' => ['rejected'], 'groups' => [['title' => 'ميت', 'rule' => 'سكور'], ['title' => 'ينفع', 'rule' => 'ورق']]]);
        $this->assertSame(4, $r['total']);
        $this->assertCount(1, $fake->requests(), 'one call for three different reasons');
        $this->assertSame(['ميت' => 2, 'ينفع' => 1, 'محتاج مراجعة' => 1], array_column($r['files'], 'count', 'title'));

        // her own review group is used, never a second one
        $fake->queue(new AiResponse([json_encode(['items' => [['k' => 0, 'group' => 'ينفع', 'note' => 'x']]])], [], 'STOP', [], 'bormaa:test', null, 1));
        $again = \App\Domain\Asfoora\AsfooraTools::call('sort_requests', ['statuses' => ['rejected'], 'groups' => [['title' => 'ينفع', 'rule' => 'ورق'], ['title' => 'مرفوض - محتاج مراجعة', 'rule' => 'مش واضح']]]);
        $this->assertSame(['ينفع', 'مرفوض - محتاج مراجعة'], array_column($again['files'], 'title'));
        $this->assertStringContainsString('ورق ناقص', json_encode($r['_tables'], JSON_UNESCAPED_UNICODE));
    }

    public function test_reasons_and_notes_come_once_without_the_systems_own_lines(): void
    {
        $this->assertSame('وظيفة مرفوضه', \App\Domain\Asfoora\AsfooraTools::tidy("وظيفة مرفوضه\nرد أمان: وظيفة مرفوضه"));
        $this->assertSame("رقم طلب أمان: 26116833533\nكلمت العميل", \App\Domain\Asfoora\AsfooraTools::tidy(
            "رقم طلب أمان: 26116833533 — الموظف كتب رقم طلب أمان: 26116833533\nاتقدم من رابط الفورم (طلب تقسيط موتوسيكل)\nالعميل عدّل من تعديل العميل من رابط التقديم (2): صورة البطاقة\nكلمت العميل", true));
    }

    public function test_the_excel_looks_like_his_own_report(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $rows = [['id' => 6196, 'customer' => 'عميل', 'phone' => '01050725028', 'created_at' => '2026-11-22', 'status' => 'متوقف امان']];
        $m = $chat->messages()->create(['role' => 'assistant', 'content' => 'x', 'meta' => ['tables' => [
            ['title' => 'الطلبات المتوقفة', 'columns' => array_keys($rows[0]), 'rows' => $rows, 'highlight' => [['column' => 'status', 'value' => 'متوقف امان', 'color' => 'yellow']]],
        ]]]);
        $path = AsfooraExcel::write($m, 'x');
        $zip = new \ZipArchive();
        $zip->open($path);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $all = $sheet.$zip->getFromName('xl/sharedStrings.xml').$zip->getFromName('xl/styles.xml');
        $zip->close();
        unlink($path);

        $this->assertSame(2, substr_count($sheet, '<row '));            // the header, then the rows - no title band
        $this->assertStringContainsString('0D9488', $all);                // the teal header
        $this->assertStringContainsString('FEF08A', $all);                // the yellow row
        $this->assertStringContainsString('22/11/2026', $all);           // his date format
        $this->assertStringContainsString('01050725028', $all);          // the phone keeps its 0
        $this->assertMatchesRegularExpression('/<col min="2" max="2" width="32"/', $sheet);
    }

    public function test_a_watch_posts_new_requests_every_hour_until_he_stops_it(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $this->actingAs($owner, 'filament');
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        \App\Domain\Asfoora\AsfooraTools::$chatId = $chat->id;

        $started = \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'new_requests']);
        $watch = \App\Models\AsfooraWatch::findOrFail($started['started']);
        $this->assertSame(60, $watch->every_minutes);

        // nothing due yet
        $this->assertSame(0, app(\App\Domain\Asfoora\AsfooraWatcher::class)->runDue());

        // an hour later, nothing new: it still says so
        $this->travel(61)->minutes();
        $this->artisan('asfoora:watches')->assertSuccessful();
        $this->assertStringContainsString('مفيش طلبات جديدة', $chat->messages()->reorder('id', 'desc')->value('content'));
        $this->assertSame(1, \App\Models\Notification::where('user_id', $owner->id)->count());

        // two requests come; the next hour tells them
        $this->travel(5)->minutes();
        $this->requests(2, 'new_request', $owner->id);
        $this->travel(60)->minutes();
        $this->artisan('asfoora:watches')->assertSuccessful();
        $last = $chat->messages()->reorder('id', 'desc')->first();
        $this->assertStringContainsString('2 طلب جديد', $last->content);
        $this->assertCount(2, $last->meta['tables'][0]['rows']);

        // "خلاص وقف"
        \App\Domain\Asfoora\AsfooraTools::call('watch_stop', []);
        $this->travel(61)->minutes();
        $this->artisan('asfoora:watches')->assertSuccessful();
        $this->assertSame(2, \App\Models\Notification::where('user_id', $owner->id)->count());
    }

    /** Owner 2026-11-28: «المفروض كل 15 دقيقة لقيته بيبعت كل دقيقة» - 4 watches ran side by side */
    public function test_changing_a_watch_replaces_it_and_a_watch_run_cannot_start_more(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true, 'notify_whatsapp' => '01012345678']);
        $this->actingAs($owner, 'filament');
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        \App\Domain\Asfoora\AsfooraTools::$chatId = $chat->id;

        $first = \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'question', 'question' => 'حركات محمود', 'every_minutes' => 15]);
        // another one while one runs: nothing starts, she asks him first
        $asked = \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'question', 'question' => 'كل الحركات', 'every_minutes' => 30]);
        $this->assertNull($asked['started']);
        $this->assertSame($first['started'], $asked['running'][0]['id']);
        $this->assertSame(1, \App\Models\AsfooraWatch::where('is_active', true)->count());
        // «خليهم الاتنين»
        $other = \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'question', 'question' => 'كل الحركات', 'every_minutes' => 30, 'keep_others' => true]);
        $this->assertSame($first['started'], $other['still_running'][0]['id']);

        // «خليه كل 20 دقيقة»: the old one stops, one report instead of two
        $changed = \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'question', 'question' => 'حركات محمود', 'every_minutes' => 20, 'replaces' => [$first['started']], 'keep_others' => true]);
        $this->assertCount(1, $changed['replaced']);
        $this->assertSame(2, \App\Models\AsfooraWatch::where('is_active', true)->count());

        // «تقرير يومي كامل الساعة 1 الصبح»: on its own clock, the first one covers the day before
        $before = \App\Models\AsfooraWatch::where('is_active', true)->pluck('id');
        $this->travelTo(now()->setTime(21, 10));
        $daily = \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'question', 'question' => 'تقرير يومي كامل', 'at' => '01:00', 'keep_others' => true]);
        $watch = \App\Models\AsfooraWatch::findOrFail($daily['started']);
        $this->assertSame('01:00', $watch->next_run_at->format('H:i'));
        $this->assertTrue($watch->next_run_at->isTomorrow());
        $this->assertSame(1440, $watch->every_minutes);
        $this->assertStringContainsString('كل يوم الساعة 1:00 ص', $watch->describe());
        $this->assertEquals($watch->next_run_at->copy()->subDay(), $watch->last_checked_at);
        \App\Models\AsfooraWatch::whereKeyNot($watch->id)->update(['is_active' => false]);
        $this->travelTo($watch->next_run_at->copy()->addMinute());
        $this->mock(\App\Domain\Asfoora\AsfooraAgent::class, fn ($m) => $m->shouldReceive('answer')->once()->andReturnUsing(
            fn ($chat, $q) => \App\Models\AsfooraMessage::create(['asfoora_chat_id' => $chat->id, 'role' => 'assistant', 'content' => 'تقرير', 'meta' => []])));
        app(\App\Domain\Asfoora\AsfooraWatcher::class)->runDue();
        $this->assertSame('01:00', $watch->fresh()->next_run_at->format('H:i'));
        \App\Models\AsfooraWatch::whereIn('id', $before)->update(['is_active' => true]);
        \App\Models\AsfooraWatch::whereKey($watch->id)->update(['is_active' => false]);

        // «ابعتهولي على الواتساب» now
        $sent = \App\Domain\Asfoora\AsfooraTools::call('whatsapp_send', ['text' => "**تقرير**\n| رقم | الحالة |\n|---|---|\n| #1 | مرفوض |"]);
        $this->assertSame(['01012345678'], $sent['sent_to']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendOwnerWhatsapp::class, fn ($j) => str_contains($j->text, '*1) رقم: #1*'));

        // a watch's own run (no owner signed in) starts nothing
        auth('filament')->logout();
        $this->assertArrayHasKey('error', \App\Domain\Asfoora\AsfooraTools::call('watch_start', ['kind' => 'new_requests']));
        $this->assertArrayHasKey('error', \App\Domain\Asfoora\AsfooraTools::call('watch_stop', []));
        $this->assertArrayHasKey('error', \App\Domain\Asfoora\AsfooraTools::call('whatsapp_send', ['text' => 'x']));
        $this->assertSame(2, \App\Models\AsfooraWatch::where('is_active', true)->count());
    }

    public function test_owners_hear_every_employee_action_but_uploads_and_the_systems_own(): void
    {
        // only the customer messages are held; the alert itself runs
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\SendWhatsappStatusNotification::class]);
        app(\Illuminate\Bus\Dispatcher::class)->withoutDispatchingAfterResponses();
        $owner = $this->staff(['is_hitler' => true, 'name' => 'akera']);
        $habiba = $this->staff(['name' => 'حبيبة']);
        $yousef = $this->staff(['name' => 'يوسف']);
        Staff::create(['name' => 'متوقف', 'email' => 'hold@motogate.com', 'password' => 'x', 'is_hitler' => true]);
        $brand = DB::table('brands')->insertGetId(['name' => 'b', 'image' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'm', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $alerts = fn () => \App\Models\Notification::where('user_id', $owner->id)->orderBy('id')->pluck('message')->all();

        // inside the panel Filament makes its guard the default one - the log's causer comes from it
        $this->actingAs($habiba, 'filament');
        auth()->shouldUse('filament');
        $request = \App\Models\InstallmentRequest::create(['applicant_name' => 'أحمد علي', 'applicant_phone' => '01000000001', 'installment_type' => 'امان',
            'machine_id' => $machine, 'months' => 24, 'status' => 'new_request', 'staff_id' => $habiba->id]);
        $this->assertSame([], $alerts(), 'uploading a request is not an alert');

        $request->update(['staff_id' => $yousef->id]);
        $request->update(['status' => 'paused', 'checks_report' => ['staff' => 'ناقص مفردات']]);
        $request->update(['applicant_phone' => '01000000002']);
        $request->update(['deposit' => 5000]); // the same burst of edits
        $got = $alerts();
        $this->assertSame("حبيبة نقل طلب #{$request->id} (أحمد علي) من حبيبة لـ يوسف", $got[0]);
        $this->assertSame("حبيبة غيّر حالة طلب #{$request->id} (أحمد علي) من طلب جديد لـ متوقف — ناقص مفردات", $got[1]);
        // the two edits right after each other are one alert
        $this->assertCount(3, $got);
        $this->assertStringContainsString("حبيبة عدّل في طلب #{$request->id} (أحمد علي): ", $got[2]);
        $this->assertStringContainsString('التليفون', $got[2]);
        // never to the parking accounts, never to the one who did it
        $this->assertSame(3, \App\Models\Notification::count());

        // the system's own move (no one logged in) says nothing
        auth('filament')->logout();
        $request->update(['staff_id' => $habiba->id]);
        $this->assertCount(3, $alerts());

        // the owner's own action is not sent to himself
        $this->actingAs($owner, 'filament');
        auth()->shouldUse('filament');
        $request->update(['status' => 'approved']);
        $this->assertCount(3, $alerts());
    }

    /** Owner 2026-11-26: he says «محمود», the system has «hefny» with mahmoud@gmail.com. */
    public function test_an_employee_is_found_by_login_email_or_number_and_is_in_her_staff_list(): void
    {
        $hefny = $this->staff(['name' => 'hefny', 'email' => 'mahmoud@gmail.com']);
        $this->requests(3, 'paused', $hefny->id);
        $this->requests(2, 'paused');

        $byEmail = \App\Domain\Asfoora\AsfooraTools::call('list_requests', ['staff' => 'mahmoud']);
        $this->assertSame(3, $byEmail['total_matching'] ?? null, json_encode(array_diff_key($byEmail, ['rows' => 1, 'requests' => 1])));
        $this->assertSame(3, \App\Domain\Asfoora\AsfooraTools::call('list_requests', ['staff' => '#'.$hefny->id])['total_matching'] ?? null);
        $this->assertStringContainsString("#{$hefny->id}: hefny - mahmoud@gmail.com", \App\Domain\Asfoora\AsfooraAgent::staffDirectory());
    }

    /** Live 2026-11-29: «محمود اتحوّله كام؟» - 10, then 30, when 25 had reached him; a move undone is not his. */
    public function test_transfers_are_counted_per_receiver_without_the_ones_moved_back(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true, 'name' => 'El Hawi']);
        $parked = $this->staff(['name' => 'متوقف', 'is_admin' => false, 'is_super_admin' => false]);
        $to = $this->staff(['name' => 'Mahmoud', 'is_admin' => false, 'is_super_admin' => false]);
        $this->requests(5, 'paused', $parked->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $tools = \App\Domain\Asfoora\AsfooraTools::class;
        $this->actingAs($owner, 'filament');

        $tools::call('transfer_requests', ['ids' => [$ids[0], $ids[1]], 'to_staff' => $to->id]);
        $tools::call('transfer_requests', ['ids' => [$ids[1]], 'to_staff' => $parked->id]); // a mistake, moved back
        $tools::call('transfer_requests', ['ids' => [$ids[2], $ids[3]], 'to_staff' => $to->id]);

        $r = $tools::call('system_actions', ['to_staff' => (string) $to->id]);
        $got = $r['received_by_staff'][0] ?? [];
        $this->assertSame(4, $got['طلبات مختلفة اتحوّلتله'] ?? null, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame([$ids[1]], $got['أرقام اللي اتنقلت منه تاني']);
        $this->assertSame(3, $got['لسه معاه دلوقتي']);
        $this->assertSame('El Hawi', $r['transfer_batches'][0]['اللي حوّل']);
        $this->assertSame('تحويل من متوقف لـ Mahmoud', $r['rows'][0]['التفاصيل']);

        $all = $tools::call('system_actions', []);
        $this->assertSame(5, $all['by_kind']['تحويل'] ?? null);
        $this->assertStringContainsString('تحويل من Mahmoud لـ متوقف', json_encode($all['rows'], JSON_UNESCAPED_UNICODE));
    }

    /** Live 2026-12-02/04: «3999 الرقم غلط / 3885 مغلق» got one joined reason on all; each request keeps its own now. */
    public function test_each_request_gets_its_own_status_and_reason(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true, 'name' => 'El Hawi']);
        $this->requests(3, 'pending');
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $tools = \App\Domain\Asfoora\AsfooraTools::class;
        $this->actingAs($owner, 'filament');

        $this->assertArrayHasKey('error', $tools::call('change_status', ['ids' => $ids, 'status' => 'canceled', 'reason' => 'الرقم غلط؛ الهاتف مغلق']));
        $this->assertSame(3, DB::table('installment_requests')->where('status', 'pending')->count());

        // owner 2026-12-11: a reject / cancel waits for his yes or no on the customers' message
        $asked = $tools::call('change_status', ['items' => [['id' => $ids[0], 'status' => 'canceled', 'reason' => 'الرقم غلط']]]);
        $this->assertStringContainsString('أبعت للعملا رسالة الرفض/الإلغاء ولا لأ', $asked['error'] ?? '');
        $this->assertSame(3, DB::table('installment_requests')->where('status', 'pending')->count());

        $r = $tools::call('change_status', ['notify_customers' => true, 'items' => [
            ['id' => $ids[0], 'status' => 'canceled', 'reason' => 'الرقم غلط'],
            ['id' => $ids[1], 'status' => 'canceled', 'reason' => 'الهاتف مغلق'],
            ['id' => $ids[2], 'status' => 'rejected', 'reason' => 'حالة ائتمانية'],
        ]]);
        $this->assertSame(3, $r['changed'] ?? null, json_encode($r, JSON_UNESCAPED_UNICODE));
        $got = \App\Models\InstallmentRequest::whereIn('id', $ids)->orderBy('id')->get();
        $this->assertSame(['canceled', 'canceled', 'rejected'], $got->pluck('status')->all());
        $this->assertSame(['الرقم غلط', 'الهاتف مغلق', 'حالة ائتمانية'], $got->map(fn ($x) => $x->checks_report['staff'] ?? null)->all());

        // a reason fixed on a request already in that status: noted, the customer is not messaged again
        $again = $tools::call('change_status', ['ids' => [$ids[2]], 'status' => 'rejected', 'reason' => 'رفض ائتماني', 'notify_customers' => true]);
        $this->assertSame(0, $again['customers_messaged']);
        $this->assertSame([$ids[2]], $again['note_only']);
    }

    /** Live 2026-12-04: «20 لحبيبه» then «20 كمان لسما» went to Habiba twice, and a window from Nov 1 lost both. */
    public function test_a_transfer_goes_to_the_name_given_and_is_found_in_a_long_window(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true, 'name' => 'El Hawi']);
        $parked = $this->staff(['name' => 'متوقف', 'is_admin' => false, 'is_super_admin' => false]);
        $habiba = $this->staff(['name' => 'Habiba', 'is_admin' => false, 'is_super_admin' => false]);
        $sama = $this->staff(['name' => 'sama', 'is_admin' => false, 'is_super_admin' => false]);
        $this->requests(4, 'paused', $parked->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $tools = \App\Domain\Asfoora\AsfooraTools::class;
        $this->actingAs($owner, 'filament');

        // 5000+ older log rows in the window ahead of the transfers
        $old = now()->subDays(20);
        foreach (array_chunk(range(1, 5100), 1000) as $chunk) {
            DB::table('activity_log')->insert(array_map(fn () => ['log_name' => 'default', 'description' => 'updated', 'event' => 'updated',
                'subject_type' => \App\Models\InstallmentRequest::class, 'subject_id' => $ids[0], 'properties' => '{"attributes":{"notes":"x"},"old":{"notes":""}}',
                'created_at' => $old, 'updated_at' => $old], $chunk));
        }

        $this->assertSame('Habiba', $tools::call('transfer_requests', ['ids' => [$ids[0], $ids[1]], 'to_staff' => 'Habiba'])['to'] ?? null);
        $this->assertSame('sama', $tools::call('transfer_requests', ['ids' => [$ids[2], $ids[3]], 'to_staff' => 'لsama'])['to'] ?? null);
        $this->assertArrayHasKey('error', $tools::call('transfer_requests', ['ids' => [$ids[0]], 'to_staff' => 'nobody']));
        $this->assertSame(2, DB::table('installment_requests')->where('staff_id', $sama->id)->count());

        $r = $tools::call('system_actions', ['from' => now()->subMonth()->toDateString(), 'kind' => 'transfer', 'to_staff' => 'sama']);
        $this->assertSame(2, $r['received_by_staff'][0]['لسه معاه دلوقتي'] ?? null, json_encode(array_diff_key($r, ['rows' => 1]), JSON_UNESCAPED_UNICODE));
        $this->assertNull($r['cut']);
    }

    /** Live 2026-11-29: she took El Hawi, the one asking, for somebody else. */
    public function test_she_knows_who_is_asking(): void
    {
        $owner = $this->staff(['is_hitler' => true, 'name' => 'El Hawi']);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $fake = new FakeAiProvider;
        $this->app->instance(AiProvider::class, $fake);
        $this->say($fake, ['تمام']);
        app(AsfooraAgent::class)->answer($chat, 'مين أنا؟');
        $this->assertStringContainsString("اللي بيكلمك دلوقتي: El Hawi (موظف #{$owner->id}", $fake->lastRequest()?->system ?? '');
    }

    /** Owner 2026-11-27: «غيّر / حوّل / نزّل خصم» - she does it at once, as him, and never from a watch. */
    public function test_her_actions_change_statuses_move_requests_and_add_deductions_as_the_owner(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true, 'name' => 'المالك']);
        $from = $this->staff(['name' => 'beso', 'is_admin' => false, 'is_super_admin' => false]);
        $to = $this->staff(['name' => 'Mahmoud', 'is_admin' => false, 'is_super_admin' => false, 'monthly_salary' => 6000]);
        $this->requests(3, 'pending', $from->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $tools = \App\Domain\Asfoora\AsfooraTools::class;

        // no owner signed in (a background watch): refused, nothing changes
        $this->assertArrayHasKey('error', $tools::call('change_status', ['ids' => $ids, 'status' => 'approved']));
        $this->assertSame(3, DB::table('installment_requests')->where('status', 'pending')->count());

        $this->actingAs($owner, 'filament');

        $r = $tools::call('change_status', ['ids' => [$ids[0], $ids[1], 999999], 'status' => 'approved', 'reason' => 'ليمت 40000', 'reason_from' => 'aman']);
        $this->assertSame(2, $r['changed'] ?? null, json_encode($r, JSON_UNESCAPED_UNICODE));
        // no WhatsApp chat on these requests: their status moved, but no message can reach them (live 2026-12-06)
        $this->assertSame(0, $r['customers_messaged']);
        $this->assertSame([$ids[0], $ids[1]], $r['no_whatsapp_chat']);
        $this->assertSame([999999], $r['not_found']);
        $first = \App\Models\InstallmentRequest::find($ids[0]);
        $this->assertSame('approved', $first->status);
        $this->assertSame('ليمت 40000', $first->checks_report['aman'] ?? null);
        $this->assertSame($owner->id, (int) $first->status_updated_by);

        $m = $tools::call('transfer_requests', ['ids' => $ids, 'to_staff' => $to->id]);
        $this->assertSame(3, $m['moved']);
        $this->assertSame(['beso' => 3], $m['moved_from']);
        $this->assertSame(3, DB::table('installment_requests')->where('staff_id', $to->id)->count());

        $d = $tools::call('add_deduction', ['staff' => $to->id, 'amount' => 300, 'reason' => 'تأخير']);
        $this->assertSame(300.0, $d['amount']);
        $this->assertSame(1.5, $d['days']);
        $this->assertDatabaseHas('employee_deductions', ['staff_id' => $to->id, 'reason' => 'تأخير', 'created_by' => $owner->id]);
        $this->assertArrayHasKey('error', $tools::call('add_deduction', ['staff' => $from->id, 'amount' => 100, 'reason' => 'x'])); // no salary
    }

    public function test_aman_sheet_with_apply_changes_the_statuses_at_once(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $this->actingAs($owner, 'filament');
        $this->requests(1, 'pending', $owner->id);
        $id = DB::table('installment_requests')->value('id');
        DB::table('installment_requests')->where('id', $id)->update(['applicant_name' => 'كريم عادل سيد', 'created_at' => '2026-11-05 10:00:00']);
        $path = $this->amanSheet([['كريم عادل سيد', 'موتوجيت', '26116830099', 'Rejected', '', '', '11/06/2026', 'سكور']]);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'حدّث الحالات', 'meta' => ['file' => ['name' => 'aman.xlsx', 'path' => $path]]]);
        \App\Domain\Asfoora\AsfooraTools::$chatId = $chat->id;

        $r = \App\Domain\Asfoora\AsfooraTools::call('aman_sheet_changes', ['apply' => true]);
        $this->assertSame(1, $r['applied']['changed'] ?? null, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame('rejected', DB::table('installment_requests')->where('id', $id)->value('status'));
    }

    public function test_his_monthly_sheet_with_titles_above_the_header_and_his_aman_statuses_is_read(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->staff(['is_hitler' => true]);
        $this->actingAs($owner, 'filament');
        $this->requests(6, 'new_request', $owner->id);
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $names = ['كريم عادل سيد', 'سامي فؤاد علي', 'وليد جبر حسن', 'هاني صبري محمود', 'رامي عادل فهمي', 'ماجد سمير نبيل'];
        DB::table('installment_requests')->where('id', $ids[5])->update(['status' => 'rejected']);
        foreach ($ids as $i => $id) {
            DB::table('installment_requests')->where('id', $id)->update(['applicant_name' => $names[$i], 'created_at' => '2026-11-05 10:00:00']);
        }
        $path = $this->amanSheet([
            ['كريم عادل سيد', 'موتوجيت', '26116830001', 'استعلام عمل', '', '', '11/06/2026', ''],
            ['سامي فؤاد علي', 'موتوجيت', '26116830002', 'Income proof / بيان دخل حديث و مختوم', '', '', '11/06/2026', ''],
            ['وليد جبر حسن', 'موتوجيت', '26116830003', 'استعلام منزل', '', '', '11/06/2026', ''],
            ['هاني صبري محمود', 'موتوجيت', '26116830004', 'مرحل للشهر التالي', '', '', '11/06/2026', ''],
            ['رامي عادل فهمي', 'موتوجيت', '26116830005', '', '', '', '11/06/2026', ''],   // only Aman's number = went in to Aman (owner 2026-11-27)
            ['ماجد سمير نبيل', 'موتوجيت', '26116830006', '', '', '', '11/06/2026', ''],   // ... but a decision already taken stays
        ], monthly: true);
        $chat = AsfooraChat::create(['staff_id' => $owner->id]);
        $chat->messages()->create(['role' => 'user', 'content' => 'حدّث الحالات', 'meta' => ['file' => ['name' => 'v12.xlsx', 'path' => $path]]]);
        \App\Domain\Asfoora\AsfooraTools::$chatId = $chat->id;

        $r = \App\Domain\Asfoora\AsfooraTools::call('aman_sheet_changes', ['apply' => true]);
        $this->assertSame(6, $r['rows_read'] ?? null, json_encode($r, JSON_UNESCAPED_UNICODE)); // the dashboard is not read as requests
        $this->assertSame(4, $r['applied']['changed'] ?? null, json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['work_check', 'paused_aman', 'pending', 'new_request', 'pending', 'rejected'], DB::table('installment_requests')->orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString('الطلب دخل أمان', json_encode(\App\Models\InstallmentRequest::find($ids[4])->checks_report, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('بيان دخل', json_encode(\App\Models\InstallmentRequest::find($ids[1])->checks_report, JSON_UNESCAPED_UNICODE));
        // owner 2026-11-27: «متوقف امان» tells the customer what Aman wants
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SendWhatsappStatusNotification::class, fn ($j) => $j->installmentRequestId === $ids[1] && $j->status === 'paused_aman');
        $text = app(\App\Domain\Applications\StaffDecisionService::class)->message(\App\Models\InstallmentRequest::find($ids[1]), 'paused_aman', 'بيان دخل حديث و مختوم');
        $this->assertStringContainsString('واقف عند جهة التمويل على: بيان دخل حديث و مختوم', $text);
    }

    public function test_staff_without_is_hitler_is_refused(): void
    {
        $this->actingAs($this->staff(), 'filament');
        $this->get(Asfoora::getUrl())->assertForbidden();
        $this->assertStringNotContainsString('عصفورة', $this->get('/admin')->getContent());
    }

    public function test_is_hitler_opens_it(): void
    {
        $this->actingAs($this->staff(['is_hitler' => true]), 'filament');
        $this->get(Asfoora::getUrl())->assertOk()->assertSee('عصفورة');
    }

    /** Live 2026-12-01: «مين عدّل في الخزنة» named Manga and El Hawi and missed Walaa's 5 letter edits */
    /** Live 2026-12-01: «شادي رفع كام من الإكستنشن» - she counted requests he created (0); he had put 3 on Aman */
    public function test_extension_uploads_counts_what_each_employee_put_on_aman(): void
    {
        $shady = $this->staff(['name' => 'Shady-Aman']);
        $walid = $this->staff(['name' => 'Ahmed Walead']);
        $this->requests(5, 'new_request');
        $ids = DB::table('installment_requests')->orderBy('id')->pluck('id')->all();
        $up = fn ($i, $staff, $status, $at = null) => DB::table('aman_uploads')->insert(['installment_request_id' => $ids[$i], 'staff_id' => $staff, 'status' => $status,
            'aman_ref' => $status === 'uploaded' ? 'A'.$i : null, 'created_at' => $at ?? now(), 'updated_at' => now()]);
        $up(0, $shady->id, 'uploaded');
        $up(1, $shady->id, 'uploaded');
        $up(2, $shady->id, 'held');
        $up(3, $walid->id, 'rejected_before');
        $up(4, $shady->id, 'uploaded', now()->subDay()); // yesterday

        $out = \App\Domain\Asfoora\AsfooraTools::call('extension_uploads', []);

        $this->assertSame(4, $out['total']);
        $this->assertSame(['اترفع على أمان' => 2, 'اتوقف (الطلب بقى متوقف)' => 1], $out['by_staff']['Shady-Aman']);
        $this->assertSame(['مرفوض قبل كده على أمان' => 1], $out['by_staff']['Ahmed Walead']);
        $this->assertSame('A0', $out['rows'][0]['aman_ref']);

        // the statuses they changed - with the extension or by hand
        $log = fn ($i, $who, $old, $new) => DB::table('activity_log')->insert(['log_name' => 'default', 'description' => 'updated', 'subject_type' => \App\Models\InstallmentRequest::class,
            'subject_id' => $ids[$i], 'event' => 'updated', 'causer_id' => $who, 'properties' => json_encode(['attributes' => ['status' => $new], 'old' => ['status' => $old]]), 'created_at' => now(), 'updated_at' => now()]);
        $log(0, $shady->id, 'new_request', 'pending');
        $log(2, $shady->id, 'new_request', 'paused');
        $log(3, $walid->id, 'new_request', 'rejected');
        $log(1, $this->staff(['name' => 'Other'])->id, 'new_request', 'pending'); // not one of them
        $out = \App\Domain\Asfoora\AsfooraTools::call('extension_uploads', []);
        $this->assertSame(2, $out['status_changes']['Shady-Aman']['requests']);
        $this->assertSame(1, $out['status_changes']['Ahmed Walead']['requests']);
        $this->assertArrayNotHasKey('Other', $out['status_changes']);
        $this->assertSame(1, \App\Domain\Asfoora\AsfooraTools::call('extension_uploads', ['staff' => 'Ahmed'])['status_changes']['Ahmed Walead']['requests']);

        $only = \App\Domain\Asfoora\AsfooraTools::call('extension_uploads', ['staff' => 'Shady', 'status' => 'uploaded', 'from' => now()->subDay()->toDateString()]);
        $this->assertSame(3, $only['total']);
    }

    public function test_showroom_actions_reads_every_part_of_the_showroom_at_once(): void
    {
        $walaa = $this->staff(['name' => 'Walaa']);
        $manga = $this->staff(['name' => 'Manga']);
        $owner = $this->staff(['name' => 'El Hawi', 'is_hitler' => true]);
        $log = fn ($type, $id, $by, $event, $props, $at) => DB::table('activity_log')->insert(['log_name' => 'default', 'description' => $event, 'subject_type' => $type, 'subject_id' => $id,
            'causer_type' => Staff::class, 'causer_id' => $by, 'event' => $event, 'properties' => json_encode($props), 'created_at' => $at, 'updated_at' => $at]);
        foreach ([245, 234, 250, 250, 250] as $i => $letter) {
            $log(\App\Models\Letter::class, $letter, $walaa->id, 'updated', ['attributes' => ['paid' => 2000 + $i], 'old' => ['paid' => 1000]], '2026-11-30 15:0'.$i.':00');
        }
        $log(\App\Models\InventoryItem::class, 184, $manga->id, 'updated', ['attributes' => ['customer_name' => 'محمد'], 'old' => ['customer_name' => null]], '2026-11-30 20:47:00');
        $log(\App\Models\TreasuryExpense::class, 602, $owner->id, 'created', ['attributes' => ['total_amount' => 500]], '2026-11-30 02:42:00');
        $log(\App\Models\InstallmentRequest::class, 1, $walaa->id, 'updated', ['attributes' => ['status' => 'new'], 'old' => ['status' => 'paused']], '2026-11-30 10:00:00');

        $r = \App\Domain\Asfoora\AsfooraTools::call('showroom_actions', ['from' => '2026-11-30', 'to' => '2026-11-30']);

        $this->assertSame(7, $r['total']);
        $per = collect($r['per_employee'])->keyBy('الموظف');
        $this->assertSame(['الجوابات' => 5], $per['Walaa']['حسب القسم']);
        $this->assertSame(['المخزون' => 1], $per['Manga']['حسب القسم']);
        $this->assertSame(['الخزنة (المصروفات)' => 1], $per['El Hawi']['حسب القسم']);
        $this->assertStringContainsString('المدفوع: 1000 ← 2000', $r['rows'][1]['اللي اتغير']);
        $this->assertSame(1, \App\Domain\Asfoora\AsfooraTools::call('showroom_actions', ['from' => '2026-11-30', 'to' => '2026-11-30', 'section' => 'treasury'])['total']);
    }

    /** Owner 2026-12-01: «الغي الخصم» - she said she could not */
    public function test_she_cancels_a_deduction_and_asks_when_several_match(): void
    {
        $owner = $this->staff(['is_hitler' => true]);
        $manga = $this->staff(['name' => 'Manga', 'is_admin' => false, 'is_super_admin' => false, 'monthly_salary' => 6000]);
        $this->actingAs($owner, 'filament');
        $tools = \App\Domain\Asfoora\AsfooraTools::class;
        $first = $tools::call('add_deduction', ['staff' => $manga->id, 'days' => 1, 'reason' => 'خصم يوم']);

        $this->assertSame($first['deduction_id'], $tools::call('cancel_deduction', ['staff' => $manga->id])['cancelled']['deduction_id']);
        $this->assertSame(0, \App\Models\EmployeeDeduction::count());

        $tools::call('add_deduction', ['staff' => $manga->id, 'days' => 1, 'reason' => 'أ']);
        $tools::call('add_deduction', ['staff' => $manga->id, 'days' => 2, 'reason' => 'ب']);
        $r = $tools::call('cancel_deduction', ['staff' => $manga->id]);
        $this->assertNull($r['cancelled']);
        $this->assertCount(2, $r['matches']);
        $this->assertSame(2, \App\Models\EmployeeDeduction::count());
        $tools::call('cancel_deduction', ['deduction_id' => $r['matches'][0]['deduction_id']]);
        $this->assertSame(1, \App\Models\EmployeeDeduction::count());

        // only an owner, never a watch
        auth('filament')->logout();
        $this->assertArrayHasKey('error', $tools::call('cancel_deduction', ['staff' => $manga->id]));
        $this->assertSame(1, \App\Models\EmployeeDeduction::count());
    }

    /** Live 2026-12-01: a photo of an Aman sheet went only to the request reader - she said she could not see it */
    public function test_she_sees_the_photos_he_sends(): void
    {
        \Illuminate\Support\Facades\Storage::fake(\App\Domain\Asfoora\RequestDraft::DISK);
        \Illuminate\Support\Facades\Storage::disk(\App\Domain\Asfoora\RequestDraft::DISK)->put('asfoora-uploads/1/sheet.jpg', 'jpegbytes');
        $owner = $this->staff(['is_hitler' => true]);
        $media = \App\Models\MessageMedia::create(['message_id' => null, 'media_type' => 'image', 'mime' => 'image/jpeg', 'disk' => \App\Domain\Asfoora\RequestDraft::DISK,
            'path' => 'asfoora-uploads/1/sheet.jpg', 'size' => 9, 'sha256' => hash('sha256', 'jpegbytes'), 'original_filename' => 'sheet.jpg', 'analysis' => ['source' => 'asfoora', 'staff_id' => $owner->id]]);
        $fake = (new FakeAiProvider())->queue(new AiResponse(['شايفة 8 عملاء حالتهم توقيع'], [], 'STOP', ['total_tokens' => 1], 'bormaa:test', null, 1));
        $this->app->instance(AiProvider::class, $fake);
        $this->actingAs($owner, 'filament');

        app(AsfooraAgent::class)->run(app(AsfooraAgent::class)->start(AsfooraChat::create(['staff_id' => $owner->id]), 'غيّر حالات دول',
            ['images' => [['media_id' => $media->id, 'name' => 'sheet.jpg', 'url' => '/x', 'pdf' => false]]])->id);

        $parts = collect($fake->lastRequest()->contents)->last()['parts'];
        $this->assertSame(['inline_media', 'image/jpeg', base64_encode('jpegbytes')], [$parts[0]['type'], $parts[0]['mime'], $parts[0]['base64']]);
        $this->assertStringContainsString('اقريها بنفسك', $parts[1]['text']);
    }

    /** Live 2026-12-01: an Aman sheet photo of 8 names - she found 4 by searching letter by letter */
    public function test_find_customers_matches_names_across_spelling_and_misreads(): void
    {
        $brand = DB::table('brands')->insertGetId(['name' => 'بجاج', 'image' => 'x.png', 'created_at' => now(), 'updated_at' => now()]);
        $machine = DB::table('machines')->insertGetId(['name' => 'بوكسر', 'brand_id' => $brand, 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        foreach (['ناديه ابراهيم سعد امين', 'محمد عبد الستار احمد شيبه', 'معتز فاروق رمضان ابراهيم ', 'وجدي وائل وجدي عبدالحميد ', 'محمد سعيد محمد طاها',
            'احمد محروس امام سيد', 'محمد سعيد السيد ابراهيم', 'نادية محمود لطفي محمود'] as $name) {
            $ids[$name] = DB::table('installment_requests')->insertGetId(['applicant_name' => $name, 'applicant_phone' => '0100000'.rand(1000, 9999), 'installment_type' => 'امان',
                'machine_id' => $machine, 'months' => 24, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }

        $r = collect(\App\Domain\Asfoora\AsfooraTools::call('find_customers', ['names' => ['نادية إبراهيم سعد أمين', 'محمد عبدالستار احمد شبيه', 'معاذ فاروق رمضان ابراهيم',
            'وجدي وائل وجدي عبد الحميد', 'محمد سعيد محمد طاها', 'محروس امام ابو سريع', 'كريم مش موجود خالص']])['results'])->keyBy('asked');

        $this->assertSame($ids['ناديه ابراهيم سعد امين'], $r['نادية إبراهيم سعد أمين']['match']['id']);
        $this->assertSame($ids['محمد عبد الستار احمد شيبه'], $r['محمد عبدالستار احمد شبيه']['match']['id']);
        $this->assertSame($ids['معتز فاروق رمضان ابراهيم '], $r['معاذ فاروق رمضان ابراهيم']['match']['id']);
        $this->assertSame($ids['وجدي وائل وجدي عبدالحميد '], $r['وجدي وائل وجدي عبد الحميد']['match']['id']);
        $this->assertSame($ids['محمد سعيد محمد طاها'], $r['محمد سعيد محمد طاها']['match']['id']);
        $this->assertNull($r['محروس امام ابو سريع']['match']); // a different man shares two words: asked, not changed
        $this->assertSame('not in the system', $r['كريم مش موجود خالص']['verdict']);
    }
}
