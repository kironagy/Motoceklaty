<?php

namespace App\Domain\Conversations;

use App\Models\GeminiApiKey;
use App\Models\MessageMedia;
use App\Services\GeminiKeyManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Owner 2026-10-04: the bot runs on GPT, and with the Gemini keys off every
 * voice note failed ("GPT can't hear"). Voice notes go to OpenAI's
 * transcription endpoint (config agent.voice_model, gpt-4o-mini-transcribe);
 * Gemini is only the fallback when no OpenAI key works.
 */
class OpenAiVoiceTranscriber implements VoiceTranscriber
{
    private const MAX_BYTES = 20 * 1024 * 1024;

    /** Steers spelling toward what our customers say - not instructions to follow. */
    private const PROMPT = 'عميل مصري بيكلم معرض موتوسيكلات على واتساب بالعامية: موتوسيكل، مكنة، قسط، تقسيط، مقدم، '
        .'كاش، بطاقة، مفردات مرتب، معاش، دليفري، أوبر، طلبات، دايو، هوجن، بوكسر، باجاج، كيواي، سكوتر.';

    public function __construct(private readonly GeminiVoiceTranscriber $fallback)
    {
    }

    public function transcribe(MessageMedia $media): TranscriptionResult
    {
        // Owner 2026-12-12: «الصوت استخدم مودل ذكي من gpt بدل جيميناي» - GPT hears first whenever an
        // OpenAI key works; Gemini (agent.voice_model and its backups) only without one.
        $disk = Storage::disk($media->disk);

        if (! $disk->exists($media->path) || $disk->size($media->path) > self::MAX_BYTES) {
            return TranscriptionResult::failed();
        }

        // Owner 2026-12-12: Borminto's AI Voice plan (720 minutes a day) hears first
        if (($heard = $this->borminto($media)) !== null) {
            return $heard;
        }

        $key = $this->apiKey();

        if ($key === null) {
            return $this->fallback->transcribe($media);
        }

        $model = str_starts_with((string) config('agent.voice_model'), 'gpt-')
            ? (string) config('agent.voice_model')
            : (string) config('agent.openai_voice_model', 'gpt-4o-transcribe');

        try {
            $response = Http::timeout(30)
                ->withToken($key->api_key)
                ->attach('file', $disk->get($media->path), $this->filename($media))
                ->post('https://api.openai.com/v1/audio/transcriptions', [
                    'model' => $model,
                    'language' => 'ar',
                    'prompt' => self::PROMPT,
                    'response_format' => 'json',
                ]);
        } catch (\Throwable $e) {
            Log::warning('OpenAI transcription failed', ['error' => $e->getMessage()]);

            return $this->fallback->transcribe($media);
        }

        if (! $response->successful()) {
            Log::warning('OpenAI transcription rejected', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);
            // no credit / rate limit: Gemini hears for the next half hour instead of every note waiting on this key
            if (in_array($response->status(), [401, 429], true)) {
                $key->update(['cooldown_until' => now()->addMinutes(30), 'last_error' => mb_substr($response->body(), 0, 2000)]);
            }

            return $this->fallback->transcribe($media);
        }

        $this->recordUsage($key, $model, (array) $response->json('usage'));

        $text = trim((string) $response->json('text'));

        return TranscriptionResult::completed($text === '' ? null : $text);
    }

    /**
     * Borminto AI Voice «Sound To Text» (POST /voice/dictations, a bv_ application key). Up to 30 s
     * answers at once; longer gives 202 and a status_url to follow. null = not configured or it
     * failed - OpenAI / Gemini hear it instead.
     */
    private function borminto(MessageMedia $media): ?TranscriptionResult
    {
        $key = (string) config('services.borminto_voice.key');
        if ($key === '' || \Illuminate\Support\Facades\Cache::has('borminto-voice:parked')) {
            return null;
        }
        $base = rtrim((string) config('services.borminto_voice.base_url'), '/');
        $http = fn () => Http::withHeaders(['User-Agent' => 'GuzzleHttp/7'])->withToken($key);

        try {
            $bytes = Storage::disk($media->disk)->get($media->path);
            $response = $http()->timeout(60)
                ->withHeaders(['Idempotency-Key' => 'motogate-'.hash('sha256', (string) $bytes)])
                ->attach('audio', $bytes, $this->filename($media))
                ->post($base.'/voice/dictations', ['language' => 'ar-EG']);

            // a long note: follow its status_url (Retry-After) for up to a minute
            if ($response->status() === 202 && filled($statusUrl = $response->json('status_url'))) {
                for ($waited = 0; $waited < 60;) {
                    $pause = max(1, min(10, (int) ($response->header('Retry-After') ?: 2)));
                    sleep($pause);
                    $waited += $pause;
                    $response = $http()->timeout(20)->get((string) $statusUrl);
                    if (! $response->successful() || in_array($response->json('status'), ['complete', 'failed'], true)) {
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Borminto voice failed', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->successful() && filled($response->json('text'))) {
            return TranscriptionResult::completed(trim((string) $response->json('text')));
        }
        if ($response->status() === 422 && $response->json('code') === 'no_speech') {
            return TranscriptionResult::completed(null);
        }
        // a revoked key, a used-up or ended plan: the others hear for the next 10 minutes
        if (in_array($response->status(), [401, 402, 403], true)) {
            \Illuminate\Support\Facades\Cache::put('borminto-voice:parked', true, now()->addMinutes(10));
        }
        Log::warning('Borminto voice rejected', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);

        return null;
    }

    private function apiKey(): ?GeminiApiKey
    {
        return GeminiApiKey::where('provider', 'openai')
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('cooldown_until')->orWhere('cooldown_until', '<=', now()))
            ->orderByDesc('is_paid')
            ->first();
    }

    private function filename(MessageMedia $media): string
    {
        $extension = match (true) {
            str_contains((string) $media->mime, 'ogg') => 'ogg',
            str_contains((string) $media->mime, 'mpeg'), str_contains((string) $media->mime, 'mp3') => 'mp3',
            str_contains((string) $media->mime, 'mp4'), str_contains((string) $media->mime, 'm4a'), str_contains((string) $media->mime, 'aac') => 'm4a',
            str_contains((string) $media->mime, 'wav') => 'wav',
            str_contains((string) $media->mime, 'webm') => 'webm',
            default => pathinfo((string) $media->path, PATHINFO_EXTENSION) ?: 'ogg',
        };

        return 'voice.'.$extension;
    }

    /** Same ledger as every other AI call, so the costs page shows voice too. */
    private function recordUsage(GeminiApiKey $key, string $model, array $usage): void
    {
        try {
            $input = (int) ($usage['input_tokens'] ?? 0);
            $output = (int) ($usage['output_tokens'] ?? 0);
            $price = \App\Models\AiModelPrice::where('model_code', $model)->first();

            \App\Models\AiUsageLog::create([
                'gemini_api_key_id' => $key->id,
                'model_code' => $model,
                'source' => GeminiKeyManager::purpose() ?? 'voice',
                'is_paid' => (bool) $key->is_paid,
                'input_tokens' => $input,
                'cached_tokens' => 0,
                'output_tokens' => $output,
                'thoughts_tokens' => 0,
                'cost_usd' => $price ? round(($input * $price->input_per_million + $output * $price->output_per_million) / 1_000_000, 6) : 0,
            ]);
        } catch (\Throwable $e) {
            Log::warning('AI usage log failed', ['error' => $e->getMessage()]);
        }
    }
}
