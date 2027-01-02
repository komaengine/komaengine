@php
    $button = 'rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma disabled:opacity-60';
    $day = fn (string $date) => \App\Support\Koma::formatDate(\Carbon\CarbonImmutable::parse($date, $timezone));
@endphp
<div class="flex flex-col gap-5">
    @include('koma-ads::advertising-off')

    <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[1fr_300px]">
        <section class="rounded-2xl border border-line bg-white p-5" aria-labelledby="koma-ads-list">
            <div class="flex flex-wrap items-center gap-3">
                <h2 id="koma-ads-list" class="font-display text-base font-extrabold">Your ads</h2>
                <a href="{{ route('admin.plugin.koma-ads.add') }}" class="ml-auto rounded-[8px] bg-koma px-3.5 py-2 text-[12.5px] font-bold text-white hover:bg-koma-hover">Add an ad</a>
                <a href="{{ route('admin.plugin.koma-ads.add-banner') }}" class="rounded-[8px] border border-line bg-white px-3.5 py-2 text-[12.5px] font-semibold hover:border-koma">Add a banner</a>
            </div>
            <p class="mt-1 text-[12.5px] leading-5 text-muted">Ads that share a place take turns at random.</p>

            {{-- Always here, so that screen readers announce what appears in it. --}}
            <div role="status">
                @if ($notice !== '')
                    <p class="mt-3 rounded-[9px] bg-[oklch(0.7_0.13_150_/_0.12)] px-3 py-2 text-[12.5px] font-semibold text-[oklch(0.38_0.1_150)]">{{ $notice }}</p>
                @endif
            </div>

            <ul class="mt-3 flex flex-col gap-1.5" data-testid="ads">
                @forelse ($ads as $ad)
                    @php
                        $state = $ad->state();
                        $edit = route('admin.plugin.koma-ads.'.($ad->isBanner() ? 'edit-banner' : 'edit'), $ad->id);
                        $total = $totals->get($ad->id);
                    @endphp
                    <li class="flex flex-wrap items-start gap-x-3 gap-y-2 rounded-[10px] border border-line-soft px-3 py-2.5" wire:key="koma-ad-{{ $ad->id }}">
                        <div class="min-w-[200px] flex-1">
                            <a href="{{ $edit }}" class="block truncate text-[13.5px] font-semibold hover:text-koma hover:underline">{{ $ad->name }}</a>
                            <p class="text-[12px] font-semibold leading-5 {{ $state === 'running' ? 'text-[oklch(0.38_0.1_150)]' : 'text-[#6d3329]' }}">{{ match ($state) {
                                'off' => 'Off',
                                'ended' => 'Ended on '.$day($ad->ends_on),
                                'scheduled' => 'Starts on '.$day($ad->starts_on).($ad->ends_on ? ', ends on '.$day($ad->ends_on) : ''),
                                'running' => 'Running'.($ad->ends_on ? ' until '.$day($ad->ends_on) : ''),
                            } }}</p>
                            <p class="mt-0.5 text-[12px] leading-5 text-muted">{{ $ad->places() }}{{ $ad->on_mature ? ' · Also on mature series' : '' }}</p>
                            @if ($ad->isBanner())
                                <p class="mt-0.5 text-[12px] leading-5 text-muted">Banner · <a href="{{ route('admin.plugin.koma-ads.counts', $ad->id) }}" class="font-semibold underline hover:text-koma">Views: {{ number_format($total->views ?? 0) }}, clicks: {{ number_format($total->clicks ?? 0) }}<span class="sr-only"> for {{ $ad->name }}</span></a></p>
                            @endif
                            @if ($ad->writesTooLate())
                                <p class="mt-0.5 text-[12px] leading-5 text-[#6d3329]">This code uses <code class="font-mono text-[11px]">document.write()</code>, which does nothing above or between the reader's pages. Ask your network for asynchronous code, or choose other places.</p>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <button type="button" wire:click="turn({{ $ad->id }}, {{ $ad->enabled ? 'false' : 'true' }})" wire:loading.attr="disabled" aria-label="Turn {{ $ad->enabled ? 'off' : 'on' }} {{ $ad->name }}" class="{{ $button }}">Turn {{ $ad->enabled ? 'off' : 'on' }}</button>
                            <a href="{{ $edit }}" aria-label="Edit {{ $ad->name }}" class="{{ $button }}">Edit</a>
                            <button type="button" wire:click="delete({{ $ad->id }})" wire:confirm="Delete this {{ $ad->isBanner() ? 'banner, its image, and its counts' : 'ad and its code' }}? This cannot be undone." wire:loading.attr="disabled" aria-label="Delete {{ $ad->name }}" class="{{ $button }}">Delete</button>
                        </div>
                    </li>
                @empty
                    <li class="py-8 text-center text-[13.5px] text-muted">No ads yet. Add one with the code your ad network gave you, or a banner for a sponsor of your own.</li>
                @endforelse
            </ul>
        </section>

        <div class="flex flex-col gap-5">
            <section class="rounded-2xl border border-line bg-white p-[18px]" aria-labelledby="koma-ads-staff">
                <h2 id="koma-ads-staff" class="mb-3.5 font-display text-[15px] font-extrabold">Your team</h2>
                <label class="flex cursor-pointer items-center justify-between gap-4 rounded-[10px] border border-line bg-[#faf8f6] px-4 py-3">
                    <span class="text-[13.5px] font-bold">Show ads to your team</span>
                    <input type="checkbox" wire:model.live="showToStaff" aria-describedby="koma-ads-staff-help" class="h-5 w-5 shrink-0 rounded accent-koma">
                </label>
                <p id="koma-ads-staff-help" class="mt-3 text-[12.5px] leading-5 text-muted">While this is off, nobody who can open this admin area sees ads, so ad code never runs in a browser that can change your site. Open your site in a private window to check your ads.</p>
            </section>

            @include('koma-ads::good-to-know')
        </div>
    </div>
</div>
