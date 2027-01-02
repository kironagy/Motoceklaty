<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\DeliveryResource;
use App\Models\InstallmentRequest;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Filament\Support\Facades\FilamentView;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

class RequestsStatusOverview extends BaseWidget
{
    protected static ?int $sort = -2;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $pollingInterval = '120s';

    /** Owner 2027-01-02: the cards count one year, the arrows move between the years */
    #[Locked]
    public ?int $year = null;

    public function changeYear(int $step): void
    {
        // getStats() keeps it between the first year that has requests and this year
        $this->year = ($this->year ?? now()->year) + ($step <=> 0);
    }

    protected function getColumns(): int
    {
        return 3;
    }

    public static function canView(): bool
    {
        $user = Auth::user();

        return (bool) (
            $user?->is_super_admin ||
            $user?->role === 'super_admin'
        );
    }

    protected function getStats(): array
    {
        // the card look lives in public/css/filament/admin/stats-cards.css (owner 2026-11-22)

        // One grouped query (was 11 full-table counts), shared by every viewer for a minute.
        // A company (Aman) employee counts only his companies' requests (owner 2026-11-16).
        $user = Auth::user();
        $companies = $user?->isAmaanRestricted() ? ($user->companyNames() ?: ['__none__']) : null;
        // Owner 2026-11-18: fake requests are not counted (108 of the 110 "طلب جديد" were fake, and
        // the requests list opens on the main requests) - they have their own tab.
        $scope = fn ($q) => $q->where('request_type', '!=', 'fake')
            ->when($companies !== null, fn ($q) => $q->whereIn('installment_type', $companies));

        // [year => [status => count]]
        $years = Cache::remember('dashboard:requests-status-counts:v5'.($companies !== null ? ':'.md5(implode('|', $companies)) : ''), now()->addMinute(), function () use ($scope): array {
            $byYear = [];
            foreach (InstallmentRequest::query()->tap($scope)
                ->whereNotNull('created_at')
                ->selectRaw('YEAR(created_at) as year, status, COUNT(*) as aggregate')
                ->groupBy('year', 'status')
                ->toBase()->get() as $row) {
                $byYear[(int) $row->year][$row->status] = (int) $row->aggregate;
            }

            return $byYear;
        });

        $lastYear = now()->year;
        $firstYear = min([$lastYear, ...array_keys($years)]);
        $this->year = max($firstYear, min($lastYear, $this->year ?? $lastYear));
        // every card follows the chosen year (owner 2027-01-02)
        $counts = $years[$this->year] ?? [];
        $total = array_sum($counts);
        // Owner 2026-12-14: «الطلبات اللي بتتحول انتظار مش بتظهر ف الداشبورد» - a bot request the
        // sales made «انتظار» counts too (was the main requests only); fake ones stay out.
        $new = $counts['new'] ?? 0;
        $newRequest = $counts['new_request'] ?? 0;
        $pending = $counts['pending'] ?? 0;
        $workCheck = $counts['work_check'] ?? 0;
        $approved = $counts['approved'] ?? 0;
        $rejected = $counts['rejected'] ?? 0;
        $ticket = $counts['ticket'] ?? 0;
        $notFound = $counts['not_found'] ?? 0;
        $creditRejected = $counts['credit_rejected'] ?? 0;
        $iscoreRejected = $counts['iscore_rejected'] ?? 0;
        $criminalRejected = $counts['criminal_rejected'] ?? 0;
        $paused = $counts['paused'] ?? 0;
        $pausedAman = $counts['paused_aman'] ?? 0;
        $edited = $counts['edited'] ?? 0;
        $transferred = $counts['transferred'] ?? 0;
        $delivered = $counts['delivered'] ?? 0;
        $canceled = $counts['canceled'] ?? 0;
        $elsewhere = $counts['delivered_elsewhere'] ?? 0;

        return [
            // not a link itself: the year arrows are inside it, and a click on them opened the list. Its chip is the link.
            $this->card($this->yearLabel($firstYear, $lastYear), $total, new HtmlString('<a href="'.e($this->listUrl()).'">كل طلبات السنة من غير الفيك</a>'), 'heroicon-o-clipboard-document-list', 'total', [2, 5, 8, 6, 12, 10, 15]),

            $this->card('انتظار', $new, 'طلبات في الانتظار', 'heroicon-o-clock', 'waiting', null, ['new']),
            $this->card('طلب جديد', $newRequest, 'طلبات جديدة', 'heroicon-o-sparkles', 'new-request', null, ['new_request']),
            $this->card('تحت الاستعلام', $pending, 'طلبات تحت الاستعلام', 'heroicon-o-magnifying-glass-circle', 'pending', null, ['pending']),

            $this->card('استعلام عمل', $workCheck, 'طلبات استعلام العمل', 'heroicon-o-briefcase', 'work-check', null, ['work_check']),
            $this->card('موافقة', $approved, 'طلبات تمت الموافقة عليها', 'heroicon-o-check-circle', 'approved', null, ['approved']),
            $this->card('رفض', $rejected, 'طلبات تم رفضها', 'heroicon-o-x-circle', 'rejected', null, ['rejected']),
            // Owner 2026-12-17
            $this->card('تيكت', $ticket, 'مرفوض: العميل عنده طلب مرفوض من قبل', 'heroicon-o-ticket', 'ticket', null, ['ticket']),
            $this->card('لم يستدل عليه', $notFound, 'مرفوض: لم يستدل على العميل / غير مقيم', 'heroicon-o-map-pin', 'not-found', null, ['not_found']),
            $this->card('حالة ائتمانية مرفوضة', $creditRejected, 'مرفوض: حالة ائتمانية مرفوضة', 'heroicon-o-credit-card', 'credit-rejected', null, ['credit_rejected']),
            $this->card('مرفوض اي سكور', $iscoreRejected, 'مرفوض: اي سكور', 'heroicon-o-chart-bar', 'iscore-rejected', null, ['iscore_rejected']),
            $this->card('مرفوض جنائي', $criminalRejected, 'مرفوض: جنائي', 'heroicon-o-shield-exclamation', 'criminal-rejected', null, ['criminal_rejected']),

            $this->card('متوقف', $paused, 'طلبات موقوفة مؤقتًا', 'heroicon-o-pause-circle', 'paused', null, ['paused']),
            $this->card('متوقف امان', $pausedAman, 'طلبات متوقفة عند أمان', 'heroicon-o-pause-circle', 'paused-aman', null, ['paused_aman']),
            $this->card('تم التعديل', $edited, 'طلبات اتعدلت', 'heroicon-o-pencil-square', 'edited', null, ['edited']),
            $this->card('رد ادارة', $transferred, 'طلبات مستنية رد الإدارة', 'heroicon-o-arrow-path-rounded-square', 'transferred', null, ['transferred']),
            $this->card('استلم المكنة', $delivered, 'طلبات تم تسليمها', 'heroicon-o-truck', 'delivered', null, ['delivered']),

            $this->card('الطلب ملغي', $canceled, 'طلبات تم إلغاؤها', 'heroicon-o-trash', 'canceled', null, ['canceled']),
            $this->card('استلم من برا', $elsewhere, 'عملاء استلموا من مكان تاني', 'heroicon-o-arrow-top-right-on-square', 'delivered-elsewhere', null, ['delivered_elsewhere']),
        ];
    }

    /** The title plus the year switch, shaped like the day switch in «تفاصيل البوت» (.ba-day); the older year is on the right */
    protected function yearLabel(int $firstYear, int $lastYear): HtmlString
    {
        $arrow = fn (int $step, string $title, string $path, bool $disabled): string =>
            '<button type="button" wire:click="changeYear('.$step.')" wire:loading.attr="disabled" wire:target="changeYear"'
            .' title="'.$title.'" aria-label="'.$title.'"'.($disabled ? ' disabled' : '').'>'
            .'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.$path.'"/></svg></button>';

        $name = match ($lastYear - $this->year) {
            0 => 'السنة دي',
            1 => 'السنة اللي فاتت',
            default => 'سنة '.$this->year,
        };

        return new HtmlString(
            '<span>إجمالي طلبات '.$this->year.'</span><span class="requests-year">'
            .$arrow(-1, 'السنة اللي قبلها', 'm9 5 7 7-7 7', $this->year <= $firstYear)
            .'<span class="requests-year-label" aria-live="polite"><b>'.$name.'</b><span>'
            .svg('heroicon-o-calendar-days')->toHtml()
            .'<span class="requests-year-value">'.$this->year.'</span></span></span>'
            .$arrow(1, 'السنة اللي بعدها', 'm15 5-7 7 7 7', $this->year >= $lastYear)
            .'</span>'
        );
    }

    /** the requests list on the chosen year, so it holds the same requests the card counts */
    protected function listUrl(array $statuses = [], string $tab = 'real'): string
    {
        return DeliveryResource::getUrl('index', [
            'activeTab' => $tab,
            'tableFilters' => array_filter([
                'status' => $statuses !== [] ? ['values' => $statuses] : null,
                'created_year' => ['year' => $this->year],
            ]),
        ]);
    }

    protected function card(
        string|HtmlString $label,
        int $value,
        string|HtmlString $description,
        string $icon,
        string $type,
        ?array $chart = null,
        ?array $statuses = null,
        string $tab = 'real',
    ): Stat {
        $stat = Stat::make($label, number_format($value))
            ->description($description)
            ->descriptionIcon($icon)
            ->extraAttributes([
                'class' => "requests-status-card requests-status-card-{$type}",
            ]);

        if ($chart) {
            $stat->chart($chart);
        }

        // Owner 2026-11-19: a card opens the requests list filtered on the status it counts
        // ("انتظار" counts the main requests only, the rest every request but the fake ones).
        if ($statuses !== null) {
            $stat->url($this->listUrl($statuses, $tab));
        }

        return $stat;
    }
}
