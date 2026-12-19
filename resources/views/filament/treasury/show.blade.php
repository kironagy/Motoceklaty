@php
    use App\Support\Treasury;

    $peakIn = $days->max('income');
    $peakOut = $days->max('expenses');
    $peak = $peakIn + $peakOut;
    $itemsCount = $expenses->sum(fn ($expense) => $expense->items->count());
@endphp
<x-filament-panels::page class="fi-resource-treasury-expenses">
    <div class="mg-tr" dir="rtl" x-data="{ tab: 'out', q: '', kind: 'all', sale(el) { return this.hit(el.dataset.text) && (this.kind === 'all' || (this.kind === 'due' ? el.dataset.due === '1' : el.dataset.kind === this.kind)) }, noSale(panel) { return ! [...panel.querySelectorAll('article')].some(el => this.sale(el)) }, hit(text) { return this.q.trim() === '' || text.includes(this.q.trim().toLowerCase()) }, none(panel) { return this.q.trim() !== '' && ! [...panel.querySelectorAll('article')].some(el => this.hit(el.dataset.text)) } }">
        @include('filament.treasury.months')

        <div class="mg-tr-body" wire:loading.class="is-loading" wire:target="$set, month">
            @include('filament.treasury.hero', [
                'sum' => $total,
                'label' => 'رصيد '.Treasury::monthLabel($current),
            ])

            @if ($peak > 0)
                <section class="mg-tr-panel mg-tr-chart">
                    <header>
                        <h3>حركة الخزنة يوم بيوم</h3>
                        <ul class="mg-tr-legend"><li class="in">دخل</li><li class="out">صرف</li></ul>
                    </header>
                    <div class="mg-tr-plot" style="--up: {{ round($peakIn / $peak, 4) }}; --down: {{ round($peakOut / $peak, 4) }}">
                        @if ($peakIn > 0)<span class="mg-tr-scale top"><bdi dir="ltr">{{ Treasury::money($peakIn) }}</bdi></span>@endif
                        @if ($peakOut > 0)<span class="mg-tr-scale bottom"><bdi dir="ltr">{{ Treasury::money($peakOut) }}</bdi></span>@endif
                        @foreach ($days as $day)
                            @php $moved = $day['income'] > 0 || $day['expenses'] > 0; @endphp
                            <div @class(['mg-tr-col', 'moved' => $moved, 'edge-start' => $loop->iteration <= 5, 'edge-end' => $loop->remaining < 5])
                                style="--i: {{ $loop->index }}" wire:key="day-{{ $day['date']->toDateString() }}"
                                @if ($moved) tabindex="0" role="img" aria-label="{{ $day['date']->day }} {{ Treasury::monthLabel($current) }}: دخل {{ Treasury::money($day['income']) }}، صرف {{ Treasury::money($day['expenses']) }}" @endif>
                                <span class="up"><i style="height: {{ $peakIn > 0 ? round($day['income'] / $peakIn * 100, 2) : 0 }}%"></i></span>
                                <span class="down"><i style="height: {{ $peakOut > 0 ? round($day['expenses'] / $peakOut * 100, 2) : 0 }}%"></i></span>
                                <small @class(['show' => $loop->first || $loop->iteration % 5 === 0])>{{ $day['date']->day }}</small>
                                @if ($moved)
                                    <div class="mg-tr-tip">
                                        <p>{{ $day['date']->copy()->locale('ar')->dayName }} {{ $day['date']->day }}</p>
                                        <p class="in"><b><bdi dir="ltr">{{ Treasury::money($day['income']) }}</bdi></b> دخل</p>
                                        <p class="out"><b><bdi dir="ltr">{{ Treasury::money($day['expenses']) }}</bdi></b> صرف</p>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            <section class="mg-tr-panel">
                <header class="mg-tr-bar">
                    <div class="mg-tr-tabs" role="tablist">
                        <button type="button" role="tab" id="mg-tr-tab-out" aria-controls="mg-tr-out" x-on:click="tab = 'out'" x-bind:aria-selected="tab === 'out'" aria-selected="true">الصرف <b>{{ $itemsCount }}</b></button>
                        <button type="button" role="tab" id="mg-tr-tab-in" aria-controls="mg-tr-in" x-on:click="tab = 'in'" x-bind:aria-selected="tab === 'in'" aria-selected="false">الدخل <b>{{ $letters->count() + $deposits->count() }}</b></button>
                    </div>
                    <label class="mg-tr-search">
                        <x-heroicon-m-magnifying-glass />
                        <input type="search" x-model="q" placeholder="دوّر باسم البند أو الإيداع أو العميل أو المكنة" aria-label="بحث في الصرف والدخل">
                    </label>
                    @if ($canEdit && $record->warehouse_id)
                        <button type="button" class="mg-tr-add" wire:click="openToday" wire:loading.attr="disabled"><x-heroicon-m-plus /> صرف / إيداع</button>
                    @endif
                </header>

                {{-- expenses: where the money went, then a receipt per day --}}
                <div id="mg-tr-out" role="tabpanel" aria-labelledby="mg-tr-tab-out" x-show="tab === 'out'">
                    @include('filament.treasury.expenses')
                </div>

                {{-- income: the month's letters --}}
                <div id="mg-tr-in" role="tabpanel" aria-labelledby="mg-tr-tab-in" x-show="tab === 'in'" x-cloak>
                    @include('filament.treasury.income')
                </div>
            </section>
        </div>
    </div>

    @include('filament.treasury.script')
</x-filament-panels::page>
