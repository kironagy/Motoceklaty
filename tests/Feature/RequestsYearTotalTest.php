<?php

namespace Tests\Feature;

use App\Filament\Resources\DeliveryResource\Pages\ListDeliveries;
use App\Filament\Widgets\RequestsStatusOverview;
use App\Models\Brand;
use App\Models\Machine;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2027-01-02: the dashboard total counts one year, with arrows between the years. */
class RequestsYearTotalTest extends TestCase
{
    use RefreshDatabase;

    private function requests(int $count, string $date, string $type = 'real'): void
    {
        $brand = Brand::create(['name' => 'هوجان', 'image' => 'x.png']);
        $machine = Machine::create(['name' => 'Z250', 'brand_id' => $brand->id, 'cash_price' => 70000, 'installment_price' => 75000, 'is_active' => true]);

        // straight into the table: the model refuses a second request for the same customer
        DB::table('installment_requests')->insert(array_fill(0, $count, [
            'status' => 'pending', 'request_type' => $type, 'installment_type' => 'امان', 'months' => 24, 'machine_id' => $machine->id,
            'applicant_name' => 'محمد علي', 'applicant_phone' => '01060104481', 'applicant_national_id' => '29901011234567',
            'created_at' => $date, 'updated_at' => $date,
        ]));
    }

    private function total($widget): array
    {
        preg_match('/requests-year-value[^>]*>(\d+)</', $widget->html(), $year);
        preg_match('/stat-value[^>]*>\s*([\d,]+)/', $widget->html(), $value);

        return [(int) $year[1], (int) $value[1]];
    }

    private function pending($widget): int
    {
        preg_match('/requests-status-card-pending.*?stat-value[^>]*>\s*([\d,]+)/s', $widget->html(), $value);

        return (int) $value[1];
    }

    public function test_the_arrows_are_not_inside_a_link_and_the_cards_open_the_list_on_their_year(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        $this->actingAs(Staff::create(['name' => 'A', 'email' => 'a@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true]));
        $this->requests(3, '2026-12-31 23:59:59');
        $this->requests(2, '2027-01-01 00:00:00');

        $widget = Livewire::test(RequestsStatusOverview::class)->call('changeYear', -1);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$widget->html());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(2, $xpath->query('//button[contains(@*[name()="wire:click"], "changeYear")]')->length);
        $this->assertSame(0, $xpath->query('//a//button')->length);

        $href = $xpath->query('//a[contains(@class, "requests-status-card-pending")]')->item(0)->getAttribute('href');
        parse_str(parse_url($href, PHP_URL_QUERY), $query);
        $this->assertSame('2026', $query['tableFilters']['created_year']['year']);

        foreach ([2026 => 3, 2027 => 2] as $year => $count) {
            Livewire::withQueryParams(['activeTab' => 'real', 'tableFilters' => ['created_year' => ['year' => (string) $year], 'status' => ['values' => ['pending']]]])
                ->test(ListDeliveries::class)
                ->assertCountTableRecords($count);
        }
    }

    public function test_the_total_is_for_one_year_and_the_arrows_move_it(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        $this->actingAs(Staff::create(['name' => 'A', 'email' => 'a@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true]));
        $this->requests(3, '2026-12-31 23:59:59');
        $this->requests(2, '2027-01-01 00:00:00');
        $this->requests(4, '2026-05-01 10:00:00', 'fake');

        $widget = Livewire::test(RequestsStatusOverview::class);
        $this->assertSame([2027, 2], $this->total($widget));
        $this->assertSame(2, $this->pending($widget));

        $this->assertSame([2026, 3], $this->total($widget->call('changeYear', -1)));
        $this->assertSame(3, $this->pending($widget));
        $this->assertSame([2026, 3], $this->total($widget->call('changeYear', -1)));
        $this->assertSame([2027, 2], $this->total($widget->call('changeYear', 1)));
        $this->assertSame([2027, 2], $this->total($widget->call('changeYear', 1)));
    }

    public function test_a_new_year_without_requests_shows_zero(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        $this->actingAs(Staff::create(['name' => 'A', 'email' => 'a@x.test', 'password' => 'secret', 'is_admin' => true, 'is_super_admin' => true]));
        $this->requests(1, '2026-06-01 10:00:00');

        $this->assertSame([2027, 0], $this->total(Livewire::test(RequestsStatusOverview::class)));
    }
}
