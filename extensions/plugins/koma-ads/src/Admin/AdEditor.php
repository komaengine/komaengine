<?php

namespace KomaEngine\KomaAds\Admin;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\CodeCheck;
use KomaEngine\KomaAds\KomaAdsPlugin;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;

/**
 * Adds or changes an ad network's code. Saved code is shown only as text; the
 * preview runs it, when asked to, in a frame that cannot reach this site.
 */
#[Layout('components.layouts.admin')]
class AdEditor extends Editor
{
    /** Far more than any network's code, and little enough to print on every page. */
    public const MAX_CODE = 50000;

    public string $code = '';

    public string $height = '';

    /** The page the preview frame shows, or empty while there is none. */
    #[Locked]
    public string $preview = '';

    /** Counts the previews, so that running the same code again starts a new frame. */
    #[Locked]
    public int $previews = 0;

    /** Runs the code as it is in the form now, saved or not. */
    public function showPreview(): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        $this->preview = '';
        // Leaves what the last attempt to save said about the other fields.
        $this->validateOnly('code', ['code' => $this->codeRules()], $this->messages());
        $this->previews++;
        $this->preview = '<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer">'
            .'<meta name="viewport" content="width=device-width"><style>body { margin: 0; text-align: center }</style>'.$this->code;
    }

    public function render(): View
    {
        return view('koma-ads::ad-editor', self::STYLES);
    }

    protected function ads(): Builder
    {
        return Ad::query()->whereNull('image');
    }

    protected function show(Ad $ad): void
    {
        $this->code = $ad->code;
        $this->height = (string) $ad->height;
    }

    protected function rulesForOwn(): array
    {
        return [
            'code' => $this->codeRules(),
            'height' => ['nullable', 'integer', 'between:1,2000'],
        ];
    }

    protected function write(Ad $ad, array $values): void
    {
        $ad->fill($values + [
            'code' => $this->code,
            'height' => $this->height === '' ? null : (int) $this->height,
        ])->save();
    }

    protected function trimmed(): array
    {
        return ['height'];
    }

    protected function messages(): array
    {
        return [
            'code.required' => 'Paste the code your ad network gave you.',
            'code.max' => 'The code can have up to '.number_format(self::MAX_CODE).' characters.',
            'height.*' => 'Enter a height from 1 to 2000 pixels, or leave it empty.',
        ] + parent::messages();
    }

    /** @return list<mixed> */
    private function codeRules(): array
    {
        return ['bail', 'required', 'string', 'max:'.self::MAX_CODE, function (string $attribute, string $code, Closure $fail): void {
            if (($problem = CodeCheck::problem($code)) !== null) {
                $fail("This code would break the pages it is on. {$problem} Copy all of it from your network again.");
            }
        }];
    }
}
