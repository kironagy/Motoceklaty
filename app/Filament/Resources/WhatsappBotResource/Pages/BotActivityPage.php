<?php

namespace App\Filament\Resources\WhatsappBotResource\Pages;

use App\Domain\Bots\BotActivity;
use App\Domain\Bots\BotLeads;
use App\Filament\Resources\DeliveryResource;
use App\Filament\Resources\WhatsappBotResource;
use App\Models\WhatsappBot;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;

/**
 * One bot's day: chats it answered, messages and AI usage per chat, hourly activity, and a
 * read-only viewer of any chat. Defaults to today; another day can be picked.
 */
class BotActivityPage extends Page
{
    use InteractsWithRecord;

    protected static string $resource = WhatsappBotResource::class;

    protected static string $view = 'filament.resources.whatsapp-bots.activity';

    #[Url(as: 'day')]
    public string $day = '';

    #[Url(as: 'chat')]
    public ?int $chat = null;

    public string $search = '';

    // Owner 2026-11-18: 'delays' = why the bot is late or stopped (BotDelays)
    #[Url(as: 'tab')]
    public string $tab = 'activity';

    // Owner 2026-12-27: 'leads' = the day's filed requests and who did not apply, and why (BotLeads)
    public string $reason = '';

    public int $shown = 50;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(WhatsappBotResource::canViewAny(), 403);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->day)) {
            $this->day = today()->toDateString();
        }
    }

    public function getTitle(): string
    {
        return 'نشاط '.$this->record->name;
    }

    public function getBreadcrumbs(): array
    {
        return [WhatsappBotResource::getUrl('index') => 'بوتات واتساب', 'التفاصيل'];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->label('إعدادات البوت')->icon('heroicon-o-cog-6-tooth')->color('gray')
                ->url(fn () => WhatsappBotResource::getUrl('edit', ['record' => $this->record]))
                ->visible(fn () => WhatsappBotResource::canEdit($this->record)),
        ];
    }

    public function dayDate(): Carbon
    {
        try {
            $day = Carbon::createFromFormat('Y-m-d', $this->day)->startOfDay();
        } catch (\Throwable) {
            $day = today();
        }

        return $day->isFuture() ? today() : $day;
    }

    public function shiftDay(int $days): void
    {
        $day = $this->dayDate()->addDays($days);
        $this->day = ($day->isFuture() ? today() : $day)->toDateString();
        $this->chat = null;
        $this->reason = '';
        $this->shown = 50;
    }

    public function updatedDay(): void
    {
        $this->day = $this->dayDate()->toDateString();
        $this->chat = null;
        $this->reason = '';
        $this->shown = 50;
    }

    public function pickReason(string $reason): void
    {
        $this->reason = $this->reason === $reason ? '' : $reason;
        $this->shown = 50;
    }

    public function showMore(): void
    {
        $this->shown += 100;
    }

    public function exportLeads(): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        abort_unless(WhatsappBotResource::canViewAny(), 403);
        $day = $this->dayDate();

        return response()->download(app(BotLeads::class)->excel($this->record, $day), BotLeads::filename($this->record, $day))->deleteFileAfterSend();
    }

    public function openChat(int $id): void
    {
        $this->chat = $id;
        $this->dispatch('bot-chat-opened');
    }

    public function closeChat(): void
    {
        $this->chat = null;
    }

    protected function getViewData(): array
    {
        /** @var WhatsappBot $bot */
        $bot = $this->record;
        $activity = app(BotActivity::class);
        $day = $this->dayDate();
        $onLeads = $this->tab === 'leads';
        $conversations = $onLeads ? collect() : $activity->conversations($bot, $day, trim($this->search));
        // kept 45 seconds: filtering, searching and opening chats do not rebuild a 1000-customer day
        $report = $onLeads ? Cache::remember("bot-leads:{$bot->id}:{$day->toDateString()}", 45, fn () => app(BotLeads::class)->report($bot, $day)) : null;
        $search = mb_strtolower(trim($this->search));
        $leads = $onLeads ? $report['leads']
            ->when($this->reason !== '', fn ($l) => $l->where('reason', $this->reason))
            ->when($search !== '', fn ($l) => $l->filter(fn ($r) => str_contains(mb_strtolower($r['name'].' '.$r['phone'].' '.$r['whatsapp']), $search)))
            ->values() : collect();
        $selected = $this->chat ? ($onLeads ? $report['leads'] : $conversations)->firstWhere('id', $this->chat) : null;
        $delays = app(\App\Domain\Bots\BotDelays::class);
        $onDelays = $this->tab === 'delays';

        return [
            'bot' => $bot,
            'activity' => $activity,
            'dayLabel' => $day->isToday() ? 'النهارده' : ($day->isYesterday() ? 'امبارح' : $day->copy()->locale('ar')->translatedFormat('l j F')),
            'isToday' => $day->isToday(),
            'summary' => $onLeads ? ['messages' => 0] : $activity->summary($bot, $day),
            'hourly' => $onLeads ? [] : $activity->hourly($bot, $day),
            'conversations' => $conversations,
            'selected' => $selected,
            'report' => $report,
            'leads' => $leads,
            'createUrl' => $onLeads && DeliveryResource::canCreate() ? DeliveryResource::getUrl('create') : null,
            'chatMessages' => $this->chat ? $activity->messages($bot, $this->chat) : collect(),
            'tab' => $this->tab,
            'blockers' => $delays->blockers($bot),
            'queue' => $onDelays ? $delays->queue($bot) : null,
            'todayWaits' => $onDelays ? $delays->today($bot) : null,
            'problems' => $onDelays ? $delays->problems($bot) : collect(),
            'recent' => $onDelays ? $delays->recent($bot) : collect(),
        ];
    }
}
