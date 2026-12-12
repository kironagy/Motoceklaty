<?php

namespace Tests\Feature;

use App\Domain\Conversations\GeminiVoiceTranscriber;
use App\Domain\Conversations\OpenAiVoiceTranscriber;
use App\Domain\Conversations\TranscriptionResult;
use App\Models\MessageMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Owner 2026-12-12: Borminto AI Voice, 720 minutes a day, hears the voice notes first. */
class BormintoVoiceTest extends TestCase
{
    use RefreshDatabase;

    private function transcriber(?TranscriptionResult $gemini = null): OpenAiVoiceTranscriber
    {
        $fallback = \Mockery::mock(GeminiVoiceTranscriber::class);
        $fallback->shouldReceive('transcribe')->andReturn($gemini ?? TranscriptionResult::completed('من جيميناي'));

        return new OpenAiVoiceTranscriber($fallback);
    }

    private function media(): MessageMedia
    {
        Storage::fake('local');
        Storage::disk('local')->put('v.ogg', 'OggS-voice');

        return new MessageMedia(['disk' => 'local', 'path' => 'v.ogg', 'mime' => 'audio/ogg; codecs=opus']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.borminto_voice.key' => 'bv_test', 'services.borminto_voice.base_url' => 'https://borminto.test/api/v1', 'agent.voice_model' => 'gemini-3.1-flash-lite']);
    }

    public function test_a_short_note_is_heard_by_borminto(): void
    {
        Http::fake(['borminto.test/api/v1/voice/dictations' => Http::response(['text' => 'عايز دايو ٤ قسط', 'audio_ms' => 4200])]);

        $this->assertSame('عايز دايو ٤ قسط', $this->transcriber()->transcribe($this->media())->transcript);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer bv_test') && $r->hasHeader('Idempotency-Key'));
    }

    public function test_a_long_note_is_followed_to_its_text(): void
    {
        Http::fake([
            'borminto.test/api/v1/voice/dictations' => Http::response(['request_id' => 'r1', 'status' => 'processing', 'status_url' => 'https://borminto.test/api/v1/voice/dictations/r1'], 202, ['Retry-After' => '1']),
            'borminto.test/api/v1/voice/dictations/r1' => Http::response(['status' => 'complete', 'text' => 'كلام طويل']),
        ]);

        $this->assertSame('كلام طويل', $this->transcriber()->transcribe($this->media())->transcript);
    }

    public function test_a_used_up_plan_hands_the_note_to_gemini_and_rests(): void
    {
        Http::fake(['borminto.test/*' => Http::response(['code' => 'allowance_exhausted'], 402)]);

        $this->assertSame('من جيميناي', $this->transcriber()->transcribe($this->media())->transcript);
        $this->assertSame('من جيميناي', $this->transcriber()->transcribe($this->media())->transcript);
        Http::assertSentCount(1);
    }

    public function test_silence_is_no_speech_not_a_failure(): void
    {
        Http::fake(['borminto.test/*' => Http::response(['code' => 'no_speech'], 422)]);

        $result = $this->transcriber()->transcribe($this->media());
        $this->assertSame('completed', $result->status);
        $this->assertNull($result->transcript);
    }
}
