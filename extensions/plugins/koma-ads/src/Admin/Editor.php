<?php

namespace KomaEngine\KomaAds\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\KomaAdsPlugin;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * What the editor for pasted code and the one for banners share: the name,
 * and where and when it shows.
 */
abstract class Editor extends Component
{
    /** How both editors look. Their views and the parts in them use these by name. */
    protected const STYLES = [
        'input' => 'h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma',
        'label' => 'mb-1.5 block text-[12.5px] font-bold',
        'help' => 'mt-1.5 text-[12px] leading-5 text-muted',
        'error' => 'mt-1.5 text-[12px] font-semibold text-[#9a382d]',
    ];

    #[Locked]
    public ?int $adId = null;

    public string $name = '';

    public bool $enabled = true;

    /** @var list<string> */
    public array $spots = [];

    public string $afterPage = '3';

    public string $everyPages = '';

    public bool $onMature = false;

    public string $startsOn = '';

    public string $endsOn = '';

    /** The ads that this editor is for. */
    abstract protected function ads(): Builder;

    /** Fills the editor's own fields. */
    abstract protected function show(Ad $ad): void;

    /** @return array<string, list<mixed>> the rules for its own fields */
    abstract protected function rulesForOwn(): array;

    /** Saves the ad, with `$values` for the shared fields and its own. */
    abstract protected function write(Ad $ad, array $values): void;

    public function mount(?string $ad = null): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        if ($ad === null) {
            return;
        }

        $saved = $this->ads()->findOrFail((int) $ad);
        $this->adId = $saved->id;
        $this->name = $saved->name;
        $this->enabled = $saved->enabled;
        $this->spots = $saved->spots;
        $this->afterPage = (string) ($saved->after_page ?? $this->afterPage);
        $this->everyPages = (string) $saved->every_pages;
        $this->onMature = $saved->on_mature;
        $this->startsOn = (string) $saved->starts_on;
        $this->endsOn = (string) $saved->ends_on;
        $this->show($saved);
    }

    public function save(): void
    {
        Gate::authorize(KomaAdsPlugin::CAPABILITY);

        foreach (['name', 'afterPage', 'everyPages', 'startsOn', 'endsOn', ...$this->trimmed()] as $field) {
            $this->{$field} = trim($this->{$field});
        }
        $between = in_array('reader-between', $this->spots, true);
        $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'enabled' => ['boolean'],
            'spots' => ['required', 'array'],
            'spots.*' => ['string', Rule::in(array_keys(Ad::SPOTS))],
            'afterPage' => $between ? ['required', 'integer', 'between:1,9999'] : [],
            'everyPages' => $between ? ['nullable', 'integer', 'between:1,9999'] : [],
            'onMature' => ['boolean'],
            'startsOn' => ['nullable', 'date_format:Y-m-d'],
            'endsOn' => ['nullable', 'date_format:Y-m-d', ...($this->startsOn === '' ? [] : ['after_or_equal:startsOn'])],
        ] + $this->rulesForOwn(), $this->messages());

        $ad = $this->adId === null ? new Ad : $this->ads()->find($this->adId);

        if ($ad === null) {
            session()->flash('error', 'That ad was deleted while you were changing it, so nothing was saved.');
        } else {
            $this->write($ad, [
                'name' => $this->name,
                'enabled' => $this->enabled,
                // In the order of the list, whatever order they were ticked in.
                'spots' => array_values(array_intersect(array_keys(Ad::SPOTS), $this->spots)),
                'after_page' => $between ? (int) $this->afterPage : null,
                'every_pages' => $between && $this->everyPages !== '' ? (int) $this->everyPages : null,
                'on_mature' => $this->onMature,
                'starts_on' => $this->startsOn ?: null,
                'ends_on' => $this->endsOn ?: null,
            ]);
            session()->flash('status', "\"{$ad->name}\" was saved.");
        }

        $this->redirectRoute('admin.plugin.koma-ads.ads');
    }

    /** @return list<string> its own fields in which spaces around the text do not count */
    protected function trimmed(): array
    {
        return [];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'name.*' => 'Give the ad a name of up to 100 characters.',
            'spots.required' => 'Choose at least one place.',
            'spots.*' => 'Choose only places from the list.',
            'afterPage.*' => 'Enter a page number from 1 to 9999.',
            'everyPages.*' => 'Enter a number of pages from 1 to 9999, or leave it empty.',
            'startsOn.*' => 'Choose a day, or leave it empty.',
            'endsOn.after_or_equal' => 'The last day cannot be before the first.',
            'endsOn.*' => 'Choose a day, or leave it empty.',
        ];
    }
}
