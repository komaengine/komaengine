<?php

namespace KomaEngine\KomaAds\Admin;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\KomaAdsPlugin;
use KomaEngine\KomaAds\Totals;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * How often one banner was seen and clicked, by day, to look at or to send to
 * the sponsor as a CSV file.
 */
#[Layout('components.layouts.admin')]
class CountsPage extends Component
{
    #[Locked]
    public int $adId;

    public function mount(string $ad): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $this->adId = (int) $ad;
    }

    public function download(): StreamedResponse
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $banner = $this->banner();

        return response()->streamDownload(function () use ($banner): void {
            $file = fopen('php://output', 'w');
            // Tells spreadsheets that names are in UTF-8.
            fwrite($file, "\u{FEFF}");
            fputcsv($file, ['Banner', 'Day', 'Views', 'Clicks'], escape: '');
            foreach (Totals::days($banner) as $day) {
                fputcsv($file, [$this->text($banner->name), $day->day, $day->views, $day->clicks], escape: '');
            }
            fclose($file);
        }, (Str::slug($banner->name) ?: "banner-{$banner->id}").'-counts.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render(): View
    {
        $banner = $this->banner();

        return view('koma-ads::counts-page', [
            'banner' => $banner,
            'days' => Totals::days($banner),
            'timezone' => config('app.timezone'),
        ]);
    }

    private function banner(): Ad
    {
        return Ad::query()->whereNotNull('image')->findOrFail($this->adId);
    }

    /** A cell that a spreadsheet shows as text, and never runs as a formula. */
    private function text(string $value): string
    {
        return preg_match('/\A[=+\-@\t\r＝＋－＠]/u', $value) === 1 ? "'".$value : $value;
    }
}
