@extends('theme::layout')

@section('title', 'Your comments · '.\App\Support\Koma::siteTitle())
@section('description', 'Your comments on '.\App\Support\Koma::siteTitle().'.')
@push('head')<meta name="robots" content="noindex">@endpush

@section('content')
    <div class="ks-wrap account-shell">
        <header class="account-head">
            <p class="eyebrow"><a class="koma-link" href="{{ route('account') }}">Account</a></p>
            <h1>Your comments</h1>
            @if ($comments->total() > 0)
                <p>{{ trans_choice('{1} One comment|[2,*] :count comments', $comments->total(), ['count' => number_format($comments->total())]) }}</p>
            @endif
        </header>

        <section class="account-card" aria-label="Your comments">
            @include('theme::partials.account-comment-list', ['comments' => $comments])
            @if ($comments->hasPages())
                <div class="account-pagination">{{ $comments->links('theme::pagination') }}</div>
            @endif
        </section>
    </div>
@endsection
