@props(['zone', 'chapter' => null])
@php
    $currentSeries = request()->route('series');
    $currentSeries = $currentSeries instanceof \App\Models\Series ? $currentSeries : null;
    $spots = app(\App\Engine\Monetization\CommunitySlotRenderer::class)->spots($zone, $currentSeries, $chapter);
    // These two show only while a chapter is read vertically. The reader script
    // takes them out of their template then; without one they stay unseen.
    $vertical = in_array($zone, ['reader-before', 'reader-between'], true);
@endphp
@if ($spots !== [] && ! in_array($zone, ['header', 'footer'], true))
@once
    {{-- Here and not in each theme, so that a theme with styles of its own has them too. :where() lets any rule of the theme or the plugin win. --}}
    <style>
        :where(.community-slot-home, .community-slot-browse, .community-slot-series, .community-slot-reader-before, .community-slot-reader-between, .community-slot-reader-after) { width: 100%; margin: 28px auto; overflow-x: hidden; overflow-x: clip; contain: inline-size; text-align: center; }
        :where(.community-slot-home, .community-slot-browse, .community-slot-series, .community-slot-reader-before, .community-slot-reader-between, .community-slot-reader-after) > :where(*) { margin-inline: auto; }
        :where(.community-slot-home, .community-slot-browse, .community-slot-series, .community-slot-reader-before, .community-slot-reader-between, .community-slot-reader-after) :where(img) { max-width: 100%; height: auto; margin-inline: auto; }
        :where(.reader-stage.paged .community-slot) { display: none; }
        :where(.community-slot-reader-after) { position: relative; z-index: 30; }
    </style>
@endonce
@endif
@foreach ($spots as $afterPage => $content)
@if ($vertical)
    <template data-after-page="{{ $afterPage }}">
@endif
    <aside class="community-slot community-slot-{{ $zone }}" data-community-slot="{{ $zone }}" aria-label="Community sponsor">
        {!! $content !!}
    </aside>
@if ($vertical)
    </template>
@endif
@endforeach
