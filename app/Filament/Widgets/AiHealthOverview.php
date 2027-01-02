<?php

namespace App\Filament\Widgets;

use App\Models\GeminiApiKey;
use App\Models\GeminiApiKeyModel;
use App\Models\InstallmentRequest;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Plan task 4.2: the numbers that tell you the bot is degrading before a
 * customer does.
 *
 * Deliberately built only on things stored in the database - conversations,
 * retrieval logs, key quotas, memories - rather than by parsing
 * storage/logs. The single most useful number here is the pooled daily
 * quota: every reply spends from it, it is capped per key, and when it runs
 * out the bot simply stops answering - there is no quieter fallback left.
 */
class AiHealthOverview extends BaseWidget
{
    protected ?string $heading = 'صحة الـ AI';

    /** Shown only on the AiHealth page, not on the dashboard (owner 2027-01-02). */
    protected static bool $isDiscovered = false;

    protected int | string | array $columnSpan = 'full';

    protected static ?string $pollingInterval = '120s';

    protected function getColumns(): int
    {
        return 3;
    }

    public static function canView(): bool
    {
        return (bool) Auth::user()?->is_hitler;
    }

    protected function getStats(): array
    {
        return [
            $this->pooledQuotaStat(),
            $this->keysStat(),
            $this->escalationsStat(),
            $this->trafficStat(),
        ];
    }

    /** Today as a [start, end] range: whereBetween can use an index, whereDate() cannot. */
    private function today(): array
    {
        return [now()->startOfDay(), now()->endOfDay()];
    }

    /**
     * The pooled daily allowance of the model the bot actually replies on.
     *
     * Counting every provisioned model here was misleading: the gemma and
     * 2.5/3.5 rows carry thousands of requests nobody spends, because no
     * code path ever asks for them. That inflated total hid the only number
     * that can actually run out. What is left is the real answer to "how
     * many more customers can we serve today" - one key's 500-a-day cap
     * summed across every working key, since GeminiKeyManager reserves from
     * whichever key still has room and GeminiClient moves to the next one
     * mid-request when a key hits 429.
     */
    private function pooledQuotaStat(): Stat
    {
        $rows = self::spendableModels()->get();

        $used = (int) $rows->sum('requests_today');
        $limit = (int) $rows->sum('rpd_limit');
        $remaining = max(0, $limit - $used);
        $keys = $rows->pluck('gemini_api_key_id')->unique()->count();
        $cooling = $rows->filter(fn ($row) => $row->cooldown_until && $row->cooldown_until->isFuture())->count();

        // Quota provisioned for the same model on a key or row that is
        // switched off: real allowance, just not reachable until someone
        // turns it back on.
        $blockedLimit = (int) GeminiApiKeyModel::query()
            ->where('provider', 'gemini')
            ->whereIn('model_code', self::modelCodesInUse())
            ->where(function ($query) {
                $query->where('is_active', false)
                    ->orWhereHas('apiKey', fn ($q) => $q->where('is_active', false));
            })
            ->sum('rpd_limit');

        $percent = $limit > 0 ? (int) round($used / $limit * 100) : 0;

        return Stat::make(
            'الرصيد المتاح النهاردة (' . implode(' + ', self::modelCodesInUse()) . ')',
            $limit > 0 ? number_format($used) . ' / ' . number_format($limit) . ' نداء' : 'مفيش مفاتيح شغالة'
        )
            ->description(
                $limit > 0
                    ? 'فاضل ' . number_format($remaining) . " نداء على {$keys} مفتاح شغال"
                        . ($cooling > 0 ? " · {$cooling} مستني cooldown" : '')
                        . ($blockedLimit > 0 ? ' · ' . number_format($blockedLimit) . ' نداء متقفلة في مفاتيح موقوفة' : '')
                    : 'ضيف مفتاح Gemini شغال عشان البوت يرد'
            )
            ->descriptionIcon($limit > 0 && $percent < 80 ? 'heroicon-m-battery-100' : 'heroicon-m-exclamation-triangle')
            ->color($limit === 0 || $percent >= 90 ? 'danger' : ($percent >= 80 ? 'warning' : 'success'));
    }

    /**
     * The model codes the bot can actually call, straight from config rather
     * than from whatever happens to be provisioned in the database.
     *
     * Both settings point at gemini-3.1-flash-lite today, so this is one
     * code; it stays an array so that reintroducing a separate reasoning
     * model via .env shows up here without touching this widget.
     */
    public static function modelCodesInUse(): array
    {
        return array_values(array_unique(array_filter([
            (string) config('gemini.models.reasoning'),
            (string) config('gemini.models.fast'),
        ])));
    }

    /**
     * Rows that can take a customer request right now: a model the bot
     * actually calls, active, on an active key.
     */
    public static function spendableModels(): \Illuminate\Database\Eloquent\Builder
    {
        return GeminiApiKeyModel::query()
            ->where('provider', 'gemini')
            ->whereIn('model_code', self::modelCodesInUse())
            ->where('is_active', true)
            ->whereHas('apiKey', fn ($query) => $query->where('is_active', true));
    }

    private function keysStat(): Stat
    {
        $total = GeminiApiKey::query()->count();
        $active = GeminiApiKey::query()->where('is_active', true)->count();

        return Stat::make('مفاتيح Gemini', "{$active} / {$total} شغال")
            ->description($active === $total ? 'كل المفاتيح سليمة' : ($total - $active) . ' مفتاح متوقف - محتاج تجديد')
            ->descriptionIcon($active === $total ? 'heroicon-m-key' : 'heroicon-m-exclamation-triangle')
            ->color($active === $total ? 'success' : 'danger');
    }

    private function escalationsStat(): Stat
    {
        $waiting = WhatsappConversation::query()->where('status', 'awaiting_agent')->count();
        $openToday = Cache::remember('dashboard:ai-health:open-today', now()->addMinute(), fn () => WhatsappConversation::query()->whereBetween('updated_at', $this->today())->count());

        return Stat::make('محوّل لموظف', (string) $waiting)
            ->description("من {$openToday} محادثة اتحركت النهاردة")
            ->descriptionIcon('heroicon-m-user-group')
            ->color($waiting > 5 ? 'warning' : 'success');
    }

    private function trafficStat(): Stat
    {
        // One grouped query over today's messages, shared by every viewer for a minute.
        [$incoming, $outgoing, $requests] = Cache::remember('dashboard:ai-health:traffic', now()->addMinute(), function (): array {
            $byDirection = WhatsappMessage::query()
                ->whereBetween('created_at', $this->today())
                ->selectRaw('direction, COUNT(*) as aggregate')
                ->groupBy('direction')
                ->pluck('aggregate', 'direction');

            return [
                (int) ($byDirection['incoming'] ?? 0),
                (int) ($byDirection['outgoing'] ?? 0),
                InstallmentRequest::query()->whereBetween('created_at', $this->today())->count(),
            ];
        });

        return Stat::make('رسايل النهاردة', "{$incoming} داخلة / {$outgoing} خارجة")
            ->description("{$requests} طلب تقسيط اتسجل النهاردة")
            ->descriptionIcon('heroicon-m-chat-bubble-left-right');
    }

}
