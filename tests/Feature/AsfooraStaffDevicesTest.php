<?php

namespace Tests\Feature;

use App\Domain\Asfoora\ReadOnlyQuery;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 2026-12-14: «يشوف اليوزرات بتاعت الموظفين اتفتحت من كام جهاز». */
class AsfooraStaffDevicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_she_counts_the_devices_a_staff_account_was_opened_from(): void
    {
        $staff = Staff::create(['name' => 'S', 'email' => uniqid().'@x.com', 'password' => 'secret']);
        foreach (['h1', 'h2', 'h2'] as $hash) {
            DB::table('staff_login_logs')->insert(['staff_id' => $staff->id, 'device_hash' => $hash, 'platform' => 'Android', 'logged_in_at' => now()]);
        }

        $out = ReadOnlyQuery::run('SELECT staff_id, COUNT(DISTINCT device_hash) AS devices FROM staff_login_logs GROUP BY staff_id');

        $this->assertSame(2, (int) $out['rows'][0]['devices']);
        $this->assertStringContainsString('staff_login_logs', ReadOnlyQuery::tableNames());
    }
}
