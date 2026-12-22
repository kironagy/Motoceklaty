{{--
    Owner 2026-11-29: a big upload (an income proof video) shows a bar with how much went up, in %.
    FilePond fires FilePond:processfileprogress on its root for every chunk Livewire sends; the bar sits
    on that file's row and goes when the upload ends, fails or the file is removed.
--}}
<style>
    .mg-up { position: absolute; inset-inline: 0; bottom: 0; z-index: 5; padding: 6px 10px 8px; pointer-events: none;
        background: linear-gradient(to top, rgb(var(--k-shade) / .85), rgb(var(--k-shade) / 0)); border-radius: 0 0 .5em .5em; }
    .mg-up-txt { display: flex; justify-content: space-between; color: #fff; font-size: 12px; font-weight: 800; margin-bottom: 4px; }
    .mg-up-track { height: 8px; border-radius: 99px; background: rgba(255, 255, 255, .25); overflow: hidden; }
    .mg-up-fill { height: 100%; width: 0; border-radius: 99px; background: linear-gradient(90deg, rgb(var(--k-hot)), rgb(var(--k-brand))); transition: width .2s; }
</style>
<script>
    (() => {
        const row = (e) => e.detail?.file && document.getElementById('filepond--item-' + e.detail.file.id)
        const size = (b) => b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'

        document.addEventListener('FilePond:processfileprogress', (e) => {
            const item = row(e)
            if (! item) return
            let bar = item.querySelector('.mg-up')
            if (! bar) {
                bar = document.createElement('div')
                bar.className = 'mg-up'
                bar.innerHTML = '<div class="mg-up-txt"><span>جاري الرفع</span><b></b></div><div class="mg-up-track"><div class="mg-up-fill"></div></div>'
                item.appendChild(bar)
            }
            const pct = Math.min(100, Math.round((e.detail.progress || 0) * 100))
            const total = e.detail.file.fileSize || 0
            bar.querySelector('b').textContent = pct + '%' + (total ? ' - ' + size(total * pct / 100) + ' من ' + size(total) : '')
            bar.querySelector('.mg-up-fill').style.width = pct + '%'
        })

        const done = (e) => row(e)?.querySelector('.mg-up')?.remove()
        ;['processfile', 'processfileabort', 'processfilerevert', 'removefile', 'error'].forEach((t) => document.addEventListener('FilePond:' + t, done))
    })()
</script>
