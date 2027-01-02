@props(['chapter'])

@if ($chapter->isPublished())
    <span class="rounded-md bg-[oklch(0.7_0.13_150_/_0.15)] px-2 py-0.5 text-[10.5px] font-bold text-[oklch(0.42_0.12_150)]">Published</span>
@elseif ($chapter->isScheduled())
    <span class="rounded-md bg-[oklch(0.68_0.12_245_/_0.14)] px-2 py-0.5 text-[10.5px] font-bold text-[oklch(0.42_0.12_245)]">Scheduled · {{ $chapter->published_at->timezone(config('app.timezone'))->format('M j, g:i A') }}</span>
@elseif ($chapter->review_state === \App\Models\Chapter::REVIEW_SUBMITTED)
    <span class="rounded-md bg-[oklch(0.68_0.12_300_/_0.14)] px-2 py-0.5 text-[10.5px] font-bold text-[oklch(0.42_0.12_300)]">Waiting for review{{ $chapter->review_publish_at ? ' · asked for '.$chapter->review_publish_at->timezone(config('app.timezone'))->format('M j, g:i A') : '' }}</span>
@elseif ($chapter->review_state === \App\Models\Chapter::REVIEW_RETURNED)
    <span class="rounded-md bg-koma-soft px-2 py-0.5 text-[10.5px] font-bold text-[#6d3329]">Changes requested</span>
@else
    <span class="rounded-md bg-[oklch(0.7_0.14_60_/_0.18)] px-2 py-0.5 text-[10.5px] font-bold text-[oklch(0.48_0.14_60)]">Draft</span>
@endif
