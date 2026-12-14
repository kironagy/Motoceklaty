<?php

namespace Tests\Unit;

use App\Models\FormLink;
use Tests\TestCase;

/** Owner 2026-12-14: «مش عايز العميل يعدل ع الطلب تاني بعد اما يقدم». */
class SubmittedFormLinkClosedTest extends TestCase
{
    public function test_a_sent_request_is_closed_to_the_customer(): void
    {
        $link = new FormLink(['status' => 'submitted', 'installment_request_id' => 5, 'expires_at' => now()->addDays(3)]);

        $this->assertFalse($link->isEditable());
    }
}
