{{-- Settings → Media & Storage: the mark drawn on new pages. The preview asks
     the server for the form's mark, saved or not, on one of the site's pages. --}}
@php
    use App\Media\Watermark\Mark;
    use App\Media\Watermark\Watermark;

    $field = fn (string $key) => \App\Engine\Settings\SettingsSchema::fields()[$key];
    $labelClass = 'text-[12px] font-bold uppercase tracking-wide text-muted';
    $errorClass = 'text-[12px] font-semibold text-koma';
@endphp
<section class="rounded-2xl border border-line bg-white p-[22px]" data-testid="watermark-panel"
    x-data="{
        image: '', caption: '', problem: '', busy: false, timer: null, asked: 0,
        get kind() { return $wire.values.watermark_kind },
        ask() {
            clearTimeout(this.timer);
            if (this.kind !== 'off') { this.busy = true; this.timer = setTimeout(() => this.load(), 400); }
        },
        async load() {
            const asked = ++this.asked;
            let answer;
            try { answer = await $wire.previewWatermark(); } catch { answer = { problem: 'The preview could not be made.' }; }
            if (asked !== this.asked) return;
            this.image = answer.image ?? '';
            this.caption = answer.caption ?? '';
            this.problem = answer.problem ?? '';
            this.busy = false;
        },
    }"
    x-init="ask(); $watch('[$wire.values.watermark_kind, $wire.values.watermark_text, $wire.values.watermark_position, $wire.values.watermark_size, $wire.values.watermark_opacity].join()', () => ask())"
    x-on:watermark-logo-changed.window="ask()">
    <h2 class="mb-1 font-display text-base font-extrabold">Watermark</h2>
    <p class="mb-4 text-[12.5px] leading-5 text-faint">
        Draws your logo or a line of text on each new page, from the upload page, the upload API, and imports. Readers get the marked copy; the original stays beside it, and exported series contain the originals.
    </p>

    <div class="flex flex-col gap-4">
        <div class="flex flex-col gap-1.5">
            <label for="setting-watermark-kind" class="{{ $labelClass }}">Mark new pages with</label>
            <select id="setting-watermark-kind" wire:model="values.watermark_kind" class="{{ $inputClass }} font-semibold"
                @if ($watermark['text_problem']) aria-describedby="watermark-unavailable" @endif>
                <option value="{{ Watermark::OFF }}">Nothing (off)</option>
                {{-- A saved choice stays listed, or the form would show another one. --}}
                @if (! $watermark['problem'] || $values[Watermark::KIND] === Mark::LOGO)
                    <option value="{{ Mark::LOGO }}">A logo</option>
                @endif
                @if (! $watermark['text_problem'] || $values[Watermark::KIND] === Mark::TEXT)
                    <option value="{{ Mark::TEXT }}">A line of text</option>
                @endif
            </select>
            @if ($watermark['text_problem'])
                <p id="watermark-unavailable" class="text-[12px] leading-4 text-faint" data-testid="watermark-unavailable">
                    {{ $watermark['problem'] ?? 'Text is not available: this server\'s PHP cannot draw it. It needs the GD extension with FreeType. A logo works without it.' }}
                </p>
            @endif
            @error('values.watermark_kind')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        {{-- The logo: stored as soon as it is picked, and never shown at a public address --}}
        <div x-show="kind === 'logo'" x-cloak class="flex flex-col gap-2" data-testid="watermark-logo">
            <span class="{{ $labelClass }}">Logo</span>
            <span class="-mt-1 text-[12px] leading-4 text-faint">A PNG or WebP with a transparent background works best. JPEG is accepted too. Up to 4 MB; scaled to fit 1,200 × 1,200 pixels. It is separate from the site logo.</span>
            <div class="flex flex-wrap items-center gap-2">
                <label for="watermark-upload" class="cursor-pointer rounded-[9px] border border-line bg-white px-4 py-2 text-[12.5px] font-bold hover:border-koma focus-within:border-koma">
                    <span wire:loading.remove wire:target="watermarkUpload">{{ $watermark['logo'] ? 'Replace…' : 'Upload…' }}</span>
                    <span wire:loading wire:target="watermarkUpload">Uploading…</span>
                    <input id="watermark-upload" type="file" wire:model="watermarkUpload" accept="image/png,image/jpeg,image/webp" class="sr-only">
                </label>
                @if ($watermark['logo'])
                    <button type="button" wire:click="removeWatermarkLogo" wire:confirm="Remove the watermark logo? If the watermark uses it, new pages are no longer marked. Pages that carry it stay as they are."
                        class="rounded-[9px] border border-line bg-white px-4 py-2 text-[12.5px] font-bold text-[#9a382d] hover:bg-koma-soft">Remove</button>
                    <span class="text-[12px] text-muted">{{ number_format($watermark['logo']['width']) }} × {{ number_format($watermark['logo']['height']) }} pixels</span>
                @endif
            </div>
            @error('watermarkUpload')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <div x-show="kind === 'text'" x-cloak class="flex flex-col gap-1.5">
            <label for="setting-watermark-text" class="{{ $labelClass }}">Text</label>
            <input id="setting-watermark-text" type="text" wire:model="values.watermark_text" maxlength="{{ Mark::MAX_TEXT }}" placeholder="{{ parse_url(url('/'), PHP_URL_HOST) }}" autocomplete="off" class="{{ $inputClass }}">
            @error('values.watermark_text')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
        </div>

        <div x-show="kind !== 'off'" x-cloak class="grid gap-4 sm:grid-cols-3">
            <div class="flex flex-col gap-1.5">
                <label for="setting-watermark-position" class="{{ $labelClass }}">Position</label>
                <select id="setting-watermark-position" wire:model="values.watermark_position" class="{{ $inputClass }} font-semibold">
                    @foreach ($field(Watermark::POSITION)['options'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                @error('values.watermark_position')<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
            </div>
            @foreach ([[Watermark::SIZE, 'Size', Mark::MIN_SIZE, Mark::MAX_SIZE, 'of the page\'s width'], [Watermark::OPACITY, 'Opacity', Mark::MIN_OPACITY, 100, '']] as [$key, $label, $min, $max, $unit])
                @php $fieldId = 'setting-'.str_replace('_', '-', $key); @endphp
                <div class="flex flex-col gap-1.5">
                    <div class="flex justify-between gap-2">
                        <label for="{{ $fieldId }}" class="{{ $labelClass }}">{{ $label }}</label>
                        <span class="text-[12px] text-muted" aria-hidden="true"><span x-text="$wire.values.{{ $key }}">{{ $values[$key] }}</span>%{{ $unit === '' ? '' : ' '.$unit }}</span>
                    </div>
                    <input id="{{ $fieldId }}" type="range" min="{{ $min }}" max="{{ $max }}" step="1" wire:model="values.{{ $key }}"
                        x-bind:aria-valuetext="$wire.values.{{ $key }} + '%{{ $unit === '' ? '' : ' of the width of the page' }}'"
                        class="h-[42px] w-full accent-koma">
                    @error('values.'.$key)<p class="{{ $errorClass }}">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>

        {{-- The preview. Livewire leaves it alone, so a save does not blank it. --}}
        <div x-show="kind !== 'off'" x-cloak wire:ignore data-testid="watermark-preview">
            <h3 class="mb-2 {{ $labelClass }}">Preview</h3>
            <div class="flex min-h-[180px] items-center justify-center rounded-[10px] border border-line bg-[#f1eeea] p-3" x-bind:aria-busy="busy">
                <template x-if="image">
                    <img x-bind:src="image" x-bind:class="busy && 'opacity-60'" alt="A page with the watermark as set above" class="max-h-[640px] max-w-full object-contain">
                </template>
                <p x-show="! image && busy" class="text-[12.5px] font-semibold text-muted">Drawing the preview…</p>
                <p x-show="! busy && problem" x-text="problem" role="status" data-testid="watermark-preview-problem" class="max-w-md text-center text-[12.5px] font-semibold text-[#8a2f25]"></p>
            </div>
            <p x-show="caption" x-text="caption" class="mt-2 text-[12px] leading-4 text-faint" data-testid="watermark-preview-caption"></p>
        </div>

        <div x-show="kind !== 'off'" x-cloak class="rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 text-[12.5px] leading-5 text-[#6d3329]" data-testid="watermark-warnings">
            <p class="font-bold">What to expect</p>
            <ul class="mt-1 list-disc pl-5">
                <li>A marked page takes about twice the storage, because its original is kept. Backups grow the same way.</li>
                <li>Uploads take about twice as long to process. If a long upload runs out of time, the queue worker marks its last pages a little later.</li>
                <li>Only new pages are marked. Pages already on this site stay as they are until you add it to them below.</li>
            </ul>
        </div>

        @if ($brandingNotice)
            <p role="status" data-testid="watermark-notice" class="rounded-[10px] bg-[oklch(0.7_0.13_150_/_0.12)] px-4 py-3 text-[13px] font-semibold text-[oklch(0.38_0.1_150)]">{{ $brandingNotice }}</p>
        @endif

        <livewire:admin.watermark-library wire:key="watermark-library" />
    </div>
</section>
