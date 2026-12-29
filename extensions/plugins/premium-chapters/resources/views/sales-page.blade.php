<div class="flex flex-col gap-5">
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="rounded-2xl border border-line bg-white p-5">
            <div class="text-[10.5px] font-extrabold uppercase text-muted">Chapter unlocks</div>
            <div class="mt-1 font-display text-[22px] font-extrabold">{{ number_format($unlocks) }}</div>
            <p class="mt-0.5 text-[12px] text-faint">Not refunded or revoked.</p>
        </div>
        <div class="rounded-2xl border border-line bg-white p-5">
            <div class="text-[10.5px] font-extrabold uppercase text-muted">Subscribers</div>
            <div class="mt-1 font-display text-[22px] font-extrabold">{{ number_format($subscribers) }}</div>
            <p class="mt-0.5 text-[12px] text-faint">Active or trialing.</p>
        </div>
    </div>

    <div class="overflow-hidden border border-line bg-white">
        <h2 class="border-b border-line px-5 py-3 font-display text-[15px] font-extrabold">Latest unlocks</h2>
        @forelse ($entitlements as $entitlement)
            <div class="grid grid-cols-1 gap-2 border-b border-line px-5 py-3 text-[12.5px] last:border-b-0 sm:grid-cols-[minmax(150px,0.55fr)_minmax(220px,1fr)_auto] md:gap-4" wire:key="premium-chapters-entitlement-{{ $entitlement->id }}">
                <div class="min-w-0">
                    <div class="font-bold">{{ $entitlement->user?->name ?? 'Deleted account' }}</div>
                    @if ($entitlement->user)
                        <div class="text-[11.5px] text-faint">{{ $entitlement->user->email }}</div>
                    @endif
                </div>
                <div class="min-w-0">
                    <div>
                        @if ($entitlement->kind === \KomaEngine\PremiumChapters\Models\Entitlement::KIND_SUBSCRIPTION)
                            Every paid chapter
                        @elseif ($entitlement->chapter)
                            {{ $entitlement->chapter->series?->title }} · Chapter {{ $entitlement->chapter->displayNumber() }}
                        @else
                            Deleted chapter
                        @endif
                    </div>
                    <div class="text-[11.5px] text-faint">{{ ucfirst($entitlement->source) }}@if ($entitlement->stripe_object_id) · <code class="font-mono text-[10.5px]">{{ $entitlement->stripe_object_id }}</code>@endif</div>
                </div>
                <div class="text-[11.5px]">
                    <div class="text-muted">{{ $entitlement->granted_at->format('j M Y, H:i') }}</div>
                    @if ($entitlement->revoked_at)
                        <div class="font-bold text-koma">Revoked{{ $entitlement->reason ? ': '.$entitlement->reason : '' }}</div>
                    @elseif ($entitlement->isUndelivered())
                        <div class="font-bold text-koma">Unlocked nothing: refund it in Stripe</div>
                    @else
                        <div class="font-bold text-[oklch(0.4_0.12_150)]">Active</div>
                    @endif
                </div>
            </div>
        @empty
            <p class="px-5 py-8 text-center text-sm text-faint">No unlocks yet.</p>
        @endforelse
    </div>

    <div class="overflow-hidden border border-line bg-white">
        <h2 class="border-b border-line px-5 py-3 font-display text-[15px] font-extrabold">Latest subscriptions</h2>
        @forelse ($subscriptions as $subscription)
            <div class="grid grid-cols-1 gap-2 border-b border-line px-5 py-3 text-[12.5px] last:border-b-0 sm:grid-cols-[minmax(150px,0.55fr)_minmax(220px,1fr)_auto] md:gap-4" wire:key="premium-chapters-subscription-{{ $subscription->id }}">
                <div class="min-w-0">
                    <div class="font-bold">{{ $subscription->user?->name ?? 'Deleted account' }}</div>
                    @if ($subscription->user)
                        <div class="text-[11.5px] text-faint">{{ $subscription->user->email }}</div>
                    @endif
                </div>
                <div class="min-w-0 text-[11.5px] text-faint"><code class="font-mono text-[10.5px]">{{ $subscription->stripe_subscription_id }}</code></div>
                <div class="text-[11.5px]">
                    <div @class([
                        'font-bold',
                        'text-[oklch(0.4_0.12_150)]' => in_array($subscription->status, \KomaEngine\PremiumChapters\Admin\SalesPage::LIVE_STATUSES, true),
                        'text-koma' => ! in_array($subscription->status, \KomaEngine\PremiumChapters\Admin\SalesPage::LIVE_STATUSES, true),
                    ])>{{ ucfirst(str_replace('_', ' ', $subscription->status)) }}</div>
                    {{-- A subscription that is not live has already locked its chapters. --}}
                    @if ($subscription->current_period_end && in_array($subscription->status, \KomaEngine\PremiumChapters\Admin\SalesPage::LIVE_STATUSES, true))
                        <div class="text-muted">Until {{ $subscription->current_period_end->format('j M Y') }}</div>
                    @endif
                </div>
            </div>
        @empty
            <p class="px-5 py-8 text-center text-sm text-faint">No subscriptions yet.</p>
        @endforelse
    </div>

    <p class="text-[12px] text-muted">The latest {{ \KomaEngine\PremiumChapters\Admin\SalesPage::LIMIT }} of each. Stripe keeps the record of every payment and refund.</p>
</div>
