{{-- Owner 2026-12-27: the day's filed requests, and who wrote and did not apply: number, reason, chat (BotLeads) --}}
@php
    $applied = $report['applied_same_day'];
    $rate = $report['customers'] ? round($applied / $report['customers'] * 100, 1) : 0;
@endphp
<style>
    .bl-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    .bl-chip { cursor: pointer; transition: .2s; }
    .bl-chip:hover { border-color: var(--c); }
    .bl-chip.on { background: color-mix(in srgb, var(--c) 14%, var(--card)); border-color: var(--c); }
    .bl-lead { padding: 12px; border-radius: 18px; border: 1px solid transparent; background: var(--soft); }
    .bl-lead.active { background: color-mix(in srgb, var(--in) 9%, var(--card)); border-color: color-mix(in srgb, var(--in) 35%, transparent); }
    .bl-phone { font-size: 14px; font-weight: 800; color: var(--ink); font-variant-numeric: tabular-nums; }
    .bl-why { margin-top: 8px; font-size: 13px; line-height: 1.7; color: var(--ink); }
    .bl-said { margin-top: 4px; font-size: 12px; color: var(--muted); overflow-wrap: anywhere; }
    .bl-acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
    .bl-btn { display: inline-flex; align-items: center; gap: 5px; padding: 6px 12px; border-radius: 12px; font-size: 12px; font-weight: 800; color: var(--ink); background: var(--card); border: 1px solid var(--line); }
    .bl-btn:hover { border-color: var(--in); }
    .bl-btn svg { width: 15px; height: 15px; }
    .bl-btn:disabled { opacity: .5; }
    .bl-more { justify-content: center; padding: 10px; }
</style>

<div class="ba-kpis">
    <div class="ba-card ba-kpi" style="--c: #10b981">
        <div class="ba-kpi-top"><span class="ba-kpi-label">طلبات رفعها البوت</span><span class="ba-kpi-ico"><x-filament::icon icon="heroicon-o-clipboard-document-check" /></span></div>
        <div class="ba-kpi-value">{{ number_format($report['requests']) }} <small>طلب</small></div>
        <div class="ba-kpi-sub">كل اللي اترفع في اليوم ده، حتى لو العميل كلمنا قبلها</div>
    </div>
    <div class="ba-card ba-kpi" style="--c: #6366f1">
        <div class="ba-kpi-top"><span class="ba-kpi-label">عملاء كلموا البوت</span><span class="ba-kpi-ico"><x-filament::icon icon="heroicon-o-users" /></span></div>
        <div class="ba-kpi-value">{{ number_format($report['customers']) }} <small>عميل</small></div>
        <div class="ba-kpi-sub">{{ $rate }}% منهم قدموا في نفس اليوم ({{ number_format($applied) }})</div>
    </div>
    <div class="ba-card ba-kpi" style="--c: #e11d48">
        <div class="ba-kpi-top"><span class="ba-kpi-label">من غير طلب</span><span class="ba-kpi-ico"><x-filament::icon icon="heroicon-o-phone-arrow-up-right" /></span></div>
        <div class="ba-kpi-value">{{ number_format($report['leads']->count()) }} <small>عميل محتاج متابعة</small></div>
        <div class="ba-kpi-sub">أول ما العميل يقدّم بيخرج من القايمة</div>
    </div>
    <div class="ba-card ba-kpi" style="--c: #64748b">
        <div class="ba-kpi-top"><span class="ba-kpi-label">مش محتاجين متابعة</span><span class="ba-kpi-ico"><x-filament::icon icon="heroicon-o-check-circle" /></span></div>
        <div class="ba-kpi-value">{{ number_format($report['applied_before'] + $report['applied_later']) }} <small>عميل</small></div>
        <div class="ba-kpi-sub">{{ number_format($report['applied_before']) }} عندهم طلب من قبل اليوم · {{ number_format($report['applied_later']) }} قدموا بعده</div>
    </div>
</div>

<div class="bl-bar">
    <div class="ba-chips">
        @foreach ($report['reasons'] as $key => $count)
            <button type="button" wire:key="reason-{{ $key }}" wire:click="pickReason('{{ $key }}')" @class(['ba-chip bl-chip', 'on' => $reason === $key]) style="--c: {{ \App\Domain\Bots\BotLeads::REASONS[$key][1] }}">{{ \App\Domain\Bots\BotLeads::REASONS[$key][0] }} <b>{{ number_format($count) }}</b></button>
        @endforeach
    </div>
    <button type="button" class="bl-btn" wire:click="exportLeads" wire:loading.attr="disabled" wire:target="exportLeads"><x-filament::icon icon="heroicon-m-arrow-down-tray" /> تحميل اليوم Excel</button>
</div>

<div class="ba-main">
    <div class="ba-card ba-list">
        <div class="ba-list-head">
            <h3>ماقدموش {{ $dayLabel }} ({{ number_format($leads->count()) }})</h3>
            <label class="ba-search">
                <x-filament::icon icon="heroicon-m-magnifying-glass" />
                <input type="search" wire:model.live.debounce.400ms="search" placeholder="رقم أو اسم العميل" />
            </label>
        </div>

        <div class="ba-convs">
            @forelse ($leads->take($shown) as $l)
                <div wire:key="lead-{{ $l['id'] }}" @class(['bl-lead', 'active' => $chat === $l['id']])>
                    <div class="ba-conv-top">
                        <span class="ba-conv-name">{{ $l['name'] ?: 'من غير اسم' }}</span>
                        <span class="ba-conv-time">{{ $l['last_at']->format('h:i A') }}</span>
                    </div>
                    @if ($l['phone'])
                        <span class="bl-phone" dir="ltr">{{ $l['phone'] }}</span>
                    @else
                        <span class="bl-said">{{ $l['no_phone'] }}</span>
                    @endif
                    <div class="bl-why"><span class="ba-tag" style="--c: {{ $l['color'] }}">{{ $l['reason_label'] }}</span> {{ $l['detail'] }}</div>
                    @if ($l['last_text'] !== '')<div class="bl-said">آخر كلامه: {{ \Illuminate\Support\Str::limit($l['last_text'], 140) }}</div>@endif
                    @if ($l['machine'] || $l['work'])
                        <div class="ba-conv-stats">
                            @if ($l['machine'])<span class="ba-tag" style="--c: #6366f1">{{ $l['machine'] }}</span>@endif
                            @if ($l['work'])<span class="ba-tag" style="--c: #64748b">{{ $l['work'] }}</span>@endif
                        </div>
                    @endif
                    <div class="bl-acts">
                        <button type="button" class="bl-btn" wire:click="openChat({{ $l['id'] }})"><x-filament::icon icon="heroicon-m-chat-bubble-left-right" /> المحادثة</button>
                        @if ($l['phone'])
                            <a class="bl-btn" href="tel:{{ $l['phone'] }}"><x-filament::icon icon="heroicon-m-phone" /> اتصال</a>
                            <a class="bl-btn" href="https://wa.me/{{ $l['whatsapp'] }}" target="_blank" rel="noopener"><x-filament::icon icon="heroicon-m-chat-bubble-oval-left" /> واتساب</a>
                        @endif
                        @if ($createUrl)
                            <a class="bl-btn" href="{{ $createUrl }}" target="_blank"><x-filament::icon icon="heroicon-m-plus" /> ارفع طلب</a>
                        @endif
                    </div>
                </div>
            @empty
                <div class="ba-empty">
                    <span class="ba-empty-ico"><x-filament::icon icon="heroicon-o-check-badge" /></span>
                    {{ trim($search) !== '' || $reason !== '' ? 'مفيش عميل بالبحث ده' : 'مفيش عملاء من غير طلب في اليوم ده' }}
                </div>
            @endforelse
            @if ($leads->count() > $shown)
                <button type="button" class="bl-btn bl-more" wire:click="showMore">عرض المزيد ({{ number_format($leads->count() - $shown) }} كمان)</button>
            @endif
        </div>
    </div>

    @include('filament.resources.whatsapp-bots.chat')
</div>
