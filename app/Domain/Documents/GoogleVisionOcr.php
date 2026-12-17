<?php

namespace App\Domain\Documents;

use Illuminate\Support\Facades\Http;

/**
 * DEC-22 (agreed 2026-09-23): Vision OCR only, for document text
 * extraction. No image bytes or extracted text are ever logged - only
 * request/response status is (Http::fake in tests asserts the same).
 */
class GoogleVisionOcr implements OcrProvider
{
    public function extractText(string $base64Image, string $mime): OcrResult
    {
        if (! config('agent.ocr.enabled')) {
            throw new OcrDisabledException('OCR_DISABLED: Google Vision is switched off.');
        }

        $apiKey = config('agent.ocr.google_vision_api_key');

        if (! $apiKey) {
            throw new OcrException('OCR_UNAVAILABLE: Google Vision API key is not configured.');
        }

        $response = Http::timeout((int) config('agent.ocr.timeout', 60))
            ->post("https://vision.googleapis.com/v1/images:annotate?key={$apiKey}", [
                'requests' => [[
                    'image' => ['content' => $base64Image],
                    'features' => [['type' => 'TEXT_DETECTION']],
                ]],
            ]);

        if (! $response->successful()) {
            throw new OcrException('OCR_UNAVAILABLE: Vision API request failed.');
        }

        $annotation = $response->json('responses.0.fullTextAnnotation.text');

        // Word positions (all text annotations after the first, which is the whole text).
        $words = [];
        foreach (array_slice($response->json('responses.0.textAnnotations') ?? [], 1) as $a) {
            $v = array_map(fn ($p) => [(int) ($p['x'] ?? 0), (int) ($p['y'] ?? 0)], $a['boundingPoly']['vertices'] ?? []);
            if (count($v) === 4) {
                $words[] = ['text' => (string) ($a['description'] ?? ''), 'v' => $v];
            }
        }

        return new OcrResult($annotation ?? '', $words);
    }
}
