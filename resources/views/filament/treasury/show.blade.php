@php
    use App\Filament\Resources\TreasuryExpenseResource as Resource;
    use App\Support\Treasury;

    $peakIn = $days->max('income');
    $peakOut = $days->max('expenses');
    $peak = $peakIn + $peakOut;
    $itemsCount = $expenses->sum(fn ($expense) => $expense->items->count());
@endphp
<x-filament-panels::page class="fi-resource-treasury-expenses">
    <div class="mg-tr" dir="rtl" x-data="{ tab: 'out', q: '', hit(text) { return this.q.trim() === '' || text.includes(this.q.trim().toLowerCase()) }, none(panel) { return this.q.trim() !== '' && ! [...panel.querySelectorAll('article')].some(el => this.hit(el.dataset.text)) } }">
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
                        <button type="button" role="tab" id="mg-tr-tab-in" aria-controls="mg-tr-in" x-on:click="tab = 'in'" x-bind:aria-selected="tab === 'in'" aria-selected="false">الدخل <b>{{ $letters->count() }}</b></button>
                    </div>
                    <label class="mg-tr-search">
                        <x-heroicon-m-magnifying-glass />
                        <input type="search" x-model="q" placeholder="دوّر باسم البند أو العميل أو المكنة" aria-label="بحث في الصرف والدخل">
                    </label>
                    @if ($canEdit && $record->warehouse_id)
                        <button type="button" class="mg-tr-add" wire:click="openToday" wire:loading.attr="disabled"><x-heroicon-m-plus /> صرف النهارده</button>
                    @endif
                </header>

                {{-- expenses, day by day --}}
                <div id="mg-tr-out" role="tabpanel" aria-labelledby="mg-tr-tab-out" x-show="tab === 'out'">
                    @forelse ($expenses as $expense)
                        @php $dayText = mb_strtolower($expense->items->pluck('expense_item')->implode(' ').' '.$expense->items->map(fn ($item) => $item->creator?->name ?? $expense->staff?->name)->implode(' ')); @endphp
                        <article class="mg-tr-day" wire:key="expense-{{ $expense->id }}" data-text="{{ $dayText }}" x-show="hit($el.dataset.text)" style="--i: {{ min($loop->index, 10) }}">
                            <header>
                                <time datetime="{{ $expense->expense_date->toDateString() }}"><b>{{ $expense->expense_date->day }}</b><span>{{ $expense->expense_date->copy()->locale('ar')->dayName }}</span></time>
                                <p><bdi dir="ltr">{{ Treasury::money($expense->total_amount) }}</bdi> <small>ج</small></p>
                                @if ($canEdit)
                                    <a href="{{ Resource::getUrl('edit', ['record' => $expense]) }}"><x-heroicon-m-pencil-square /> تعديل</a>
                                @endif
                            </header>
                            <ul>
                                @foreach ($expense->items as $item)
                                    @php $by = $item->creator?->name ?? $expense->staff?->name ?? '-'; @endphp
                                    <li wire:key="item-{{ $item->id }}" data-text="{{ mb_strtolower($item->expense_item.' '.$by) }}" x-show="hit($el.dataset.text)">
                                        <div>
                                            <strong>{{ $item->expense_item }}</strong>
                                            <span>{{ $by }} <time dir="ltr" title="{{ $item->created_at?->format('Y-m-d h:i A') }}">{{ $item->created_at?->format('h:i A') }}</time>
                                                @unless (Resource::canCurrentUserControlItem($item))
                                                    <em title="لا يمكن تعديله أو حذفه إلا بواسطة صاحبه أو الإدارة"><x-heroicon-m-lock-closed /> مقفول</em>
                                                @endunless
                                            </span>
                                        </div>
                                        <b><bdi dir="ltr">{{ Treasury::money($item->amount) }}</bdi> <small>ج</small></b>
                                    </li>
                                @endforeach
                            </ul>
                        </article>
                    @empty
                        <p class="mg-tr-empty">مفيش صرف في {{ Treasury::monthLabel($current) }}.</p>
                    @endforelse
                    <p class="mg-tr-empty" x-show="none($el.parentElement)" x-cloak>مفيش بند صرف بالاسم ده في الشهر. جرّب تاب «الدخل» أو شهر تاني.</p>
                </div>

                {{-- income: the month's letters --}}
                <div id="mg-tr-in" role="tabpanel" aria-labelledby="mg-tr-tab-in" x-show="tab === 'in'" x-cloak>
                    @forelse ($letters as $letter)
                        @php
                            $cash = (float) $letter->cash > 0;
                            $fees = (float) $letter->admin_fees;
                            $machine = $letter->inventory?->product?->name ?? '-';
                        @endphp
                        <article class="mg-tr-sale" wire:key="letter-{{ $letter->id }}" data-text="{{ mb_strtolower($letter->customer_name.' '.$machine) }}" x-show="hit($el.dataset.text)" style="--i: {{ min($loop->index, 10) }}">
                            <div class="who">
                                <strong>{{ $letter->customer_name ?: '-' }}</strong>
                                <span>{{ $machine }}</span>
                            </div>
                            <div class="how">
                                <em class="{{ $cash ? 'cash' : 'installment' }}">{{ $cash ? 'كاش' : 'قسط' }}</em>
                                <time datetime="{{ $letter->created_at?->toDateString() }}">{{ $letter->created_at?->day }} {{ $letter->created_at?->copy()->locale('ar')->monthName }}</time>
                            </div>
                            <div class="got">
                                <b><bdi dir="ltr">{{ Treasury::money(Treasury::letterIncome($letter)) }}</bdi> <small>ج دخل الخزنة</small></b>
                                <span>
                                    مدفوع <bdi dir="ltr">{{ Treasury::money($letter->paid) }}</bdi>
                                    @if ($fees > 0)
                                        {{ $cash ? '+ إدارية' : '· إدارية' }} <bdi dir="ltr">{{ Treasury::money($fees) }}</bdi>{{ $cash ? '' : ' (مش محسوبة)' }}
                                    @endif
                                </span>
                            </div>
                            <div class="due">
                                @if ((float) $letter->remaining > 0)
                                    <b><bdi dir="ltr">{{ Treasury::money($letter->remaining) }}</bdi> <small>ج باقي</small></b>
                                @else
                                    <span>خالص</span>
                                @endif
                            </div>
                            @if ($canReturn)
                                <form method="POST" action="{{ route('letters.return', $letter) }}" onsubmit="return confirm('هل أنت متأكد من عمل مرتجع؟ الجواب هيتمسح والمكنة هترجع المخزن.')">
                                    @csrf
                                    <button type="submit">مرتجع</button>
                                </form>
                            @endif
                        </article>
                    @empty
                        <p class="mg-tr-empty">مفيش دخل في {{ Treasury::monthLabel($current) }}.</p>
                    @endforelse
                    <p class="mg-tr-empty" x-show="none($el.parentElement)" x-cloak>مفيش بيعة بالاسم ده في الشهر. جرّب تاب «الصرف» أو شهر تاني.</p>
                </div>
            </section>
        </div>
    </div>

    @include('filament.treasury.script')
</x-filament-panels::page>
