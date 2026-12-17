{{-- The balance counts from its last value to the new one. Without motion (or script) the number is simply there. --}}
@script
<script>
    const still = window.matchMedia('(prefers-reduced-motion: reduce)');
    let last = 0;

    const run = () => {
        const el = $wire.$el.querySelector('[data-count]');
        if (! el) return;

        const to = parseFloat(el.dataset.count);
        const from = last;
        if (to === from) return;
        last = to;
        if (still.matches || document.hidden) return;

        const text = el.textContent;
        const start = performance.now();
        const step = (now) => {
            if (parseFloat(el.dataset.count) !== to) return;
            const t = Math.min(1, (now - start) / 900);
            el.textContent = t < 1 ? Math.round(from + (to - from) * (1 - Math.pow(1 - t, 4))).toLocaleString('en-US') : text;
            if (t < 1) requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    };

    run();
    Livewire.hook('commit', ({ component, succeed }) => {
        if (component.id === $wire.$id) succeed(() => queueMicrotask(run));
    });
</script>
@endscript
