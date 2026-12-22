{{-- The login page is the showroom at dusk (owner 2026-12-22): its lights come on, a bike rolls in, and
     its headlight grows as the two fields fill until it lights the form.
     Decorative: the form works without it. Styles: public/css/filament/admin/ignition.css --}}
@php
    $merchant = \App\Support\Merchants\MerchantTenancy::current();
    $v = '?v=2';
@endphp
<div @class(['mg-scene', 'is-merchant' => $merchant]) aria-hidden="true">
    @unless ($merchant)
        {{-- our own sign is on the building, so other showrooms get the light without the picture --}}
        <div class="mg-scene-room" style="--o: url('{{ asset('images/login/showroom-orange.webp').$v }}'); --b: url('{{ asset('images/login/showroom-blue.webp').$v }}')"></div>
    @endunless
    <div class="mg-scene-shade"></div>
    <div class="mg-scene-bike" style="--o: url('{{ asset('images/login/bike-orange.webp').$v }}'); --b: url('{{ asset('images/login/bike-blue.webp').$v }}')">
        <i class="wet"></i>
        <i class="floor"></i>
        <i class="body"></i>
        <i class="beam"></i>
        <i class="lamp"></i>
    </div>
</div>
<div class="mg-login-bar">
    @if ($merchant)
        <img class="mg-login-logo" src="{{ filament()->getDarkModeBrandLogo() ?? filament()->getBrandLogo() }}" alt="{{ filament()->getBrandName() }}">
    @else
        <img class="mg-login-logo mg-logo-orange" src="{{ asset('images/motogate-orange-on-dark.png') }}" alt="MotoGate">
        <img class="mg-login-logo mg-logo-blue" src="{{ asset('images/motogate-blue-on-dark.png') }}" alt="MotoGate">
    @endif
    @include('filament.components.skin-switch')
</div>
<script>
    (function () {
        var scene = document.querySelector('.mg-scene'), going = false, timer;
        function filled(type) {
            var i = document.querySelector('.fi-simple-main input[id$="' + type + '"]');
            try { return !! i && (i.value !== '' || i.matches(':-webkit-autofill')); } catch (x) { return !! i && i.value !== ''; }
        }
        function settle() {
            if (! going) scene.style.setProperty('--lit', [.3, .62, 1][(filled('email') ? 1 : 0) + (filled('password') ? 1 : 0)]);
        }
        document.addEventListener('input', settle);
        document.addEventListener('submit', function (e) {
            if (! e.target.closest('.fi-simple-main')) return;
            going = true;
            scene.classList.add('go');
            clearTimeout(timer);
            // still here: the login was refused, so the bike settles back
            timer = setTimeout(function () { going = false; scene.classList.remove('go'); settle(); }, 2600);
        }, true);
        settle();
        setInterval(settle, 1200); // a password manager fills the fields without an event
        if (matchMedia('(hover: hover) and (prefers-reduced-motion: no-preference)').matches) {
            addEventListener('pointermove', function (e) {
                scene.style.setProperty('--px', (e.clientX / innerWidth - .5).toFixed(3));
            }, { passive: true });
        }
    })();
</script>
