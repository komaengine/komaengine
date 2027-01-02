<div class="flex flex-col gap-5">
    <section class="rounded-2xl border border-line bg-white p-5" aria-labelledby="koma-ad-counts">
        <div class="flex flex-wrap items-center gap-3">
            <h2 id="koma-ad-counts" class="min-w-0 font-display text-base font-extrabold">{{ $banner->name }}</h2>
            <div class="ml-auto flex flex-wrap gap-2">
                <button type="button" wire:click="download" wire:loading.attr="disabled" @disabled($days->isEmpty()) class="rounded-[8px] bg-koma px-3.5 py-2 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:opacity-60">Download CSV</button>
                <a href="{{ route('admin.plugin.koma-ads.ads') }}" class="rounded-[8px] border border-line bg-white px-3.5 py-2 text-[12.5px] font-semibold hover:border-koma">Back to all ads</a>
            </div>
        </div>
        <img src="{{ $banner->imageUrl() }}" alt="{{ $banner->alt }}" width="{{ $banner->image_width }}" height="{{ $banner->image_height }}" style="max-height: 16rem;" class="mt-3 block w-auto max-w-full rounded-[10px] border border-line">

        <dl class="mt-4 flex flex-wrap gap-4">
            @foreach (['Views' => $days->sum('views'), 'Clicks' => $days->sum('clicks')] as $what => $total)
                <div class="min-w-[104px] rounded-[10px] bg-paper p-3.5">
                    <dt class="text-[12.5px] font-bold text-muted">{{ $what }}</dt>
                    <dd class="font-display text-2xl font-extrabold" data-testid="{{ strtolower($what) }}">{{ number_format($total) }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-[12.5px] leading-5 text-muted"><strong>These counts are approximate.</strong> A view is counted when at least half of the banner has been on screen for a second, once each time a page is opened. Views leave out readers who block scripts. Your team is not counted while signed in. Robots, and readers who open the same page many times, can add to both.</p>
    </section>

    <section class="rounded-2xl border border-line bg-white p-5" aria-labelledby="koma-ad-days">
        <h2 id="koma-ad-days" class="font-display text-base font-extrabold">By day</h2>
        @if ($days->isEmpty())
            <p class="mt-3 text-[13.5px] text-muted">No views or clicks yet.</p>
        @else
            <p class="mt-1 text-[12.5px] leading-5 text-muted">In {{ $timezone }} time. Days without views or clicks are left out.</p>
            <table class="mt-3 w-full text-left text-[13px]" data-testid="days">
                <thead>
                    <tr class="border-b border-line text-[12px] text-muted">
                        <th scope="col" class="py-2 font-bold">Day</th>
                        <th scope="col" class="py-2 text-right font-bold">Views</th>
                        <th scope="col" class="py-2 text-right font-bold">Clicks</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($days as $day)
                        <tr class="border-b border-line-soft">
                            <th scope="row" class="py-2 font-semibold">{{ \App\Support\Koma::formatDate(\Carbon\CarbonImmutable::parse($day->day, $timezone)) }}</th>
                            <td class="py-2 text-right">{{ number_format($day->views) }}</td>
                            <td class="py-2 text-right">{{ number_format($day->clicks) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
</div>
