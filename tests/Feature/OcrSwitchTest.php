<?php

namespace Tests\Feature;

use App\Domain\Documents\GoogleVisionOcr;
use App\Domain\Documents\OcrDisabledException;
use App\Models\InstallmentRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Owner 2026-12-17: «عايز اوقف اي استخدام بيتم من خلال الocr» - Google Vision is off unless switched on. */
class OcrSwitchTest extends TestCase
{
    public function test_switched_off_nothing_is_sent_to_google(): void
    {
        Http::fake();
        config(['agent.ocr.enabled' => false, 'agent.ocr.google_vision_api_key' => 'key']);

        try {
            app(GoogleVisionOcr::class)->extractText(base64_encode('x'), 'image/jpeg');
            $this->fail('expected OcrDisabledException');
        } catch (OcrDisabledException) {
        }

        Http::assertNothingSent();
    }

    public function test_off_is_the_default(): void
    {
        $this->assertFalse((bool) (require base_path('config/agent.php'))['ocr']['enabled']);
    }

    public function test_switched_on_it_reads_again(): void
    {
        Http::fake(['vision.googleapis.com/*' => Http::response(['responses' => [['fullTextAnnotation' => ['text' => 'نص']]]])]);
        config(['agent.ocr.enabled' => true, 'agent.ocr.google_vision_api_key' => 'key']);

        $this->assertSame('نص', app(GoogleVisionOcr::class)->extractText(base64_encode('x'), 'image/jpeg')->text);
    }

    public function test_the_aman_card_read_uses_the_systems_name_without_a_failure_note(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::disk('public')->put('f.jpg', 'x');
        \Illuminate\Support\Facades\Storage::disk('public')->put('b.jpg', 'y');
        config(['agent.ocr.enabled' => false]);
        Http::fake();

        $request = new InstallmentRequest(['applicant_name' => 'محمد أحمد علي حسن', 'applicant_national_id' => '29001011234567',
            'applicant_id_image' => 'f.jpg', 'applicant_id_back_image' => 'b.jpg']);
        $request->id = 999999;

        $card = app(\App\Domain\Aman\IdCardReader::class)->read($request);

        $this->assertSame('system', $card['name_source']);
        $this->assertSame('29001011234567', $card['national_id']);
        $this->assertSame([], $card['errors']);
        Http::assertNothingSent();
    }
}
