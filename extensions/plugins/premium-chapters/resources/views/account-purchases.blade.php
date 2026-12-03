{{-- The account page's Purchases section: the live subscription and the newest unlocks; My purchases has the rest. --}}
<div class="premium-chapters-account">
    @if ($subscription)
        <p>Subscribed: every paid chapter is unlocked.@if ($subscription->current_period_end) The current period ends {{ $subscription->current_period_end->format('j M Y') }}.@endif</p>
    @endif
    @if ($entitlements->isNotEmpty())
        <ul class="premium-chapters-purchases">
            @foreach ($entitlements as $entitlement)
                <li>
                    @if ($entitlement->chapter?->series)
                        <a class="koma-link" href="{{ route('reader', [$entitlement->chapter->series, $entitlement->chapter->displayNumber()]) }}">{{ $entitlement->chapter->series->title }} · Chapter {{ $entitlement->chapter->displayNumber() }}</a>
                    @else
                        A chapter that is no longer on this site
                    @endif
                    · {{ $entitlement->revoked_at ? 'Refunded or revoked' : 'Unlocked '.$entitlement->granted_at->format('j M Y') }}
                </li>
            @endforeach
        </ul>
    @endif
</div>
