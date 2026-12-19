@php
    use App\Support\Treasury;
    $peak = max(1, $active->max(fn ($card) => max($card['income'], $card['expenses'])) ?? 1);
@endphp
<x-filament-panels::page class="fi-resource-treasury-expenses">
    <div class="mg-tr" dir="rtl">
        @include('filament.treasury.months')

        <div class="mg-tr-body" wire:loading.class="is-loading" wire:target="$set, month">
            @include('filament.treasury.hero', [
                'sum' => $sum,
                'label' => ($active->count() + $quiet->count() > 1 ? 'رصيد كل المعارض' : 'رصيد الخزنة').' في '.Treasury::monthLabel($current),
            ])

            @if ($active->isNotEmpty())
                <div class="mg-tr-cards">
                    @foreach ($active as $i => $card)
                        <article class="mg-tr-card {{ $card['balance'] < 0 ? 'is-minus' : '' }}" style="--i: {{ $i }}" wire:key="card-{{ $card['id'] }}-{{ $current->format('Y-m') }}">
                            <h3><a href="{{ $card['url'] }}">{{ $card['name'] }}</a></h3>
                            <p class="mg-tr-card-balance"><bdi dir="ltr">{{ Treasury::money($card['balance']) }}</bdi> <small>ج رصيد</small></p>

                            <dl class="mg-tr-bars">
                                <div class="in">
                                    <dt>دخل</dt>
                                    <span><i style="width: {{ round($card['income'] / $peak * 100, 2) }}%"></i></span>
                                    <dd><bdi dir="ltr">{{ Treasury::money($card['income']) }}</bdi></dd>
                                </div>
                                <div class="out">
                                    <dt>صرف</dt>
                                    <span><i style="width: {{ round($card['expenses'] / $peak * 100, 2) }}%"></i></span>
                                    <dd><bdi dir="ltr">{{ Treasury::money($card['expenses']) }}</bdi></dd>
                                </div>
                            </dl>

                            <footer>
                                <span>لسه عند العملاء <b><bdi dir="ltr">{{ Treasury::money($card['remaining']) }}</bdi> ج</b></span>
                                @if ($canEdit)
                                    <button type="button" class="mg-tr-add" wire:click="openToday({{ $card['id'] }})" wire:loading.attr="disabled">
                                        <x-heroicon-m-plus /> صرف / إيداع
                                    </button>
                                @endif
                            </footer>
                        </article>
                    @endforeach
                </div>
            @endif

            @if ($quiet->isNotEmpty())
                <section class="mg-tr-quiet">
                    <h3>من غير حركة في {{ Treasury::monthLabel($current) }}</h3>
                    <ul>
                        @foreach ($quiet as $card)
                            <li wire:key="quiet-{{ $card['id'] }}">
                                <a href="{{ $card['url'] }}">{{ $card['name'] }}</a>
                                @if ($canEdit)
                                    <button type="button" wire:click="openToday({{ $card['id'] }})" wire:loading.attr="disabled" aria-label="صرف / إيداع النهارده في {{ $card['name'] }}" title="صرف / إيداع النهارده"><x-heroicon-m-plus /></button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            @if ($active->isEmpty() && $quiet->isEmpty())
                <p class="mg-tr-empty">لسه مفيش خزنة مفتوحة. سجّل أول صرف من زرار «صرف جديد» وهتظهر هنا.</p>
            @endif
        </div>
    </div>

    @include('filament.treasury.script')
</x-filament-panels::page>
