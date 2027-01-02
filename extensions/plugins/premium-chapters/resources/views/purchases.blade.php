@extends('theme::layout')

@section('title', 'My purchases · '.\App\Support\Koma::siteTitle())
@section('description', 'Your subscription and the chapters you have unlocked.')

@section('content')
    {{-- The locked page's card: every built-in theme styles it. --}}
    <div class="chapter-locked-shell">
        <section class="chapter-locked-card" aria-labelledby="premium-chapters-purchases-title">
            <h1 id="premium-chapters-purchases-title">My purchases</h1>

            @if ($status)
                <p role="status">{{ $status }}</p>
            @endif

            <h2>Subscription</h2>
            @if ($subscription)
                <p>
                    @if ($subscribes)
                        Active: every paid chapter is unlocked.@if ($subscription->current_period_end) The current period ends {{ $subscription->current_period_end->format('j M Y') }}.@endif
                    @else
                        Not active ({{ str_replace('_', ' ', $subscription->status) }}), so paid chapters are locked.
                    @endif
                    Stripe handles billing; contact this site to change or cancel it.
                </p>
            @endif
            @if (! $subscribes && ($plan || $owes))
                @if ($adFree && ! $owes)
                    <p style="margin-bottom: 0.75rem;">Subscribers read every paid chapter and see no ads.</p>
                @endif
                <form method="POST" action="{{ route('plugin.premium-chapters.subscribe') }}">
                    @csrf
                    <button type="submit" class="koma-button">{{ $owes ? 'Pay for your subscription' : 'Subscribe for '.$plan }}</button>
                </form>
            @elseif (! $subscription)
                <p>You do not subscribe.</p>
            @endif

            <h2>Chapters</h2>
            @if ($entitlements->isEmpty())
                <p>You have not unlocked any chapters yet.</p>
            @else
                <ul class="premium-chapters-purchases">
                    @foreach ($entitlements as $entitlement)
                        <li>
                            @if ($entitlement->chapter?->series)
                                <a class="koma-link" href="{{ route('reader', [$entitlement->chapter->series, $entitlement->chapter->displayNumber()]) }}">{{ $entitlement->chapter->series->title }} · Chapter {{ $entitlement->chapter->displayNumber() }}</a>
                            @else
                                A chapter that is no longer on this site
                            @endif
                            · {{ $entitlement->readerStatus() }}
                        </li>
                    @endforeach
                </ul>
            @endif

            <p><a class="koma-link" href="{{ route('account') }}">Back to your account</a></p>
        </section>
    </div>
@endsection
