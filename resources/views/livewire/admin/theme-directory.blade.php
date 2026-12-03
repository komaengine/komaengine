<div class="space-y-5">
    @include('livewire.admin.partials.theme-tabs', [
        'current' => $tab,
        'allowed' => $allowed,
        'themeCount' => $themeCount,
    ])

    @include('livewire.admin.partials.notice')

    @if (! $allowed)
        {{-- The partial says why; nothing here contacts komaengine.com. --}}
    @elseif ($tab === 'add')
        <p class="text-[12.5px] leading-5 text-muted" data-testid="directory-notice">
            This page asks komaengine.com for its list of first-party themes, at most once an hour. It sends nothing about this site, and preview images are fetched and checked by your server, not your browser. Every theme is signed by KomaEngine and checked before it is installed.
        </p>

        <div class="max-w-md">
            <label for="theme-search" class="mb-1 block text-[12px] font-bold text-muted">Search themes</label>
            <input id="theme-search" type="search" wire:model.live.debounce.250ms="search" autocomplete="off"
                class="h-10 w-full border border-line bg-white px-3 text-[13.5px] focus:border-koma focus:outline-none">
        </div>

        @if ($directoryError)
            <div class="border-l-2 border-koma bg-koma-soft px-4 py-3 text-[13px] text-[#6d3329]" role="alert" data-testid="directory-error">{{ $directoryError }}</div>
        @else
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                @forelse ($entries as $entry)
                    <article class="flex flex-col overflow-hidden border border-line bg-white" wire:key="directory-{{ $entry['slug'] }}" data-testid="directory-{{ $entry['slug'] }}">
                        <div class="aspect-[16/10] overflow-hidden border-b border-line bg-[#eef5ff]">
                            @if ($entry['preview_src'])
                                <img src="{{ $entry['preview_src'] }}" alt="{{ $entry['name'] }} theme preview" class="h-full w-full object-cover" loading="lazy">
                            @else
                                <div class="relative flex h-full items-center justify-center overflow-hidden p-8 text-center"
                                    role="img" aria-label="Preview unavailable for {{ $entry['name'] }}"
                                    style="background: linear-gradient(135deg, {{ \App\Engine\Themes\ThemeManager::DEFAULT_ACCENT }} 0 22%, #f7f5f2 22% 100%)">
                                    <span class="border border-white/70 bg-white/90 px-4 py-2 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-muted shadow-sm">Preview unavailable</span>
                                </div>
                            @endif
                        </div>

                        <div class="flex flex-1 flex-col p-5">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="font-display text-[16px] font-extrabold">{{ $entry['name'] }}</h2>
                                <span class="font-mono text-[10.5px] text-faint">v{{ $entry['version'] }}</span>
                            </div>
                            <p class="mt-0.5 text-[12px] text-faint">By {{ $entry['author'] ?: 'KomaEngine' }}</p>
                            <p class="mt-3 flex-1 text-[13.5px] leading-5 text-[#57524c]">{{ $entry['description'] ?: 'No description provided.' }}</p>

                            <div class="mt-3 flex flex-wrap gap-2 font-mono text-[10.5px] text-muted">
                                <span class="border border-line bg-[#faf8f6] px-2 py-1">Koma &gt;= {{ $entry['requires']['koma'] }}</span>
                                @if ($entry['requires']['php'] ?? null)
                                    <span class="border border-line bg-[#faf8f6] px-2 py-1">PHP &gt;= {{ $entry['requires']['php'] }}</span>
                                @endif
                            </div>
                            @foreach ($entry['issues'] as $issue)
                                <p class="mt-2 text-[12px] font-semibold text-koma">{{ $issue }}</p>
                            @endforeach

                            <div class="mt-4 flex flex-wrap items-center justify-end gap-2">
                                @if ($entry['state'] === 'bundled')
                                    <span class="text-[12px] font-bold text-muted">Bundled with KomaEngine</span>
                                @elseif ($entry['state'] === 'available')
                                    <button type="button" wire:click="install('{{ $entry['slug'] }}')" wire:loading.attr="disabled"
                                        @disabled(! $entry['compatible'])
                                        class="h-9 min-w-[104px] bg-koma px-4 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:cursor-not-allowed disabled:bg-line-soft disabled:text-faint">
                                        <span wire:loading.remove wire:target="install('{{ $entry['slug'] }}')">Install</span>
                                        <span wire:loading wire:target="install('{{ $entry['slug'] }}')">Installing…</span>
                                    </button>
                                @elseif ($entry['state'] === 'update')
                                    <span class="text-[12px] text-muted">Version {{ $entry['installed_version'] }} installed</span>
                                    <button type="button" wire:click="updateTheme('{{ $entry['slug'] }}')" wire:loading.attr="disabled"
                                        @disabled(! $entry['compatible'])
                                        class="h-9 min-w-[104px] bg-koma px-4 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:cursor-not-allowed disabled:bg-line-soft disabled:text-faint">
                                        Update to {{ $entry['version'] }}
                                    </button>
                                @elseif ($entry['active'])
                                    <span class="text-[12px] font-bold text-[oklch(0.4_0.12_150)]">Installed and active</span>
                                @elseif (in_array($entry['slug'], $installedNow, true))
                                    <span class="text-[12px] font-bold text-[oklch(0.4_0.12_150)]">Installed</span>
                                    <button type="button" wire:click="activate('{{ $entry['slug'] }}')" wire:loading.attr="disabled"
                                        class="h-9 min-w-[104px] bg-koma px-4 text-[12.5px] font-bold text-white hover:bg-koma-hover">
                                        Activate
                                    </button>
                                @else
                                    <span class="text-[12px] font-bold text-[oklch(0.4_0.12_150)]">Installed</span>
                                @endif
                            </div>
                        </div>
                    </article>
                @empty
                    <div class="border border-dashed border-line bg-white px-6 py-12 text-center text-sm text-faint lg:col-span-2">
                        {{ trim($search) === '' ? 'The directory lists no themes yet.' : 'No theme matches that search.' }}
                    </div>
                @endforelse
            </div>
        @endif
    @else
        @if ($uploaded)
            <div class="border border-line bg-white p-5" data-testid="upload-result">
                <h2 class="font-display text-[15px] font-extrabold">Installed {{ $uploaded['name'] }} {{ $uploaded['version'] }}</h2>
                <p class="mt-1 text-[13px] leading-5 {{ $uploaded['verified'] ? 'text-[oklch(0.4_0.12_150)]' : 'text-[#6d3329]' }}">
                    {{ $uploaded['verified']
                        ? 'Verified: this file is the package the KomaEngine directory signed.'
                        : 'Uploaded — not verified: KomaEngine could not match this file to a signed directory package.' }}
                </p>
                <p class="mt-1 break-all font-mono text-[11px] text-faint">SHA-256 {{ $uploaded['sha256'] }}</p>
                <p class="mt-3 text-[13px]">Your site keeps its current theme until you activate this one on the <a href="{{ route('admin.themes') }}" class="font-bold text-[#8a2f25] underline">Installed</a> tab.</p>
            </div>
        @endif

        <form method="POST" action="{{ route('admin.themes.upload.store') }}" enctype="multipart/form-data" class="max-w-xl space-y-4 border border-line bg-white p-5">
            @csrf
            <p class="border-l-2 border-koma bg-koma-soft px-3 py-2.5 text-[13px] font-semibold text-[#6d3329]" data-testid="upload-warning">
                Themes run code with full access to your site. Install only themes you trust.
            </p>
            <div>
                <label for="theme-package" class="mb-1 block text-[12px] font-bold text-muted">Theme ZIP file</label>
                <input id="theme-package" name="package" type="file" accept=".zip,application/zip" required
                    @error('package') aria-invalid="true" aria-describedby="theme-package-error" @enderror
                    class="block w-full text-[13px] file:mr-3 file:border file:border-line file:bg-white file:px-3 file:py-2 file:text-[12.5px] file:font-bold">
                <p class="mt-1 text-[11.5px] text-faint">A .zip of at most {{ number_format($maxKb) }} KB, holding one folder named after the theme's slug with its theme.json.</p>
                @error('package')
                    <p id="theme-package-error" class="mt-1.5 text-[12.5px] font-semibold text-[#8a2f25]" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <button type="submit" class="h-9 bg-koma px-4 text-[12.5px] font-bold text-white hover:bg-koma-hover">Install from file</button>
        </form>
    @endif
</div>
