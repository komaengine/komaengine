@unless (\App\Support\Koma::setting('community_ads_enabled', false))
    <p class="rounded-xl border border-[#e4c48f] bg-[#fdf5e6] px-4 py-3 text-[13.5px] leading-6 text-[#5c4217]" data-testid="advertising-off">
        <strong>Advertising is off on this site, so no ad shows.</strong>
        @can('manage_settings')
            Turn on <a href="{{ route('admin.settings', ['tab' => 'monetization']) }}" class="font-semibold underline">Enable Community advertising</a> in Settings → Monetization.
        @else
            An administrator can turn on Enable Community advertising in Settings → Monetization.
        @endcan
    </p>
@endunless
