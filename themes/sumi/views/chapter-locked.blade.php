@extends('theme::layout')

@section('title', $series->title.' · Ch. '.$chapter->displayNumber().' · '.\App\Support\Koma::siteTitle())
@section('description', 'Chapter '.$chapter->displayNumber().' of '.$series->title.' is locked.')

@section('content')
    <div class="sm-page chapter-locked-shell">
        <section class="chapter-locked-card" aria-labelledby="chapter-locked-title">
            <div class="chapter-locked-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
            </div>
            <p class="eyebrow">{{ $series->title }}</p>
            <h1 id="chapter-locked-title">Chapter {{ $chapter->displayNumber() }}{{ $chapter->title ? ' · '.$chapter->title : '' }}</h1>
            <p>{{ $message }}</p>

            <x-chapter-locked-panel :decision="$decision" :chapter="$chapter" />

            <div class="chapter-locked-actions">
                @if ($signInUrl)
                    <a href="{{ $signInUrl }}" class="theme-button accent">Sign in</a>
                @endif
                <a href="{{ route('series.show', $series) }}" class="theme-button quiet">All chapters</a>
            </div>

            @if ($prev || $next)
                <nav class="chapter-locked-nav" aria-label="Other chapters">
                    @if ($prev)<a href="{{ route('reader', [$series, $prev->displayNumber()]) }}" rel="prev">‹ Chapter {{ $prev->displayNumber() }}</a>@else<span></span>@endif
                    @if ($next)<a href="{{ route('reader', [$series, $next->displayNumber()]) }}" rel="next">Chapter {{ $next->displayNumber() }} ›</a>@endif
                </nav>
            @endif
        </section>
    </div>
@endsection
