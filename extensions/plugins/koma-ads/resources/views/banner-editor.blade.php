<div class="flex flex-col gap-5">
    @include('koma-ads::advertising-off')

    <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[1fr_300px]">
        <form wire:submit="save" novalidate class="flex flex-col gap-5 rounded-2xl border border-line bg-white p-5" x-data>
            @include('koma-ads::parts.name')

            <div>
                <label for="koma-ad-image" class="{{ $label }}">Image</label>
                @if ($image?->isPreviewable())
                    <img src="{{ $image->temporaryUrl() }}" alt="The new image" style="max-height: 16rem;" class="mb-2 block max-w-full rounded-[10px] border border-line">
                @elseif ($saved)
                    <img src="{{ $saved->imageUrl() }}" alt="The image now" width="{{ $saved->image_width }}" height="{{ $saved->image_height }}" style="max-height: 16rem;" class="mb-2 block w-auto max-w-full rounded-[10px] border border-line">
                @endif
                <label for="koma-ad-image" class="inline-block cursor-pointer rounded-[9px] border border-line bg-white px-4 py-2 text-[12.5px] font-bold hover:border-koma focus-within:border-koma">
                    <span wire:loading.remove wire:target="image">{{ $image || $saved ? 'Replace…' : 'Choose a file…' }}</span>
                    <span wire:loading wire:target="image">Uploading…</span>
                    <input id="koma-ad-image" type="file" wire:model="image" accept="image/jpeg,image/png,image/webp" aria-invalid="{{ $errors->has('image') ? 'true' : 'false' }}" aria-describedby="koma-ad-image-help koma-ad-image-error" class="sr-only">
                </label>
                <p id="koma-ad-image-help" class="{{ $help }}">A JPEG, PNG, or WebP image of up to 8 MB that does not move. It shows at its own size, or smaller where there is less room.</p>
                @error('image') <p id="koma-ad-image-error" class="{{ $error }}">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="koma-ad-link" class="{{ $label }}">Link</label>
                <input id="koma-ad-link" type="url" wire:model="link" maxlength="2000" autocomplete="off" placeholder="https://" aria-invalid="{{ $errors->has('link') ? 'true' : 'false' }}" aria-describedby="koma-ad-link-help koma-ad-link-error" class="{{ $input }}">
                <p id="koma-ad-link-help" class="{{ $help }}">The page your sponsor wants readers to open. It opens in a new tab.</p>
                @error('link') <p id="koma-ad-link-error" class="{{ $error }}">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="koma-ad-alt" class="{{ $label }}">What the banner says</label>
                <input id="koma-ad-alt" type="text" wire:model="alt" maxlength="200" autocomplete="off" aria-invalid="{{ $errors->has('alt') ? 'true' : 'false' }}" aria-describedby="koma-ad-alt-help koma-ad-alt-error" class="{{ $input }}">
                <p id="koma-ad-alt-help" class="{{ $help }}">Read aloud to readers who cannot see the image. For example: Harbor Books, new manga every Friday.</p>
                @error('alt') <p id="koma-ad-alt-error" class="{{ $error }}">{{ $message }}</p> @enderror
            </div>

            @include('koma-ads::parts.where-and-when', ['thing' => 'banner'])

            @include('koma-ads::parts.finish', ['thing' => 'banner', 'matureNote' => 'Ask your sponsor before you turn this on.'])
        </form>

        <section class="rounded-2xl border border-line bg-white p-[18px]" aria-labelledby="koma-ads-banners">
            <h2 id="koma-ads-banners" class="mb-3.5 font-display text-[15px] font-extrabold">About banners</h2>
            <ul class="flex flex-col gap-3 text-[12.5px] leading-5 text-muted">
                <li><strong>For sponsors you deal with yourself.</strong> You agree on the price and the days with them. KomaEngine takes no part in it.</li>
                <li><strong>Readers see that it is an ad.</strong> The word Sponsored is above every banner, and search engines are told that the link is paid for.</li>
                <li><strong>Views and clicks are counted by day,</strong> and nothing about who saw or clicked it is kept.</li>
                <li><strong>Banners take turns</strong> with your other ads in the same place.</li>
            </ul>
            <p class="mt-4 text-[12.5px] leading-5 text-muted"><a href="{{ config('koma.docs_url') }}/koma-ads.md#add-a-sponsors-banner" target="_blank" rel="noopener" class="font-semibold text-koma underline">Read the guide</a></p>
        </section>
    </div>
</div>
