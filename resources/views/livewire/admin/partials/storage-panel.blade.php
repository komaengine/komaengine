{{-- Settings → Media & Storage: where media is kept, the bucket settings
     (read-only when the server environment sets them), Test connection, the
     switch for a site with no media yet, and the migration card that moves
     a site's media. On a local site with no bucket saved, Provider starts at
     "Disabled (local storage)" and the rest of the bucket form stays hidden
     until a provider is picked. A saved secret never reaches the browser: its
     field holds the mask until it is replaced. --}}
@php
    $settingsManaged = $storage['managed_by'] === \App\Media\MediaStorage::SETTINGS;
    $field = fn (string $key) => \App\Engine\Settings\SettingsSchema::fields()[$key];
    $hints = $storage['hints'];
    $rowClass = 'flex flex-col gap-0.5 sm:flex-row sm:justify-between sm:gap-3';
    $bucketOpen = $storage['bucket_open'];
@endphp
<section class="rounded-2xl border border-line bg-white p-[22px]" data-testid="storage-panel">
    <h2 class="mb-4 font-display text-base font-extrabold">Storage</h2>

    {{-- Where media is now, and its last check --}}
    <dl class="flex flex-col gap-2.5 rounded-[10px] border border-line bg-[#faf8f6] p-4 text-[13px]">
        <div class="{{ $rowClass }}">
            <dt class="shrink-0 text-muted">Media is kept in</dt>
            <dd class="break-words font-mono font-semibold sm:text-right" data-testid="storage-bucket">{{ $storage['summary'] }}</dd>
        </div>
        @if ($storage['status'])
            <div class="{{ $rowClass }}">
                <dt class="shrink-0 text-muted">Last check</dt>
                <dd @class(['font-semibold sm:text-right', 'text-[oklch(0.38_0.1_150)]' => $storage['status']['ready'], 'text-[#8a2f25]' => ! $storage['status']['ready']]) data-testid="storage-bucket-status">
                    {{ $storage['status']['ready'] ? 'Reachable' : $storage['status']['problem'] }}
                    @if ($storage['status']['checked_at'])
                        <span class="block text-[12px] font-normal text-faint">{{ \Illuminate\Support\Carbon::createFromTimestamp($storage['status']['checked_at'])->diffForHumans() }}</span>
                    @endif
                </dd>
            </div>
            @foreach ($storage['status']['warnings'] as $warning)
                <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">Warning</dt><dd class="font-semibold text-[#8a2f25] sm:text-right">{{ $warning }}</dd></div>
            @endforeach
        @endif
    </dl>

    @if ($settingsManaged)
        {{-- The bucket settings: saved with the tab, checked by Test connection --}}
        <h3 @class(['mt-5 text-[13.5px] font-bold', 'mb-1' => $bucketOpen, 'mb-3' => ! $bucketOpen])>Bucket</h3>
        @if ($bucketOpen)
            <p class="mb-4 text-[12px] leading-4 text-faint">
                A private Amazon S3 or S3-compatible bucket. Readers still get every image through this site, with the same access checks. Saving these values does not move media; the switch or the move below does.
            </p>
        @endif

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="flex flex-col gap-1.5 sm:col-span-2">
                <label for="setting-media-s3-provider" class="text-[12px] font-bold uppercase tracking-wide text-muted">Provider</label>
                <select id="setting-media-s3-provider" wire:model.live="storageProvider" class="{{ $inputClass }} font-semibold">
                    @if ($storage['bucket_optional'])
                        <option value="">Disabled (local storage)</option>
                    @endif
                    @foreach ($field('media_s3_provider')['options'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
                <span class="text-[12px] leading-4 text-faint" data-testid="storage-provider-hint">
                    {{ $bucketOpen ? $hints['note'].' Every value stays editable.' : 'Media stays on this server\'s disk. Pick a provider to set up a bucket.' }}
                </span>
                @error('values.media_s3_provider')<p class="text-[12px] font-semibold text-koma">{{ $message }}</p>@enderror
            </div>

            @if ($bucketOpen)

            @foreach (['media_s3_endpoint' => $hints['endpoint'], 'media_s3_region' => $hints['region'], 'media_s3_bucket' => 'my-komaengine-media', 'media_s3_prefix' => 'komaengine', 'media_s3_access_key_id' => ''] as $key => $placeholder)
                @php $fieldId = 'setting-'.str_replace('_', '-', $key); @endphp
                <div @class(['flex flex-col gap-1.5', 'sm:col-span-2' => in_array($key, ['media_s3_endpoint', 'media_s3_prefix'], true)])>
                    <label for="{{ $fieldId }}" class="text-[12px] font-bold uppercase tracking-wide text-muted">{{ $field($key)['label'] }}</label>
                    @isset($field($key)['help'])<span class="-mt-1 text-[12px] leading-4 text-faint">{{ $field($key)['help'] }}</span>@endisset
                    <input id="{{ $fieldId }}" type="text" wire:model="values.{{ $key }}" placeholder="{{ $placeholder }}"
                        autocomplete="off" spellcheck="false" class="{{ $inputClass }} font-mono">
                    @error('values.'.$key)<p class="text-[12px] font-semibold text-koma">{{ $message }}</p>@enderror
                </div>
            @endforeach

            <div class="flex flex-col gap-1.5">
                <label for="setting-media-s3-secret-access-key" class="text-[12px] font-bold uppercase tracking-wide text-muted">{{ $field('media_s3_secret_access_key')['label'] }}</label>
                {{-- Clear the mask on focus so typing replaces the saved secret
                     instead of appending to a row of dots. --}}
                <input id="setting-media-s3-secret-access-key" type="password" wire:model="values.media_s3_secret_access_key" autocomplete="new-password"
                    x-on:focus="if ($event.target.value === @js(\App\Livewire\Admin\Settings::SECRET_PLACEHOLDER)) { $event.target.value = ''; $event.target.dispatchEvent(new Event('input')) }"
                    class="{{ $inputClass }}">
                @error('values.media_s3_secret_access_key')<p class="text-[12px] font-semibold text-koma">{{ $message }}</p>@enderror
            </div>
            <p class="-mt-2 text-[12px] leading-4 text-faint sm:col-span-2">{{ $field('media_s3_secret_access_key')['help'] }}</p>

            <label class="flex cursor-pointer items-center justify-between gap-4 rounded-[10px] border border-line bg-[#faf8f6] px-4 py-3 sm:col-span-2">
                <span>
                    <span class="block text-[13.5px] font-bold">{{ $field('media_s3_path_style')['label'] }}</span>
                    <span class="mt-0.5 block text-[12px] leading-4 text-faint">{{ $field('media_s3_path_style')['help'] }}</span>
                </span>
                <input type="checkbox" wire:model="values.media_s3_path_style" class="h-5 w-5 shrink-0 rounded accent-koma">
            </label>
            @endif
        </div>
    @else
        {{-- The environment's bucket, read-only: never a key or a secret --}}
        <h3 class="mb-1 mt-5 text-[13.5px] font-bold">Bucket</h3>
        <p class="mb-3 text-[12px] leading-4 text-faint" data-testid="storage-environment-note">
            Set by the server environment (MEDIA_DISK_DRIVER and the MEDIA_S3_* values), so it cannot be changed here. See docs/storage.md.
        </p>
        @if ($storage['environment']['problem'])
            <p class="rounded-[10px] border border-line bg-[#faf8f6] p-4 text-[12.5px] font-semibold text-[#8a2f25]">{{ $storage['environment']['problem'] }}</p>
        @else
            <dl class="flex flex-col gap-2.5 text-[13px]">
                @foreach ($storage['environment']['rows'] as $label => $value)
                    <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">{{ $label }}</dt><dd class="break-words font-mono font-semibold sm:text-right">{{ $value }}</dd></div>
                @endforeach
            </dl>
        @endif
    @endif

    @error('storage')<p class="mt-4 rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 text-[12.5px] font-semibold text-[#6d3329]" role="alert" data-testid="storage-error">{{ $message }}</p>@enderror

    {{-- Test connection --}}
    @if ($settingsManaged ? $bucketOpen : ! $storage['environment']['problem'])
        <div class="mt-4 flex flex-col gap-3 rounded-[10px] border border-line bg-[#faf8f6] p-4 text-[12.5px] sm:flex-row sm:items-center">
            <button type="button" wire:click="testStorage" wire:loading.attr="disabled" wire:target="testStorage"
                class="shrink-0 rounded-[9px] border border-line bg-white px-4 py-2 font-bold hover:border-koma disabled:opacity-60">
                <span wire:loading.remove wire:target="testStorage">Test connection</span>
                <span wire:loading wire:target="testStorage">Testing…</span>
            </button>
            <span class="leading-4 text-faint">
                @if ($settingsManaged)
                    Tests the values above before you save them: writes, reads, lists, and deletes a small file under the prefix's .koma/ folder.
                @else
                    Writes, reads, lists, and deletes a small file under the prefix's .koma/ folder.
                @endif
            </span>
        </div>
    @endif

    @if ($storageTest && $bucketOpen)
        <div role="status" data-testid="storage-test-result" @class([
            'mt-3 rounded-[10px] px-4 py-3 text-[12.5px] leading-5',
            'bg-[oklch(0.7_0.13_150_/_0.12)] text-[oklch(0.38_0.1_150)]' => $storageTest['ready'],
            'border border-koma/25 bg-koma-soft/50 text-[#6d3329]' => ! $storageTest['ready'],
        ])>
            <p class="font-semibold">{{ $storageTest['message'] }}</p>
            @if ($storageTest['prefix'] ?? null)<p class="mt-1">{{ $storageTest['prefix'] }}</p>@endif
            @foreach ($storageTest['warnings'] ?? [] as $warning)
                <p class="mt-1 font-semibold text-[#8a2f25]">{{ $warning }}</p>
            @endforeach
        </div>
    @endif

    {{-- Switch: only a site with no media; one with media is moved by the migration card --}}
    @if ($storage['switch'] && $bucketOpen)
        @php $toBucket = $storage['switch']['to'] === 'bucket'; @endphp
        <div class="mt-4 rounded-[10px] border border-dashed border-line p-4 text-[12.5px] leading-5" data-testid="storage-switch">
            @if (! $storage['switch']['ready'])
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <button type="button" disabled class="shrink-0 cursor-not-allowed rounded-[9px] border border-line bg-line-soft px-4 py-2 font-bold text-faint">Switch to the bucket</button>
                    <span class="text-faint">The button will enable after you test and save your bucket settings. It will move your current local media to the new provider.</span>
                </div>
            @else
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <button type="button" wire:click="switchStorage('{{ $storage['switch']['to'] }}')" wire:loading.attr="disabled" wire:target="switchStorage"
                        wire:confirm="{{ $toBucket ? 'Keep media in the saved bucket from now on? New uploads go to the bucket.' : 'Keep media on the local disk from now on? New uploads go to storage/app/media.' }}"
                        class="shrink-0 rounded-[9px] border border-line bg-white px-4 py-2 font-bold hover:border-koma disabled:opacity-60">
                        {{ $toBucket ? 'Switch to the bucket' : 'Switch to the local disk' }}
                    </button>
                    <span class="text-faint">
                        This site has no media yet, so nothing needs copying. The switch checks the saved {{ $toBucket ? 'bucket' : 'values' }} first{{ $toBucket ? ' and marks its prefix as this site\'s' : '' }}.
                    </span>
                </div>
            @endif
        </div>
    @endif

    {{-- Move media that is already there: plan, progress, finish, prune --}}
    @if ($storage['migration']['show'] && $bucketOpen)
        @include('livewire.admin.partials.media-migration-card')
    @endif

    {{-- CDN: media that anyone may see, linked on a CDN that pulls it from this site --}}
    <h3 class="mb-1 mt-6 text-[13.5px] font-bold">CDN</h3>
    <p class="mb-3 text-[12px] leading-4 text-faint" data-testid="storage-cdn-note">
        Optional. Public covers, pages, and branding load from your CDN, which may cache them for up to an hour. Paid and private images always come from this site.
        <a href="https://komaengine.com/docs/" target="_blank" rel="noopener noreferrer" class="font-bold text-koma underline">CDN guide</a>
    </p>
    @if ($storage['cdn'])
        <dl class="flex flex-col gap-2.5 text-[13px]">
            <div class="{{ $rowClass }}">
                <dt class="shrink-0 text-muted">{{ $field('media_cdn_url')['label'] }}</dt>
                <dd class="break-words font-mono font-semibold sm:text-right" data-testid="storage-cdn">{{ $storage['cdn']['address'] }}</dd>
            </div>
        </dl>
        <p class="mt-2 text-[12px] leading-4 text-faint" data-testid="storage-cdn-environment">Set by the server environment (MEDIA_CDN_URL), so it cannot be changed here.</p>
        @if ($storage['cdn']['problem'])
            <p class="mt-2 rounded-[10px] border border-line bg-[#faf8f6] p-4 text-[12.5px] font-semibold text-[#8a2f25]" data-testid="storage-cdn-problem">MEDIA_CDN_URL cannot be used, so every image comes from this site: {{ $storage['cdn']['problem'] }}</p>
        @endif
    @else
        <div class="flex flex-col gap-1.5">
            <label for="setting-media-cdn-url" class="text-[12px] font-bold uppercase tracking-wide text-muted">{{ $field('media_cdn_url')['label'] }}</label>
            <span class="-mt-1 text-[12px] leading-4 text-faint">An https:// address with no path, such as https://cdn.example.com. Leave it empty to serve every image from this site.</span>
            <input id="setting-media-cdn-url" type="url" wire:model="values.media_cdn_url" placeholder="https://cdn.example.com"
                autocomplete="off" spellcheck="false" class="{{ $inputClass }} font-mono">
            @error('values.media_cdn_url')<p class="text-[12px] font-semibold text-koma">{{ $message }}</p>@enderror
        </div>
    @endif

    {{-- How much media this site keeps, wherever it is --}}
    <dl class="mt-4 flex flex-col gap-2.5 text-[13px]">
        <div class="{{ $rowClass }}"><dt class="text-muted">Media stored</dt><dd class="font-mono font-semibold">{{ \Illuminate\Support\Number::fileSize($storage['used_bytes']) }}</dd></div>
    </dl>
</section>
