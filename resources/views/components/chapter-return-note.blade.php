@props(['chapter'])

{{-- What an editor asked for, while the chapter is back with its uploader. --}}
@if ($chapter->review_state === \App\Models\Chapter::REVIEW_RETURNED && $chapter->lastReturn)
    <div {{ $attributes->class('rounded-[10px] border border-koma/30 bg-koma-soft px-4 py-3 text-[13px] text-[#6d3329]') }} data-testid="return-note">
        <p class="font-bold">{{ $chapter->lastReturn->user_name ?? 'An editor' }} asked for changes</p>
        <p class="mt-0.5 whitespace-pre-line break-words">{{ $chapter->lastReturn->note }}</p>
    </div>
@endif
