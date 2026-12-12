<?php

namespace Tests\Feature;

use App\Agent\Providers\AiRequest;
use App\Agent\Providers\OpenAiProvider;
use App\Domain\Asfoora\AsfooraAgent;
use App\Domain\Asfoora\AsfooraTools;
use App\Models\GeminiApiKey;
use App\Models\InstallmentRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 2026-12-12: «راجعلي ع كل الاخطاء اللي ف عصفوره … وحل كل المشاكل». */
class AsfooraFixes20261212Test extends TestCase
{
    use RefreshDatabase;

    private function rejected(array $checks): int
    {
        $brand = \App\Models\Brand::firstOrCreate(['name' => 'هوجان'], ['image' => 'x.png']);
        $machine = \App\Models\Machine::firstOrCreate(['name' => 'Z250'], ['brand_id' => $brand->id, 'cash_price' => 1, 'installment_price' => 1, 'is_active' => true]);
        $id = DB::table('installment_requests')->insertGetId([
            'machine_id' => $machine->id, 'machine_installment_price' => 1, 'deposit' => 0, 'installment_type' => 'امان', 'months' => 12, 'applicant_national_id' => '29901011234567',
            'status' => 'rejected', 'applicant_name' => 'x', 'applicant_phone' => '01000000000',
            'checks_report' => json_encode($checks), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_a_reason_is_found_inside_the_escaped_json_whatever_the_wording(): void
    {
        $aman = $this->rejected(['aman' => 'أمان قال: عفواً العميل لدية طلب مرفوض من قبل لذلك لا يمكن عمل طلب تقسيط']);
        $staff = $this->rejected(['staff' => 'العميل عنده طلب مرفوض قبل كده عند أمان']);
        $other = $this->rejected(['aman' => 'وظيفه مرفوضه']);
        // (production's MariaDB keeps it as \\u escapes; checked there against the live rows)

        $ids = fn (string $reason) => AsfooraTools::reasonFilter(DB::table('installment_requests as r'), $reason)->pluck('r.id')->sort()->values()->all();

        $this->assertSame([$aman, $staff], $ids('طلب مرفوض قبل'));
        $this->assertSame([$aman, $staff], $ids('العميل ليه طلب مرفوض قبل كده'));
        $this->assertSame([$aman], $ids('لديه طلب مرفوض'));            // ة/ه alike
        $this->assertSame([$aman, $staff, $other], $ids('مرفوض من قبل|وظيفة مرفوضة'));
    }

    public function test_every_sort_keeps_its_groups_and_the_leftovers_go_last(): void
    {
        $nov = [['title' => 'نوفمبر - مرفوض قبل كده', 'rows' => [1]], ['title' => 'باقي المرفوض', 'rows' => [2]]];
        $dec = [['title' => 'ديسمبر - مرفوض قبل كده', 'rows' => [3]], ['title' => 'محتاج مراجعة', 'rows' => [4]], ['title' => 'باقي المرفوض', 'rows' => [5]]];

        $titles = array_column(AsfooraAgent::keepGroups($nov, $dec), 'title');

        $this->assertSame(['نوفمبر - مرفوض قبل كده', 'ديسمبر - مرفوض قبل كده', 'محتاج مراجعة', 'باقي المرفوض'], $titles);
        $this->assertSame([5], AsfooraAgent::keepGroups($nov, $dec)[3]['rows']);
    }

    public function test_a_promise_is_not_an_answer(): void
    {
        $this->assertTrue(AsfooraAgent::onlyPromises('قصدك توزيع الطلبات المرفوضة على الموظفين، صح؟ هراجعها لكل موظف على فترة من 1 نوفمبر لحد 12 ديسمبر عشان ما نكررّش الرقم الغلط.'));
        $this->assertFalse(AsfooraAgent::onlyPromises('Walaa: 28، مريم: 16. هراجع الباقي لو حبيت.'));
        $this->assertFalse(AsfooraAgent::onlyPromises('طلب #7502 حالته مرفوض.'));
    }

    public function test_a_refused_reasoning_level_is_retried_without_it(): void
    {
        config(['gemini.providers.bormaa.base_url' => 'https://bormaa.test/v1']);
        $key = GeminiApiKey::create(['name' => 'b', 'provider' => 'bormaa', 'api_key' => 'k', 'is_active' => true]);
        $key->models()->create(['provider' => 'bormaa', 'display_name' => 'Sol', 'model_code' => 'bormaa:gpt-5.6-sol', 'category' => 'GPT',
            'rpm_limit' => 100, 'rpd_limit' => 10000, 'tps_limit' => 1000000, 'requests_today' => 0, 'requests_this_minute' => 0, 'tokens_this_second' => 0, 'is_active' => true]);
        $bodies = [];
        Http::fake(function ($request) use (&$bodies) {
            $bodies[] = $request->data();

            return isset($request->data()['reasoning_effort'])
                ? Http::response(['error' => ['message' => 'No eligible source supports this reasoning effort', 'type' => 'unsupported_reasoning_effort']], 400)
                : Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'أهلا']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
        });

        $response = app(OpenAiProvider::class)->chatWith(new AiRequest(contents: [['role' => 'user', 'parts' => [['type' => 'text', 'text' => 'hi']]]], toolMode: 'none'), 'bormaa:gpt-5.6-sol', provider: 'bormaa');

        $this->assertSame('أهلا', implode('', $response->textParts));
        $this->assertCount(2, $bodies);
        $this->assertArrayNotHasKey('reasoning_effort', $bodies[1]);
    }

    public function test_voice_notes_have_gemini_models_behind_the_first(): void
    {
        config(['agent.voice_model' => 'gemini-3.1-flash-lite', 'agent.voice_fallback_models' => 'gemini-3.5-flash-lite,gemini-3.5-flash', 'agent.fallback_models' => 'bormaa:gpt-5.6-sol']);
        $tried = [];
        $gemini = \Mockery::mock(\App\Agent\Providers\GeminiProvider::class);
        $gemini->shouldReceive('chatWith')->andReturnUsing(function ($request, $model) use (&$tried) {
            $tried[] = $model;
            if (count($tried) < 3) {
                throw new \App\Agent\Providers\AiProviderException('Gemini connection failed (model overloaded or unreachable).', retryable: true);
            }

            return new \App\Agent\Providers\AiResponse(textParts: ["تمام"], toolCalls: [], finishReason: "stop", usage: [], model: $model, keyId: null, latencyMs: 1);
        });
        $this->app->instance(\App\Agent\Providers\GeminiProvider::class, $gemini);

        $response = app(\App\Agent\Providers\RoutingAiProvider::class)->chat(new AiRequest(purpose: 'voice', toolMode: 'none',
            contents: [['role' => 'user', 'parts' => [['type' => 'inline_media', 'mime' => 'audio/ogg', 'base64' => 'AA==']]]]));

        $this->assertSame(['gemini-3.1-flash-lite', 'gemini-3.5-flash-lite', 'gemini-3.5-flash'], $tried);
        $this->assertSame('تمام', implode('', $response->textParts));
    }

    public function test_her_answers_run_on_their_own_connection_that_waits_for_long_answers(): void
    {
        config(['queue.default' => 'database']);
        $job = new \App\Jobs\AnswerAsfooraOnWhatsapp(1, 1, 1, 'x@s.whatsapp.net', null);

        $this->assertSame('asfoora', $job->connection);
        $this->assertGreaterThan($job->timeout, config('queue.connections.asfoora.retry_after'));
    }
}
