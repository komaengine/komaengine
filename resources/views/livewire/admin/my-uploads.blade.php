<div>
    <div class="rounded-2xl border border-line bg-white p-[22px]">
        <div class="mb-3.5 flex flex-wrap items-start justify-between gap-3 sm:flex-nowrap">
            <div class="min-w-0">
                <h2 class="font-display text-base font-extrabold">Chapters you uploaded <span class="font-semibold text-muted">{{ $chapters->total() }}</span></h2>
                <p class="mt-1 text-[12.5px] text-muted">Chapters uploaded before KomaEngine 1.5 are not listed, because the site did not record who uploaded them.</p>
            </div>
            <a href="{{ route('admin.upload') }}" class="shrink-0 rounded-[9px] bg-koma px-3.5 py-2 text-[13px] font-bold text-white hover:bg-koma-hover">＋ Upload chapter</a>
        </div>

        @if ($notice)
            <p role="{{ $noticeIsError ? 'alert' : 'status' }}" data-testid="uploads-notice"
               @class([
                   'mb-3 rounded-[9px] px-3 py-2 text-[12.5px] font-semibold',
                   'bg-koma-soft text-[#6d3329]' => $noticeIsError,
                   'bg-[oklch(0.7_0.13_150_/_0.12)] text-[oklch(0.38_0.1_150)]' => ! $noticeIsError,
               ])>{{ $notice }}</p>
        @endif

        <ul class="flex flex-col gap-1" data-testid="my-uploads">
            @forelse ($chapters as $chapter)
                @php
                    $isDraft = $chapter->isDraftOf(auth()->user());
                    $isWaiting = $chapter->review_state === \App\Models\Chapter::REVIEW_SUBMITTED;
                    $named = $chapter->fullName();
                @endphp
                <li class="flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-[10px] border border-line-soft px-3 py-2.5" wire:key="upload-{{ $chapter->id }}">
                    <span class="min-w-[180px] flex-1">
                        <span class="block truncate text-[13.5px] font-semibold">{{ $chapter->series->title }}</span>
                        <span class="block truncate text-[12px] text-muted">{{ $chapter->label() }}</span>
                    </span>
                    <span class="text-xs text-muted">{{ $chapter->pages_count === 1 ? '1 page' : $chapter->pages_count.' pages' }}</span>
                    <span class="text-xs text-muted">{{ $chapter->created_at->timezone(config('app.timezone'))->format('M j, Y') }}</span>
                    <x-chapter-state :chapter="$chapter" />
                    @if ($chapter->isPublished() && $chapter->series->is_public)
                        <a href="{{ route('reader', [$chapter->series, $chapter->displayNumber()]) }}" target="_blank" rel="noopener" aria-label="Read {{ $named }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">Read</a>
                    @endif
                    @if ($isDraft)
                        <a href="{{ route('admin.series.chapters.pages', [$chapter->series, $chapter]) }}" aria-label="Open {{ $named }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">Open</a>
                        <a href="{{ route('admin.series.chapters.preview', [$chapter->series, $chapter]) }}" target="_blank" rel="noopener" aria-label="Preview {{ $named }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">Preview</a>
                        @if ($isWaiting)
                            <button type="button" wire:click="withdraw({{ $chapter->id }})" wire:loading.attr="disabled" aria-label="Withdraw {{ $named }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">Withdraw</button>
                        @elseif ($review->mayPublishDraft($chapter, auth()->user()))
                            <button type="button" wire:click="publish({{ $chapter->id }})" wire:confirm="Publish {{ $named }} now? Only an editor can unpublish it." wire:loading.attr="disabled" aria-label="Publish {{ $named }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">Publish</button>
                        @elseif ($review->maySubmit($chapter, auth()->user()))
                            <button type="button" wire:click="submitForReview({{ $chapter->id }})" wire:loading.attr="disabled" aria-label="{{ $chapter->review_state ? 'Resubmit' : 'Submit' }} {{ $named }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">{{ $chapter->review_state ? 'Resubmit' : 'Submit for review' }}</button>
                        @endif
                        @can('delete', $chapter)
                            <button type="button" wire:click="deleteDraft({{ $chapter->id }})" wire:confirm="Delete {{ $named }}, and its {{ $chapter->pages_count === 1 ? 'page' : $chapter->pages_count.' pages' }}?{{ $chapter->wasReleased() ? ' Its comments are deleted too, and readers who bought it lose it.' : '' }} This cannot be undone." wire:loading.attr="disabled" aria-label="Delete {{ $named }}" class="rounded-md px-2.5 py-1 text-[12px] font-semibold text-koma hover:bg-koma-soft">Delete</button>
                        @endcan
                    @endif
                    @can('edit_series')
                        <a href="{{ route('admin.series.edit', $chapter->series) }}" aria-label="Edit {{ $chapter->series->title }}" class="rounded-md border border-line px-2.5 py-1 text-[12px] font-semibold hover:border-koma hover:text-koma">Edit series</a>
                    @endcan
                    <x-chapter-return-note :chapter="$chapter" class="basis-full" />
                </li>
            @empty
                <li class="py-8 text-center text-[13.5px] text-muted">Nothing here yet. Chapters you upload from now on appear here with their state.</li>
            @endforelse
        </ul>
    </div>

    <div class="mt-4">{{ $chapters->links() }}</div>
</div>
