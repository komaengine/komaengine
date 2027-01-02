<?php

namespace KomaEngine\KomaAds\Admin;

use App\Media\ImageProcessingException;
use App\Media\Migration\MediaWritesFrozen;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\BannerImage;
use KomaEngine\KomaAds\KomaAdsPlugin;
use Livewire\Attributes\Layout;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Adds or changes a sponsor's banner. A chosen image is stored when the banner
 * is saved, and only then takes the place of the one before it.
 */
#[Layout('components.layouts.admin')]
class BannerEditor extends Editor
{
    use WithFileUploads;

    /** @var UploadedFile|null a new image */
    public $image = null;

    public string $link = '';

    public string $alt = '';

    /** Says at once that a file cannot be a banner, and lets go of it. */
    public function updatedImage(): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        try {
            $this->validateOnly('image', $this->rulesForOwn(), $this->messages());
        } catch (ValidationException $exception) {
            $this->image = null;

            throw $exception;
        }
    }

    public function render(): View
    {
        return view('koma-ads::banner-editor', self::STYLES + [
            'saved' => $this->adId === null ? null : $this->ads()->find($this->adId),
        ]);
    }

    protected function ads(): Builder
    {
        return Ad::query()->whereNotNull('image');
    }

    protected function show(Ad $ad): void
    {
        $this->link = $ad->link;
        $this->alt = $ad->alt;
    }

    protected function rulesForOwn(): array
    {
        return [
            'image' => [$this->adId === null ? 'required' : 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'link' => ['bail', 'required', 'string', 'max:2000', 'url:http,https'],
            'alt' => ['required', 'string', 'max:200'],
        ];
    }

    protected function write(Ad $ad, array $values): void
    {
        try {
            BannerImage::alone(function () use ($ad, $values): void {
                $before = $ad->imageNow();
                $new = $this->image === null ? [] : $this->store($this->image);

                try {
                    $ad->fill($values + $new + ['link' => $this->link, 'alt' => $this->alt])->save();
                } finally {
                    // The image it had, or the new one if the banner could not be saved.
                    foreach (array_filter([$before, $new['image'] ?? null]) as $path) {
                        BannerImage::forget($path);
                    }
                }
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['image' => BannerImage::BUSY]);
        }
    }

    protected function trimmed(): array
    {
        return ['link', 'alt'];
    }

    protected function messages(): array
    {
        return [
            'name.*' => 'Give the banner a name of up to 100 characters.',
            'image.required' => 'Choose the image of the banner.',
            'image.*' => 'Choose a JPEG, PNG, or WebP image of up to 8 MB.',
            'link.*' => 'Enter the full address of the page to open, starting with https:// or http://.',
            'alt.*' => 'Say in up to 200 characters what the banner shows.',
        ] + parent::messages();
    }

    /** @return array{image: string, image_width: int, image_height: int} */
    private function store(UploadedFile $image): array
    {
        try {
            return BannerImage::store($image);
        } catch (ImageProcessingException|MediaWritesFrozen $exception) {
            throw ValidationException::withMessages(['image' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages(['image' => 'The image could not be stored, so nothing was saved. Try again.']);
        }
    }
}
