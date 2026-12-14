<?php

namespace Tests\Unit;

use App\Filament\Resources\DeliveryResource\Pages\EditDelivery;
use Tests\TestCase;

/** Owner 2026-12-14: request #7466 gave 500 right after a save - a guarantor photo left as a bare path. */
class EditDeliveryUploadStateTest extends TestCase
{
    public function test_a_path_goes_back_to_the_form_as_an_upload_list(): void
    {
        $state = EditDelivery::uploadState('installments/guarantors/a.jpg');

        $this->assertIsArray($state);
        $this->assertSame(['installments/guarantors/a.jpg'], array_values($state));
        $this->assertSame([], EditDelivery::uploadState(null));
    }
}
