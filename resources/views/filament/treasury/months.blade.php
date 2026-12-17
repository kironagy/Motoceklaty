{{-- The month picker: one tap per month, only months that have money. --}}
<nav class="mg-tr-months" aria-label="اختيار الشهر">
    @foreach ($months as $option)
        @php $on = $option->isSameMonth($current); @endphp
        <button type="button" wire:key="month-{{ $option->format('Y-m') }}" wire:click="$set('month', '{{ $option->format('Y-m') }}')"
            @class(['mg-tr-month', 'on' => $on]) @if ($on) aria-current="true" @endif>
            <b>{{ $option->copy()->locale('ar')->monthName }}</b>
            <small>{{ $option->year }}</small>
        </button>
    @endforeach
</nav>
