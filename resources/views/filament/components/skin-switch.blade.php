{{-- Orange-on-black (the default) or the earlier blue. Kept per device in localStorage;
     the colours are in public/css/filament/admin/palette.css, the head script is in AdminPanelProvider --}}
<button type="button" class="mg-skin" role="switch" aria-checked="false" aria-label="الثيم الأزرق" title="بدّل بين البرتقالي والأزرق">
    <i class="goal"></i><i class="trail"></i><i class="rider"></i>
</button>
@once
    <script>
        (function () {
            var root = document.documentElement;
            function sync() {
                var blue = root.dataset.mgSkin === 'blue';
                document.querySelectorAll('.mg-skin').forEach(function (b) { b.setAttribute('aria-checked', blue); });
            }
            function apply() {
                if (root.dataset.mgSkin === 'blue') { delete root.dataset.mgSkin; } else { root.dataset.mgSkin = 'blue'; }
                try { localStorage.setItem('mg-skin', root.dataset.mgSkin || 'orange'); } catch (e) {}
                sync();
            }
            document.addEventListener('click', function (e) {
                var b = e.target.closest && e.target.closest('.mg-skin');
                if (! b) return;
                if (! document.startViewTransition || matchMedia('(prefers-reduced-motion: reduce)').matches) return apply();
                // the new skin opens as a circle from the button
                var r = b.getBoundingClientRect(), x = r.left + r.width / 2, y = r.top + r.height / 2;
                root.style.setProperty('--mg-x', x + 'px');
                root.style.setProperty('--mg-y', y + 'px');
                root.style.setProperty('--mg-r', Math.hypot(Math.max(x, innerWidth - x), Math.max(y, innerHeight - y)) + 'px');
                root.classList.add('mg-skinning');
                var done = false, move = document.startViewTransition(function () { done = true; apply(); });
                move.ready.catch(function () {}); // skipped: the colours still change
                move.finished.finally(function () { root.classList.remove('mg-skinning'); });
                // a slow or hidden page must not hold the change back
                setTimeout(function () { if (! done) move.skipTransition(); }, 400);
            });
            sync();
            document.addEventListener('DOMContentLoaded', sync);
        })();
    </script>
@endonce
