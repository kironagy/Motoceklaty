<?php

namespace Tests\Unit;

use App\Agent\Providers\OpenAiProvider;
use Tests\TestCase;

/** Live 2026-12-17 (job 254404): OpenAI rejects a request with more than 8 images - keep the newest 8. */
class OpenAiImageCapTest extends TestCase
{
    public function test_only_the_newest_eight_images_are_sent(): void
    {
        $img = fn ($n) => ['type' => 'image_url', 'image_url' => ['url' => "data:image/jpeg;base64,{$n}"]];
        $messages = [
            ['role' => 'system', 'content' => 'x'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'old'], $img(1), $img(2), $img(3)]],
            ['role' => 'assistant', 'content' => 'ok'],
            ['role' => 'user', 'content' => [$img(4), $img(5), $img(6), $img(7), $img(8), $img(9), $img(10), ['type' => 'file', 'file' => []]]],
        ];

        $out = (new \ReflectionMethod(OpenAiProvider::class, 'capImages'))->invoke(app(OpenAiProvider::class), $messages);

        $urls = [];
        foreach ($out as $m) {
            foreach (is_array($m['content']) ? $m['content'] : [] as $p) {
                if ($p['type'] === 'image_url') {
                    $urls[] = $p['image_url']['url'];
                }
            }
        }
        $this->assertCount(8, $urls);
        $this->assertSame('data:image/jpeg;base64,3', $urls[0]);
        $this->assertSame('text', $out[1]['content'][1]['type']);
        $this->assertSame('text', $out[1]['content'][2]['type']);
        $this->assertSame('file', $out[3]['content'][7]['type']);
        $this->assertSame('x', $out[0]['content']);
    }
}
