@props(['decision', 'chapter'])

@php($viewer = auth()->user())
@php($panel = app(\App\Publishing\LockedChapterPanel::class)->render($decision, $chapter, $viewer instanceof \App\Models\User ? $viewer : null))

@if ($panel)
    <div class="chapter-locked-panel" data-chapter-locked-panel>
        {!! $panel->toHtml() !!}
    </div>
@endif
