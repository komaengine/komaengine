@php
    $time = fn ($at) => \App\Support\Koma::formatDateTime($at);
    $button = 'rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma disabled:opacity-60';
@endphp
<div class="rounded-2xl border border-line bg-white p-[22px]">
    <h2 class="font-display text-base font-extrabold">Chapters from your uploaders</h2>
    <p class="mt-1 max-w-2xl text-[12.5px] leading-5 text-muted">Preview a chapter, then approve it or return it with a note. Its uploader cannot change it while it waits.</p>

    @unless ($reviewIsOn)
        <p class="mt-3 rounded-[9px] bg-paper px-3 py-2 text-[12.5px] leading-5" data-testid="review-off">
            <strong>Review before publish is off</strong>, so uploaders publish new chapters themselves. Chapters listed here still need your decision.
            @can('manage_settings') <a href="{{ route('admin.settings', ['tab' => 'publishing']) }}" class="font-semibold text-koma underline">Open the setting</a> @endcan
        </p>
    @endunless

    <div class="mt-4 flex gap-2" role="group" aria-label="Show">
        @foreach (['waiting' => 'Waiting', 'returned' => 'Returned'] as $value => $label)
            <button type="button" wire:click="$set('tab', '{{ $value }}')" aria-pressed="{{ $tab === $value ? 'true' : 'false' }}"
                    @class([
                        'rounded-[9px] border px-3.5 py-2 text-[13px] font-bold',
                        'border-koma bg-koma-soft text-[#6d3329]' => $tab === $value,
                        'border-line text-muted hover:border-koma' => $tab !== $value,
                    ])>{{ $label }} <span class="ml-1 tabular-nums">{{ $counts[$value] }}</span></button>
        @endforeach
    </div>

    {{-- Always here, so screen readers announce what appears in it. A decision
         removes the button that made it, so this takes the focus. --}}
    <div tabindex="-1" x-data x-on:review-waiting.window="$nextTick(() => $el.focus())" class="text-[12.5px] outline-none">
        <div role="status">
            @if ($notice)
                <p data-testid="review-notice" class="mt-3 rounded-[9px] bg-[oklch(0.7_0.13_150_/_0.12)] px-3 py-2 font-semibold text-[oklch(0.38_0.1_150)]">{{ $notice }}</p>
            @endif
        </div>
        <div role="alert">
            @if ($problems)
                <div data-testid="review-problems" class="mt-3 rounded-[9px] bg-koma-soft px-3 py-2 text-[#6d3329]">
                    @if ($notice || count($problems) > 1)
                        <p class="font-bold">Not approved</p>
                    @endif
                    <ul>
                        @foreach ($problems as $problem) <li>{{ $problem }}</li> @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>

    @if ($tab === 'waiting' && $chapters->isNotEmpty())
        <form wire:submit="approveSelected" class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 rounded-[10px] bg-paper px-3 py-2.5" data-testid="review-bulk">
            <label class="flex items-center gap-2 text-[12.5px] font-semibold">
                <input type="checkbox"
                       x-bind:checked="$wire.selected.length === {{ $chapters->count() }}"
                       x-on:change="$wire.selected = $event.target.checked ? @js($chapters->pluck('id')->map(fn ($id) => (string) $id)->all()) : []"
                       class="h-4 w-4 rounded text-koma">
                Select all{{ $chapters->hasPages() ? ' on this page' : '' }}
            </label>
            <label class="flex items-center gap-2 text-[12.5px] font-semibold sm:ml-auto">
                Publish
                <select wire:model="selectedWhen" class="h-8 rounded-[8px] border border-line bg-white px-2 text-[12.5px] outline-none focus:border-koma">
                    <option value="requested">at the time each asked for</option>
                    <option value="now">now</option>
                </select>
            </label>
            <button type="submit" wire:loading.attr="disabled" class="rounded-[8px] border border-line bg-white px-3 py-1.5 text-[12.5px] font-bold hover:border-koma hover:text-koma disabled:opacity-60">Approve selected (<span x-text="$wire.selected.length">{{ count($selected) }}</span>)</button>
            <p class="basis-full text-[12px] text-muted">A chapter without a time, or whose time has passed, is published now.</p>
            @error('selected') <p class="basis-full text-[12px] font-semibold text-[#9a382d]">{{ $message }}</p> @enderror
        </form>
    @endif

    <ul class="mt-3 flex flex-col gap-1.5" data-testid="review-queue">
        @forelse ($chapters as $chapter)
            @php
                $named = $chapter->fullName();
                $isOpen = $deciding === $chapter->id;
                $asked = $chapter->review_publish_at;
            @endphp
            <li class="flex flex-wrap items-start gap-x-3 gap-y-2 rounded-[10px] border border-line-soft px-3 py-2.5" wire:key="review-{{ $chapter->id }}">
                @if ($tab === 'waiting')
                    <input type="checkbox" wire:model="selected" value="{{ $chapter->id }}" aria-label="Select {{ $named }}" class="mt-0.5 h-4 w-4 rounded text-koma">
                @endif
                <div class="min-w-[200px] flex-1">
                    <a href="{{ route('admin.series.edit', $chapter->series) }}" class="block truncate text-[13.5px] font-semibold hover:text-koma hover:underline">{{ $chapter->series->title }}</a>
                    <p class="truncate text-[12.5px]">{{ $chapter->label() }}</p>
                    <p class="mt-0.5 text-[12px] leading-5 text-muted">
                        {{ $chapter->pages_count === 1 ? '1 page' : $chapter->pages_count.' pages' }}
                        · {{ $chapter->uploader?->name ?? 'Former member' }}
                        @if ($tab === 'waiting')
                            · Sent <time datetime="{{ $chapter->review_submitted_at->toAtomString() }}" title="{{ $time($chapter->review_submitted_at) }}">{{ \App\Support\Koma::timeAgo($chapter->review_submitted_at) }}</time>
                        @elseif ($chapter->lastReturn)
                            · Returned <time datetime="{{ $chapter->lastReturn->created_at->toAtomString() }}" title="{{ $time($chapter->lastReturn->created_at) }}">{{ \App\Support\Koma::timeAgo($chapter->lastReturn->created_at) }}</time>
                        @endif
                        @unless ($chapter->series->is_public) · Private series @endunless
                    </p>
                    @if ($asked && $tab === 'waiting')
                        <p class="text-[12px] font-semibold leading-5 {{ $asked->isFuture() ? 'text-[oklch(0.42_0.12_245)]' : 'text-[#6d3329]' }}">Asked for {{ $time($asked) }}{{ $asked->isFuture() ? '' : ', which has passed' }}</p>
                    @endif
                </div>
                <div class="flex flex-wrap gap-1.5">
                    <a href="{{ route('admin.series.chapters.preview', [$chapter->series, $chapter]) }}" target="_blank" rel="noopener" aria-label="Preview {{ $named }}" class="{{ $button }}">Preview</a>
                    @if ($tab === 'waiting')
                        <button type="button" wire:click="decide({{ $chapter->id }}, 'approve')" wire:loading.attr="disabled" aria-expanded="{{ $isOpen && $decision === 'approve' ? 'true' : 'false' }}" aria-label="Approve {{ $named }}" class="{{ $button }}">Approve</button>
                        <button type="button" wire:click="decide({{ $chapter->id }}, 'return')" wire:loading.attr="disabled" aria-expanded="{{ $isOpen && $decision === 'return' ? 'true' : 'false' }}" aria-label="Return {{ $named }}" class="{{ $button }}">Return</button>
                    @endif
                </div>

                @if ($isOpen && $decision === 'approve')
                    <form wire:submit="approve" novalidate wire:key="approve-{{ $chapter->id }}" x-init="$nextTick(() => $el.querySelector('input:checked')?.focus())" class="basis-full rounded-[10px] bg-paper p-3.5 text-[13px]" data-testid="approve-form">
                        <fieldset class="flex flex-col gap-2">
                            <legend class="mb-2 font-bold">When should readers get it?</legend>
                            <label class="flex items-center gap-2"><input type="radio" name="when" wire:model="when" value="now" class="text-koma"> Now</label>
                            @if ($asked?->isFuture())
                                <label class="flex items-center gap-2"><input type="radio" name="when" wire:model="when" value="requested" class="text-koma"> When its uploader asked: {{ $time($asked) }}</label>
                            @endif
                            <label class="flex items-center gap-2"><input type="radio" name="when" wire:model="when" value="other" class="text-koma"> At another time</label>
                            <div x-show="$wire.when === 'other'" x-cloak class="pl-6">
                                <input type="datetime-local" wire:model="publishAt" min="{{ now()->addMinute()->format('Y-m-d\TH:i') }}" aria-label="Publication time" class="h-9 max-w-full rounded-[8px] border border-line bg-white px-2.5 text-[12.5px] outline-none focus:border-koma">
                                <p class="mt-1 text-[12px] text-muted">Uses {{ config('app.timezone') }} time.</p>
                            </div>
                            @error('publishAt') <p class="text-[12px] font-semibold text-[#9a382d]">{{ $message }}</p> @enderror
                        </fieldset>
                        <div class="mt-3 flex gap-2">
                            <button type="submit" wire:loading.attr="disabled" class="rounded-[8px] bg-koma px-3.5 py-2 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:opacity-60">Approve chapter</button>
                            <button type="button" wire:click="cancel" class="rounded-[8px] border border-line bg-white px-3.5 py-2 text-[12.5px] font-semibold hover:border-koma">Cancel</button>
                        </div>
                    </form>
                @elseif ($isOpen)
                    <form wire:submit="returnToUploader" wire:key="return-{{ $chapter->id }}" x-init="$nextTick(() => $el.querySelector('textarea')?.focus())" class="basis-full rounded-[10px] bg-paper p-3.5 text-[13px]" data-testid="return-form">
                        <label for="return-note" class="font-bold">What needs fixing?</label>
                        <textarea id="return-note" wire:model="note" rows="3" maxlength="{{ \App\Publishing\ChapterReview::MAX_NOTE }}" class="mt-2 block w-full rounded-[8px] border border-line bg-white px-2.5 py-2 text-[13px] outline-none focus:border-koma"></textarea>
                        @error('note') <p class="mt-1 text-[12px] font-semibold text-[#9a382d]">{{ $message }}</p> @enderror
                        <p class="mt-1 text-[12px] text-muted">{{ match (true) {
                            ! $chapter->uploader => 'Its uploader no longer has an account, so only editors will see this.',
                            ! $chapter->isUploadOf($chapter->uploader) => $chapter->uploader->name.' can no longer upload chapters, so only editors will see this.',
                            default => $chapter->uploader->name.' sees this in My Uploads, and can fix the chapter and send it again.',
                        } }}</p>
                        <div class="mt-3 flex gap-2">
                            <button type="submit" wire:loading.attr="disabled" class="rounded-[8px] bg-koma px-3.5 py-2 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:opacity-60">Return chapter</button>
                            <button type="button" wire:click="cancel" class="rounded-[8px] border border-line bg-white px-3.5 py-2 text-[12.5px] font-semibold hover:border-koma">Cancel</button>
                        </div>
                    </form>
                @endif

                <x-chapter-return-note :chapter="$chapter" class="basis-full" />
            </li>
        @empty
            <li class="py-8 text-center text-[13.5px] text-muted">{{ $tab === 'waiting' ? 'Nothing is waiting. Chapters your uploaders submit appear here.' : 'Nothing has been returned. A chapter you return stays here until its uploader sends it again.' }}</li>
        @endforelse
    </ul>

    @if ($chapters->hasPages())
        <div class="mt-4">{{ $chapters->links() }}</div>
    @endif
</div>
