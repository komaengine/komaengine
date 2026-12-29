{{-- The locked page's message says what the chapter costs and how to get it; the panel holds the controls. --}}
@if ($status || ($signedIn && ($purchasable || $plan || $owes)))
<div class="premium-chapters-offer">
    @if ($status)
        <p role="status">{{ $status }}</p>
    @endif
    @if ($signedIn && ($purchasable || $plan || $owes))
        {{-- koma-button is KomaEngine's theme-neutral button. The spacing is inline
             because no theme spaces two forms in a row, and the forms are inline
             blocks so the row follows the theme's text alignment. --}}
        <div class="premium-chapters-actions" style="margin: 0.5rem -0.25rem;">
            @if ($purchasable)
                <form method="POST" action="{{ $buyUrl }}" style="display: inline-block; margin: 0.25rem;">
                    @csrf
                    <button type="submit" class="koma-button">Buy for {{ $price }}</button>
                </form>
            @endif
            @if ($plan || $owes)
                <form method="POST" action="{{ $subscribeUrl }}" style="display: inline-block; margin: 0.25rem;">
                    @csrf
                    <input type="hidden" name="chapter" value="{{ $chapterId }}">
                    <button type="submit" class="koma-button koma-button-quiet">{{ $owes ? 'Pay for your subscription' : 'Subscribe for '.$plan }}</button>
                </form>
            @endif
        </div>
        <p>Payment is handled by Stripe. <a class="koma-link" href="{{ $purchasesUrl }}">My purchases</a></p>
    @endif
</div>
@endif
