{{--
    The month's income: every sale is a receipt ticket. Its colour says cash or installment, its stub
    carries the day and the «خالص» stamp, and it tears a little under the mouse.
    Runs inside show.blade.php's x-data (q, kind, sale()).
--}}
@php
    use App\Support\Treasury;

    $isCash = fn ($letter) => (float) $letter->cash > 0;
    $sumOf = fn ($group) => $group->sum(fn ($letter) => Treasury::letterIncome($letter));
    [$cashSales, $installmentSales] = $letters->partition($isCash);
    $cashIn = $sumOf($cashSales);
    $installmentIn = $sumOf($installmentSales);
    $deposited = (float) $deposits->sum('amount');
    $dueSales = $letters->filter(fn ($letter) => (float) $letter->remaining > 0);

    $filters = [
        ['all', 'الكل', $letters->count() + $deposits->count(), $cashIn + $installmentIn + $deposited],
        ['cash', 'كاش', $cashSales->count(), $cashIn],
        ['installment', 'قسط', $installmentSales->count(), $installmentIn],
        ['deposit', 'إيداع', $deposits->count(), $deposited],
        ['due', 'عليهم باقي', $dueSales->count(), $dueSales->sum('remaining')],
    ];
@endphp

@if ($letters->isNotEmpty() || $deposits->isNotEmpty())
    <div class="mg-tr-split">
        @if ($cashIn + $installmentIn + $deposited > 0)
            <div class="mg-tr-split-bar" aria-hidden="true">
                @if ($cashIn > 0)<i class="cash" style="flex-grow: {{ $cashIn }}"></i>@endif
                @if ($installmentIn > 0)<i class="installment" style="flex-grow: {{ $installmentIn }}"></i>@endif
                @if ($deposited > 0)<i class="deposit" style="flex-grow: {{ $deposited }}"></i>@endif
            </div>
        @endif
        <div class="mg-tr-kinds" role="group" aria-label="تصفية الدخل">
            @foreach ($filters as [$key, $name, $count, $amount])
                <button type="button" class="{{ $key }}" x-on:click="kind = '{{ $key }}'" x-bind:aria-pressed="kind === '{{ $key }}'" aria-pressed="{{ $key === 'all' ? 'true' : 'false' }}" @disabled($count === 0)>
                    <span>{{ $name }} <small>{{ $count }}</small></span>
                    <b><bdi dir="ltr">{{ Treasury::money($amount) }}</bdi></b>
                </button>
            @endforeach
        </div>
    </div>
@endif

<div class="mg-tr-tickets">
    @foreach ($letters as $letter)
        @php
            $cash = $isCash($letter);
            $fees = (float) $letter->admin_fees;
            $income = Treasury::letterIncome($letter);
            $remaining = (float) $letter->remaining;
            $paidShare = $remaining > 0 ? round((float) $letter->paid / ((float) $letter->paid + $remaining) * 100) : 100;
            $machine = $letter->inventory?->product?->name ?? '-';
        @endphp
        <article @class(['mg-tr-ticket', $cash ? 'cash' : 'installment', 'is-zero' => $income <= 0]) wire:key="letter-{{ $letter->id }}"
            data-text="{{ mb_strtolower($letter->customer_name.' '.$machine) }}" data-kind="{{ $cash ? 'cash' : 'installment' }}" data-due="{{ $remaining > 0 ? 1 : 0 }}"
            x-show="sale($el)" style="--i: {{ min($loop->index, 12) }}">
            <div class="face">
                @if ($canOpenLetter)
                    <a class="open" href="{{ \App\Filament\Resources\LetterResource::getUrl('edit', ['record' => $letter]) }}" aria-label="جواب {{ $letter->customer_name }}" title="افتح الجواب"></a>
                @endif
                <header><em>{{ $cash ? 'كاش' : 'قسط' }}</em><span>{{ $machine }}</span></header>
                <h4>{{ $letter->customer_name ?: '-' }}</h4>
                @if ($income > 0)
                    <p class="amount"><bdi dir="ltr">{{ Treasury::money($income) }}</bdi> <small>ج</small></p>
                @else
                    <p class="amount none">مفيش مبلغ مدفوع</p>
                @endif
                @if ($remaining > 0)
                    <div class="left">
                        <span class="meter" aria-hidden="true"><i style="width: {{ $paidShare }}%"></i></span>
                        <span>باقي <b><bdi dir="ltr">{{ Treasury::money($remaining) }}</bdi> ج</b></span>
                    </div>
                @endif
                @if (! $cash)
                    <dl class="deal">
                        <div><dt>الليمت المسحوب</dt><dd><bdi dir="ltr">{{ Treasury::money($letter->limit) }}</bdi> ج</dd></div>
                        <div><dt>مصاريف إدارية <small>(مش في الخزنة)</small></dt><dd><bdi dir="ltr">{{ Treasury::money($fees) }}</bdi> ج</dd></div>
                    </dl>
                @elseif ($fees > 0)
                    <p class="fees">منهم <bdi dir="ltr">{{ Treasury::money($fees) }}</bdi> ج إدارية</p>
                @endif
            </div>
            <div class="stub">
                <time datetime="{{ $letter->created_at?->toDateString() }}"><b>{{ $letter->created_at?->day }}</b>{{ $letter->created_at?->copy()->locale('ar')->monthName }}</time>
                @if ($remaining <= 0 && $income > 0)
                    <span class="stamp">خالص</span>
                @endif
                @if ($canReturn)
                    <form method="POST" action="{{ route('letters.return', $letter) }}" onsubmit="return confirm('هل أنت متأكد من عمل مرتجع؟ الجواب هيتمسح والمكنة هترجع المخزن.')">
                        @csrf
                        <button type="submit" aria-label="مرتجع {{ $letter->customer_name }}"><x-heroicon-m-arrow-uturn-right /> مرتجع</button>
                    </form>
                @endif
            </div>
        </article>
    @endforeach

    @foreach ($deposits as $deposit)
        @php
            $day = $deposit->treasuryExpense->expense_date;
            $by = $deposit->creator?->name ?? '-';
        @endphp
        <article class="mg-tr-ticket deposit" wire:key="deposit-{{ $deposit->id }}" data-text="{{ mb_strtolower($deposit->title.' '.$by) }}"
            data-kind="deposit" data-due="0" x-show="sale($el)" style="--i: {{ min($loop->index, 12) }}">
            <div class="face">
                @if ($canEdit)
                    <a class="open" href="{{ \App\Filament\Resources\TreasuryExpenseResource::getUrl('edit', ['record' => $deposit->treasury_expense_id]) }}" aria-label="تعديل إيداع {{ $deposit->title }}" title="تعديل"></a>
                @endif
                <header><em>إيداع</em><span>{{ $by }}</span></header>
                <h4>{{ $deposit->title }}</h4>
                <p class="amount"><bdi dir="ltr">{{ Treasury::money($deposit->amount) }}</bdi> <small>ج</small></p>
            </div>
            <div class="stub">
                <time datetime="{{ $day->toDateString() }}"><b>{{ $day->day }}</b>{{ $day->copy()->locale('ar')->monthName }}</time>
            </div>
        </article>
    @endforeach
</div>

@if ($letters->isEmpty() && $deposits->isEmpty())
    <p class="mg-tr-empty">مفيش دخل في {{ Treasury::monthLabel($current) }}.</p>
@else
    <p class="mg-tr-empty" x-show="noSale($el.parentElement)" x-cloak>مفيش بيعة بالشكل ده في الشهر. امسح البحث أو اختار «الكل».</p>
@endif
