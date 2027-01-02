<?php

namespace KomaEngine\KomaAds\Admin;

use App\Engine\Plugins\PluginSettings;
use App\Media\Migration\MediaWritesFrozen;
use App\Support\Koma;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\BannerImage;
use KomaEngine\KomaAds\KomaAdsPlugin;
use KomaEngine\KomaAds\Totals;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * System → Ads: every ad with its places, days, and state, and whether staff
 * see ads. The route already requires the permission; each action checks it
 * again.
 */
#[Layout('components.layouts.admin')]
class AdsPage extends Component
{
    public bool $showToStaff = false;

    /** What the last action did. */
    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $this->showToStaff = (bool) $this->settings()->get(KomaAdsPlugin::SHOW_TO_STAFF, false);
    }

    public function turn(int $id, bool $on): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $ad = Ad::query()->find($id);
        $ad?->update(['enabled' => $on]);
        $this->notice = $ad === null ? 'That ad has already been deleted.' : "\"{$ad->name}\" is ".($on ? 'on.' : 'off.');
    }

    public function delete(int $id): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $ad = Ad::query()->find($id);

        try {
            $ad?->discard();
        } catch (MediaWritesFrozen $exception) {
            $this->notice = $exception->getMessage();

            return;
        } catch (LockTimeoutException) {
            $this->notice = BannerImage::BUSY;

            return;
        }

        $this->notice = $ad === null ? 'That ad has already been deleted.' : "\"{$ad->name}\" was deleted.";
    }

    public function updatedShowToStaff(): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $this->settings()->set(KomaAdsPlugin::SHOW_TO_STAFF, $this->showToStaff);
        $this->notice = $this->showToStaff ? 'Your team sees ads too.' : 'Your team no longer sees ads.';
    }

    public function render(): View
    {
        return view('koma-ads::ads-page', [
            'ads' => Ad::query()->orderBy('name')->orderBy('id')->get(),
            'totals' => Totals::all(),
            'timezone' => config('app.timezone'),
        ]);
    }

    private function settings(): PluginSettings
    {
        return Koma::plugins()->context(KomaAdsPlugin::SLUG)->settings();
    }
}
