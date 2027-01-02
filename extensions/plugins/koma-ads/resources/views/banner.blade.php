{{-- A sponsor's banner, as readers get it. --}}
<koma-banner style="display: block" @if ($counted) data-seen="{{ route('plugin.koma-ads.seen', $ad->id) }}" data-token="{{ csrf_token() }}" @endif>
    <small style="display: block; font-size: 11px; line-height: 1.6">Sponsored</small>
    <a href="{{ route('plugin.koma-ads.go', $ad->id) }}" target="_blank" rel="sponsored nofollow noopener" style="display: inline-block; max-width: 100%"><img src="{{ $ad->imageUrl() }}" alt="{{ $ad->alt }}" width="{{ $ad->image_width }}" height="{{ $ad->image_height }}" loading="lazy" decoding="async" style="display: block; max-width: 100%; height: auto"></a>
</koma-banner>
@if ($script)
<script>
    // Counts a view once half of a banner has been on screen for a second, and each banner once on a page.
    if (! customElements.get('koma-banner')) {
        const seen = new Set();

        customElements.define('koma-banner', class extends HTMLElement {
            connectedCallback() {
                const address = this.dataset.seen;
                let looks = 0;

                // Looks ten times a second, and starts over whenever there is nothing to see.
                const look = () => {
                    const image = this.querySelector('img');
                    looks = ! document.hidden && image?.complete && image.naturalWidth ? looks + 1 : 0;

                    if (seen.has(address)) {
                        this.disconnectedCallback();
                    } else if (looks > 10) {
                        const form = new FormData();
                        form.append('_token', this.dataset.token);
                        navigator.sendBeacon(address, form);
                        seen.add(address);
                    }
                };

                this.observer = new IntersectionObserver((changes) => {
                    clearInterval(this.timer);
                    looks = 0;
                    if (changes[changes.length - 1].intersectionRatio >= 0.5) {
                        this.timer = setInterval(look, 100);
                    }
                }, { threshold: 0.5 });
                this.observer.observe(this);
            }

            disconnectedCallback() {
                clearInterval(this.timer);
                this.observer.disconnect();
            }
        });
    }
</script>
@endif
