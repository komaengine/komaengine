<div class="flex flex-col gap-5">
    @if ($currency === null)
        <div class="border-l-2 border-koma bg-koma-soft px-3 py-2.5 text-[12px] text-[#6d3329]">
            <div class="font-bold">No currency yet</div>
            <div class="mt-0.5">Choose the site currency in <a href="{{ route('admin.plugin.premium-chapters.settings') }}" class="font-bold text-koma hover:underline">Premium Chapters → Settings</a> before setting prices.</div>
        </div>
    @endif

    @if (! $hasSeries)
        <div class="rounded-2xl border border-line bg-white p-5 text-sm text-faint">No series yet.</div>
    @else
        <div class="rounded-2xl border border-line bg-white p-3.5">
            <label for="premium-chapters-series-search" class="mb-1.5 block text-[12.5px] font-bold">Find a series</label>
            <div class="relative max-w-[420px]">
                <input id="premium-chapters-series-search" type="search" wire:model.live.debounce.300ms="seriesSearch" placeholder="Type part of a title…" autocomplete="off"
                       class="h-10 w-full rounded-[9px] border border-line bg-white pl-9 pr-3 text-[13px] outline-none focus:border-koma">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" class="pointer-events-none absolute left-3 top-3 text-faint" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
            </div>

            @if (trim($seriesSearch) !== '')
                @if ($matches->isEmpty())
                    <p class="mt-3 text-[12.5px] text-faint">No series title contains “{{ trim($seriesSearch) }}”.</p>
                @else
                    <ul class="mt-3 max-w-[420px] divide-y divide-line rounded-[9px] border border-line">
                        @foreach ($matches as $match)
                            <li wire:key="premium-chapters-match-{{ $match->id }}">
                                <button type="button" wire:click="selectSeries({{ $match->id }})" @class([
                                    'block w-full truncate px-3 py-2 text-left text-[13px] hover:bg-koma-soft',
                                    'font-bold text-koma' => $match->id === $selected?->id,
                                ])>{{ $match->title }}</button>
                            </li>
                        @endforeach
                    </ul>
                    @if ($matches->count() === \KomaEngine\PremiumChapters\Admin\PricingPage::SEARCH_RESULTS)
                        <p class="mt-1.5 text-[11.5px] text-faint">Showing the first {{ $matches->count() }} titles. Type more to narrow it down.</p>
                    @endif
                @endif
            @endif
        </div>

        @if ($selected === null)
            <div class="rounded-2xl border border-line bg-white p-5 text-sm text-faint">Find a series to price its chapters.</div>
        @else
        <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[1fr_300px]">
            <div class="rounded-2xl border border-line bg-white p-5">
                <h2 class="font-display text-base font-extrabold">{{ $selected->title }}</h2>
                <p class="mt-1 mb-3 text-[12px] text-muted">
                    <strong>Price</strong> is the series price, free, or the chapter's own price.
                    <strong>Free from</strong> is the day the chapter opens to every reader; early access fills it in when a paid chapter is published. Empty it to keep a published chapter paid.
                </p>

                @forelse ($list as $chapter)
                    @php($field = 'chapters.'.$chapter->id)
                    <form wire:submit="saveChapter({{ $chapter->id }})" class="border-b border-line py-3 last:border-b-0" wire:key="premium-chapters-chapter-{{ $chapter->id }}">
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="min-w-0 flex-1">
                                <div class="text-[13.5px] font-bold">
                                    Chapter {{ $chapter->displayNumber() }}@if ($chapter->title) · {{ $chapter->title }}@endif
                                </div>
                                <div class="text-[11.5px] text-faint">{{ $summaries[$chapter->id] }}</div>
                            </div>

                            <div>
                                <label for="premium-chapters-mode-{{ $chapter->id }}" class="mb-1 block text-[11.5px] font-bold">Price</label>
                                <select id="premium-chapters-mode-{{ $chapter->id }}" wire:model.live="{{ $field }}.mode" class="h-10 rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                                    <option value="series">Series price</option>
                                    <option value="free">Free</option>
                                    <option value="price">Own price</option>
                                </select>
                            </div>

                            @if (($chapters[$chapter->id]['mode'] ?? null) === 'price')
                                <div>
                                    <label for="premium-chapters-price-{{ $chapter->id }}" class="mb-1 block text-[11.5px] font-bold">Own price{{ $currency ? ' in '.strtoupper($currency) : '' }}</label>
                                    <input id="premium-chapters-price-{{ $chapter->id }}" type="text" inputmode="decimal" wire:model="{{ $field }}.price" placeholder="{{ $decimals === 0 ? '500' : '4.99' }}" class="h-10 w-32 rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                                </div>
                            @endif

                            <div>
                                <label for="premium-chapters-free-from-{{ $chapter->id }}" class="mb-1 block text-[11.5px] font-bold">Free from</label>
                                <input id="premium-chapters-free-from-{{ $chapter->id }}" type="date" wire:model="{{ $field }}.free_from" class="h-10 rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                            </div>

                            <button type="submit" wire:loading.attr="disabled" wire:target="saveChapter({{ $chapter->id }})" class="h-10 border border-line bg-white px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma">Save</button>
                        </div>
                        @if (($saved['target'] ?? null) === 'chapter-'.$chapter->id)
                            <p role="status" class="mt-1.5 text-[12px] font-semibold text-[oklch(0.4_0.12_150)]">{{ $saved['message'] }}</p>
                        @endif
                        @error($field.'.mode') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
                        @error($field.'.price') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
                        @error($field.'.free_from') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
                    </form>
                @empty
                    <p class="py-6 text-sm text-faint">This series has no chapters yet.</p>
                @endforelse

                @if ($list->hasPages())
                    <div class="mt-4">{{ $list->links() }}</div>
                @endif
            </div>

            <div class="rounded-2xl border border-line bg-white p-[18px]">
                <h2 class="mb-3.5 font-display text-[15px] font-extrabold">Series defaults</h2>
                <form wire:submit="saveSeries" class="flex flex-col gap-3">
                    <div>
                        <label for="premium-chapters-series-price" class="mb-1.5 block text-[12.5px] font-bold">Chapter price{{ $currency ? ' in '.strtoupper($currency) : '' }}</label>
                        <input id="premium-chapters-series-price" type="text" inputmode="decimal" wire:model="seriesPrice" placeholder="{{ $decimals === 0 ? '500' : '4.99' }}" class="h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                        <p class="mt-1.5 text-[11.5px] text-faint">Leave empty to keep chapters free unless they have their own price.</p>
                        @error('seriesPrice') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="premium-chapters-early-access" class="mb-1.5 block text-[12.5px] font-bold">Early access, in days</label>
                        <input id="premium-chapters-early-access" type="number" min="0" max="3650" wire:model="earlyAccessDays" class="h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                        <p class="mt-1.5 text-[11.5px] text-faint">A paid chapter becomes free this many days after it is published, unless it has its own date. Leave empty to keep it paid.</p>
                        @error('earlyAccessDays') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
                    </div>
                    @if (($saved['target'] ?? null) === 'series')
                        <p role="status" class="text-[12.5px] font-semibold text-[oklch(0.4_0.12_150)]">{{ $saved['message'] }}</p>
                    @endif
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveSeries" class="rounded-[10px] bg-koma py-2.5 text-[13.5px] font-bold text-white hover:bg-koma-hover">Save defaults</button>
                </form>
                <p class="mt-4 text-[12.5px] text-muted">A priced chapter is locked for readers until they buy it or it becomes free. Staff who edit series read every chapter.</p>
            </div>
        </div>
        @endif
    @endif
</div>
