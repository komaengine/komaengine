<?php

namespace KomaEngine\PremiumChapters\Admin;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\PremiumChaptersPlugin;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Premium Chapters → Sales: the latest chapter unlocks and subscriptions,
 * read only. Stripe stays the record of payments; this shows what the site
 * granted. The route already requires the capability; mount checks it again.
 */
#[Layout('components.layouts.admin')]
class SalesPage extends Component
{
    public const LIMIT = 50;

    /** Stripe subscription statuses that give a reader access. */
    public const LIVE_STATUSES = ['active', 'trialing'];

    public function mount(): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);
    }

    public function render(): View
    {
        return view('premium-chapters::sales-page', [
            'entitlements' => Entitlement::query()
                ->with(['user:id,name,email', 'chapter.series:id,title'])
                ->orderByDesc('granted_at')->orderByDesc('id')
                ->limit(self::LIMIT)->get(),
            'subscriptions' => Subscription::query()
                ->with('user:id,name,email')
                ->orderByDesc('id')
                ->limit(self::LIMIT)->get(),
            'unlocks' => Entitlement::query()->active()->where('kind', Entitlement::KIND_CHAPTER)->whereNull('reason')->count(),
            'subscribers' => Subscription::query()->whereIn('status', self::LIVE_STATUSES)->count(),
        ]);
    }
}
