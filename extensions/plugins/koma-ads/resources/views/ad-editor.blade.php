<div class="flex flex-col gap-5">
    @include('koma-ads::advertising-off')

    <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[1fr_300px]">
        <div class="flex min-w-0 flex-col gap-5">
            <form wire:submit="save" novalidate class="flex flex-col gap-5 rounded-2xl border border-line bg-white p-5" x-data>
                @include('koma-ads::parts.name')

                <div>
                    <label for="koma-ad-code" class="{{ $label }}">Code</label>
                    <textarea id="koma-ad-code" wire:model="code" rows="9" spellcheck="false" autocomplete="off" aria-invalid="{{ $errors->has('code') ? 'true' : 'false' }}" aria-describedby="koma-ad-code-help koma-ad-code-error" class="w-full rounded-[9px] border border-line px-3 py-2 font-mono text-[12px] outline-none focus:border-koma"></textarea>
                    <p id="koma-ad-code-help" class="{{ $help }}">Paste all of the code your ad network gave you, exactly as it is. It will run in your readers' browsers, so use only a network you trust.</p>
                    @error('code') <p id="koma-ad-code-error" class="{{ $error }}">{{ $message }}</p> @enderror
                </div>

                @include('koma-ads::parts.where-and-when', ['thing' => 'ad', 'onceMore' => ' Some networks do not allow the same code twice on a page.'])

                <div>
                    <label for="koma-ad-height" class="{{ $label }}">Reserved height (pixels)</label>
                    <input id="koma-ad-height" type="number" min="1" max="2000" wire:model="height" aria-invalid="{{ $errors->has('height') ? 'true' : 'false' }}" aria-describedby="koma-ad-height-help koma-ad-height-error" class="{{ $input }}">
                    <p id="koma-ad-height-help" class="{{ $help }}">Keeps the page from jumping when the ad loads. Use the height of your ad, such as 250. Leave it empty if the height varies.</p>
                    @error('height') <p id="koma-ad-height-error" class="{{ $error }}">{{ $message }}</p> @enderror
                </div>

                @include('koma-ads::parts.finish', ['thing' => 'ad', 'matureNote' => 'Many networks do not allow their ads beside mature work.'])
            </form>

            <section class="rounded-2xl border border-line bg-white p-5" aria-labelledby="koma-ad-preview">
                <h2 id="koma-ad-preview" class="font-display text-base font-extrabold">Preview</h2>
                <p class="mt-1 text-[12.5px] leading-5 text-muted">Runs the code above in a closed frame that cannot reach your site or your account. Many networks show nothing here, because the frame is not a page of your site. That does not mean the code is wrong.</p>
                <button type="button" wire:click="showPreview" wire:loading.attr="disabled" class="mt-3 rounded-[8px] border border-line bg-white px-3.5 py-2 text-[12.5px] font-semibold hover:border-koma disabled:opacity-60">{{ $preview === '' ? 'Run the preview' : 'Run it again' }}</button>
                @if ($preview !== '')
                    <iframe wire:key="koma-ad-preview-{{ $previews }}" title="Preview of the ad" sandbox="allow-scripts" referrerpolicy="no-referrer" srcdoc="{{ $preview }}" height="{{ min(600, max(120, (int) $height + 20)) }}" class="mt-3 block w-full rounded-[10px] border border-line bg-white"></iframe>
                @endif
            </section>
        </div>

        @include('koma-ads::good-to-know')
    </div>
</div>
