{{--
    The vault: the month's balance next to a safe's dial. The dial's lit arc is how much of the
    income was spent. Then the sum in one line: income - expenses = balance.
    Takes: $title, $label, $sum (income, expenses, remaining, sales, items, balance), $slot for the action.
--}}
@php
    use App\Support\Treasury;

    $spentShare = $sum['income'] > 0 ? $sum['expenses'] / $sum['income'] : ($sum['expenses'] > 0 ? 1 : 0);
    $arc = round(min(1, $spentShare) * 100, 1);
    $percent = $spentShare > 0 && $spentShare < .01 ? 'أقل من 1%' : number_format($spentShare * 100).'%';
@endphp
<section class="mg-tr-hero {{ $sum['balance'] < 0 ? 'is-minus' : '' }}">
    <div class="mg-tr-dial" role="img" aria-label="اتصرف {{ $percent }} من الدخل">
        <svg viewBox="0 0 200 200" aria-hidden="true">
            <circle class="rim" cx="100" cy="100" r="94" />
            <g class="ticks">
                @for ($i = 0; $i < 60; $i++)
                    <line x1="100" x2="100" y1="11" y2="{{ $i % 5 ? 16 : 21 }}" transform="rotate({{ $i * 6 }} 100 100)" />
                @endfor
            </g>
            <circle class="track" cx="100" cy="100" r="70" pathLength="100" />
            @if ($arc > 0)
                <circle class="spent" cx="100" cy="100" r="70" pathLength="100" stroke-dasharray="{{ $arc }} 100" transform="rotate(-90 100 100)" />
            @endif
            <g class="wheel">
                @foreach ([0, 72, 144, 216, 288] as $angle)
                    <g transform="rotate({{ $angle }} 100 100)"><line x1="100" y1="64" x2="100" y2="52" /><circle cx="100" cy="49" r="5" /></g>
                @endforeach
            </g>
            <circle class="hub" cx="100" cy="100" r="38" />
        </svg>
        <div><strong>{{ $percent }}</strong><span>اتصرف</span></div>
    </div>

    <div class="mg-tr-main">
        <p class="mg-tr-label">{{ $label }}</p>
        <p class="mg-tr-balance"><bdi dir="ltr" data-count="{{ $sum['balance'] }}">{{ Treasury::money($sum['balance']) }}</bdi> <small>ج</small></p>
        <dl class="mg-tr-sum">
            <div class="in"><dt>دخل</dt><dd><bdi dir="ltr">{{ Treasury::money($sum['income']) }}</bdi></dd><span>{{ $sum['sales'] }} بيعة@if ($sum['deposits'] > 0) · إيداع <bdi dir="ltr">{{ Treasury::money($sum['deposits']) }}</bdi>@endif</span></div>
            <i aria-hidden="true">−</i>
            <div class="out"><dt>صرف</dt><dd><bdi dir="ltr">{{ Treasury::money($sum['expenses']) }}</bdi></dd><span>{{ $sum['items'] }} بند</span></div>
            <div class="due"><dt>لسه عند العملاء</dt><dd><bdi dir="ltr">{{ Treasury::money($sum['remaining']) }}</bdi></dd><span>مش محسوب في الرصيد</span></div>
        </dl>
    </div>

    @isset($action)
        <div class="mg-tr-hero-action">{{ $action }}</div>
    @endisset
</section>
