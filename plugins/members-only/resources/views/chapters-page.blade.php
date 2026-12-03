<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[1fr_300px]">
    <div class="rounded-2xl border border-line bg-white p-5">
        <div class="mb-4 flex flex-wrap items-center gap-3">
            <h2 class="font-display text-base font-extrabold">Chapters</h2>
            @if ($series->isNotEmpty())
                <label for="members-only-series" class="sr-only">Series</label>
                <select id="members-only-series" wire:model.live="seriesId" class="h-10 rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                    @foreach ($series as $item)
                        <option value="{{ $item->id }}">{{ $item->title }}</option>
                    @endforeach
                </select>
            @endif
        </div>

        @forelse ($chapters as $chapter)
            @php($locked = in_array($chapter->id, $membersOnly, true))
            <div class="flex items-center gap-3 border-b border-line py-3 last:border-b-0" wire:key="members-only-chapter-{{ $chapter->id }}">
                <div class="min-w-0 flex-1">
                    <div class="text-[13.5px] font-bold">
                        Chapter {{ $chapter->displayNumber() }}@if ($chapter->title) · {{ $chapter->title }}@endif
                    </div>
                    <div class="text-[11.5px] text-faint">{{ ucfirst($chapter->status) }}</div>
                </div>
                <button type="button"
                    wire:click="toggle({{ $chapter->id }})"
                    wire:loading.attr="disabled"
                    aria-pressed="{{ $locked ? 'true' : 'false' }}"
                    aria-label="Chapter {{ $chapter->displayNumber() }}: {{ $locked ? 'members only' : 'open to everyone' }}"
                    @class([
                        'h-9 min-w-[104px] px-4 text-[12.5px] font-bold',
                        'bg-koma text-white hover:bg-koma-hover' => $locked,
                        'border border-line bg-white hover:border-koma hover:text-koma' => ! $locked,
                    ])>
                    {{ $locked ? 'Members only' : 'Everyone' }}
                </button>
            </div>
        @empty
            <p class="py-6 text-sm text-faint">{{ $series->isEmpty() ? 'No series yet.' : 'This series has no chapters yet.' }}</p>
        @endforelse
    </div>

    <div class="rounded-2xl border border-line bg-white p-[18px]">
        <h2 class="mb-3.5 font-display text-[15px] font-extrabold">Locked page message</h2>
        <form wire:submit="saveMessage" class="flex flex-col gap-3">
            <label for="members-only-message" class="text-[12.5px] text-muted">Signed-out readers see this on a members-only chapter, with a link to sign in.</label>
            <textarea id="members-only-message" wire:model="message" rows="4" maxlength="300" class="w-full rounded-[9px] border border-line px-3 py-2 text-[13.5px] outline-none focus:border-koma"></textarea>
            @error('message') <p class="text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
            <button type="submit" class="rounded-[10px] bg-koma py-2.5 text-[13.5px] font-bold text-white hover:bg-koma-hover">Save message</button>
        </form>
        <p class="mt-4 text-[12.5px] text-muted">{{ $count === 1 ? '1 chapter is' : $count.' chapters are' }} members-only on this site.</p>
    </div>
</div>
