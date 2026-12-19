{{--
    The month's spending: where the money went (the biggest items, a click filters by one),
    then every day is a printed cash-register receipt with a torn edge.
    Runs inside show.blade.php's x-data (q, hit()).
--}}
@php
    use App\Filament\Resources\TreasuryExpenseResource as Resource;
    use App\Support\Treasury;

    $allItems = $expenses->flatMap(fn ($expense) => $expense->items);
    $spent = (float) $allItems->sum('amount');
    $top = $allItems
        // by category; what was typed by hand («أخرى» and older items) goes by its text
        ->groupBy(fn ($item) => $item->category && $item->category !== 'other' ? \App\Models\TreasuryExpenseItem::CATEGORIES[$item->category] ?? $item->category : trim((string) $item->expense_item))
        ->map(fn ($group, $name) => ['name' => $name, 'sum' => (float) $group->sum('amount'), 'count' => $group->count()])
        ->filter(fn ($row) => $row['name'] !== '' && $row['sum'] > 0)
        ->sortByDesc('sum')
        ->take(5)
        ->values();
    $topMax = $top->max('sum') ?: 1;
    $biggest = $allItems->sortByDesc('amount')->first();
    $daysCount = $expenses->count();
@endphp

@if ($spent > 0)
    <div class="mg-tr-where">
        <div class="mg-tr-where-top">
            <h4>فين راحت الفلوس؟</h4>
            <ol>
                @foreach ($top as $row)
                    <li style="--w: {{ round($row['sum'] / $topMax, 4) }}; --i: {{ $loop->index }}">
                        <button type="button" x-on:click="q = q === @js(mb_strtolower($row['name'])) ? '' : @js(mb_strtolower($row['name']))"
                            x-bind:aria-pressed="q === @js(mb_strtolower($row['name']))" aria-pressed="false" title="اعرض «{{ $row['name'] }}» بس">
                            <span class="name">{{ $row['name'] }} @if ($row['count'] > 1)<small>× {{ $row['count'] }}</small>@endif</span>
                            <span class="bar"><i></i></span>
                            <b><bdi dir="ltr">{{ Treasury::money($row['sum']) }}</bdi></b>
                            <small class="pct">{{ round($row['sum'] / $spent * 100) }}%</small>
                        </button>
                    </li>
                @endforeach
            </ol>
        </div>
        <dl class="mg-tr-where-facts">
            <div><dt>اتصرف في</dt><dd><b>{{ $daysCount }}</b> {{ $daysCount === 1 ? 'يوم' : ($daysCount <= 10 ? 'أيام' : 'يوم') }}</dd></div>
            <div><dt>متوسط اليوم</dt><dd><b><bdi dir="ltr">{{ Treasury::money(round($spent / max($daysCount, 1))) }}</bdi></b> ج</dd></div>
            @if ($biggest)
                <div><dt>أكبر بند</dt><dd><b><bdi dir="ltr">{{ Treasury::money($biggest->amount) }}</bdi></b> ج <span>{{ $biggest->expense_item }}</span></dd></div>
            @endif
        </dl>
    </div>
@endif

<div class="mg-tr-receipts">
    @forelse ($expenses as $expense)
        @php $dayText = mb_strtolower($expense->items->pluck('expense_item')->implode(' ').' '.$expense->items->map(fn ($item) => $item->creator?->name ?? $expense->staff?->name)->implode(' ')); @endphp
        <article class="mg-tr-receipt" wire:key="expense-{{ $expense->id }}" data-text="{{ $dayText }}" x-show="hit($el.dataset.text)" style="--i: {{ min($loop->index, 10) }}">
            <header>
                <time datetime="{{ $expense->expense_date->toDateString() }}">
                    <b>{{ $expense->expense_date->day }}</b>
                    <span>{{ $expense->expense_date->copy()->locale('ar')->dayName }}<small>{{ Treasury::monthLabel($current) }}</small></span>
                </time>
                @if ($canEdit)
                    <a href="{{ Resource::getUrl('edit', ['record' => $expense]) }}" title="تعديل صرف يوم {{ $expense->expense_date->format('d/m') }}"><x-heroicon-m-pencil-square /> تعديل</a>
                @endif
            </header>

            <ul>
                @foreach ($expense->items as $item)
                    @php $by = $item->creator?->name ?? $expense->staff?->name ?? '-'; @endphp
                    <li wire:key="item-{{ $item->id }}" data-text="{{ mb_strtolower($item->expense_item.' '.$by) }}" x-show="hit($el.dataset.text)">
                        <p class="line">
                            <strong>{{ $item->expense_item }}</strong>
                            <i aria-hidden="true"></i>
                            <b><bdi dir="ltr">{{ Treasury::money($item->amount) }}</bdi></b>
                        </p>
                        <p class="meta">
                            {{ $by }} · <time dir="ltr" title="{{ $item->created_at?->format('Y-m-d h:i A') }}">{{ $item->created_at?->format('h:i A') }}</time>
                            @unless (Resource::canCurrentUserControlItem($item))
                                <em title="لا يمكن تعديله أو حذفه إلا بواسطة صاحبه أو الإدارة"><x-heroicon-m-lock-closed /> مقفول</em>
                            @endunless
                        </p>
                    </li>
                @endforeach
            </ul>

            <footer>
                <span>إجمالي اليوم <small>{{ $expense->items->count() }} {{ $expense->items->count() === 1 ? 'بند' : 'بنود' }}</small></span>
                <b><bdi dir="ltr">{{ Treasury::money($expense->total_amount) }}</bdi> <small>ج</small></b>
            </footer>
        </article>
    @empty
        <p class="mg-tr-empty">مفيش صرف في {{ Treasury::monthLabel($current) }}.</p>
    @endforelse
</div>
<p class="mg-tr-empty" x-show="none($el.parentElement)" x-cloak>مفيش بند صرف بالاسم ده في الشهر. جرّب تاب «الدخل» أو شهر تاني.</p>
