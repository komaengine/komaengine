<fieldset>
    <legend class="{{ $label }}">Where it shows</legend>
    <div class="grid gap-2 sm:grid-cols-2">
        @foreach (\KomaEngine\KomaAds\Ad::SPOTS as $place => [$title, $where])
            <label class="flex items-start gap-2 rounded-[10px] border border-line px-3 py-2.5">
                <input type="checkbox" wire:model="spots" value="{{ $place }}" class="mt-0.5 h-4 w-4 shrink-0 rounded accent-koma">
                <span>
                    <span class="block text-[13px] font-semibold">{{ $title }}</span>
                    <span class="block text-[12px] leading-5 text-muted">{{ $where }}</span>
                </span>
            </label>
        @endforeach
    </div>
    @error('spots*') <p class="{{ $error }}">{{ $message }}</p> @enderror
</fieldset>

<div x-show="$wire.spots.includes('reader-between')" x-cloak class="rounded-[10px] bg-paper p-3.5">
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <label for="koma-ad-after" class="{{ $label }}">Between pages: first after page</label>
            <input id="koma-ad-after" type="number" min="1" max="9999" wire:model="afterPage" aria-invalid="{{ $errors->has('afterPage') ? 'true' : 'false' }}" aria-describedby="koma-ad-after-error" class="{{ $input }}">
            @error('afterPage') <p id="koma-ad-after-error" class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="koma-ad-every" class="{{ $label }}">Then again every (pages)</label>
            <input id="koma-ad-every" type="number" min="1" max="9999" wire:model="everyPages" aria-invalid="{{ $errors->has('everyPages') ? 'true' : 'false' }}" aria-describedby="koma-ad-every-help koma-ad-every-error" class="{{ $input }}">
            @error('everyPages') <p id="koma-ad-every-error" class="{{ $error }}">{{ $message }}</p> @enderror
        </div>
    </div>
    <p id="koma-ad-every-help" class="{{ $help }}">Leave the second one empty to show it once in a chapter.{{ $onceMore ?? '' }}</p>
</div>

<div class="grid gap-4 sm:grid-cols-2">
    <div>
        <label for="koma-ad-starts" class="{{ $label }}">First day</label>
        <input id="koma-ad-starts" type="date" wire:model="startsOn" aria-invalid="{{ $errors->has('startsOn') ? 'true' : 'false' }}" aria-describedby="koma-ad-days-help koma-ad-starts-error" class="{{ $input }}">
        @error('startsOn') <p id="koma-ad-starts-error" class="{{ $error }}">{{ $message }}</p> @enderror
    </div>
    <div>
        <label for="koma-ad-ends" class="{{ $label }}">Last day</label>
        <input id="koma-ad-ends" type="date" wire:model="endsOn" aria-invalid="{{ $errors->has('endsOn') ? 'true' : 'false' }}" aria-describedby="koma-ad-days-help koma-ad-ends-error" class="{{ $input }}">
        @error('endsOn') <p id="koma-ad-ends-error" class="{{ $error }}">{{ $message }}</p> @enderror
    </div>
    <p id="koma-ad-days-help" class="text-[12px] leading-5 text-muted sm:col-span-2">Both days are included, in {{ config('app.timezone') }} time. Leave them empty to show the {{ $thing }} until you turn it off.</p>
</div>
