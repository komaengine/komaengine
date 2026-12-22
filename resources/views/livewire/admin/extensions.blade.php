<div class="space-y-5">
    @if ($tab === 'themes')
        @include('livewire.admin.partials.theme-tabs', [
            'current' => 'themes',
            'allowed' => $installsAllowed,
            'themeCount' => count($themes),
        ])
    @else
        @include('livewire.admin.partials.plugin-tabs', [
            'current' => $tab,
            'allowed' => $installsAllowed,
            'pluginCount' => count($plugins),
            'hookCount' => count($hooks),
        ])
    @endif

    @if ($tab === 'themes')
        @include('livewire.admin.partials.notice')

        @if ($previewing)
            <div class="flex flex-wrap items-center justify-between gap-3 border-l-2 border-koma bg-koma-soft px-4 py-3 text-[13px] text-[#6d3329]" data-testid="live-preview-banner">
                <span>You are previewing <strong>{{ $previewing }}</strong> on the site. Only you see it; visitors still see the active theme.</span>
                <form method="POST" action="{{ route('admin.themes.live-preview.stop') }}">
                    @csrf
                    <button type="submit" class="font-bold text-koma hover:underline">End live preview</button>
                </form>
            </div>
        @endif

        @if ($installsAllowed)
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-[12.5px] leading-5 text-muted">Check for updates asks komaengine.com for its list of themes. It sends nothing about this site.</p>
                <button type="button" wire:click="checkForUpdates" wire:loading.attr="disabled"
                    class="h-9 border border-line bg-white px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma disabled:opacity-60">
                    <span wire:loading.remove wire:target="checkForUpdates">Check for updates</span>
                    <span wire:loading wire:target="checkForUpdates">Checking…</span>
                </button>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            @forelse ($themes as $theme)
                <article class="overflow-hidden border border-line bg-white" wire:key="theme-{{ $theme['slug'] }}">
                    <div class="aspect-[16/10] overflow-hidden border-b border-line bg-[#eef5ff]">
                        @if ($theme['preview_url'])
                            <img
                                src="{{ $theme['preview_url'] }}"
                                alt="{{ $theme['name'] }} theme preview"
                                class="h-full w-full object-cover"
                                loading="lazy"
                            >
                        @else
                            <div
                                class="relative flex h-full items-center justify-center overflow-hidden p-8 text-center"
                                role="img"
                                aria-label="Preview unavailable for {{ $theme['name'] }}"
                                style="background: linear-gradient(135deg, {{ $theme['accent'] }} 0 22%, #f7f5f2 22% 100%)"
                            >
                                <span class="absolute right-6 top-6 h-2 w-24 bg-white/80"></span>
                                <span class="absolute right-6 top-11 h-2 w-16 bg-white/60"></span>
                                <span class="border border-white/70 bg-white/90 px-4 py-2 font-mono text-[10px] font-bold uppercase tracking-[0.16em] text-muted shadow-sm">
                                    Preview unavailable
                                </span>
                            </div>
                        @endif
                    </div>

                    <div class="p-5">
                        <div class="flex items-start gap-4">
                            <span class="h-12 w-12 shrink-0 border border-black/10" style="background: {{ $theme['accent'] }}"></span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <h2 class="font-display text-[16px] font-extrabold">{{ $theme['name'] }}</h2>
                                    <span class="rounded border border-line px-2 py-1 text-[10px] font-extrabold uppercase text-muted" data-testid="theme-source-{{ $theme['slug'] }}">{{ match (true) {
                                        $theme['source'] !== 'installed' => 'Bundled',
                                        ($theme['origin']['source'] ?? null) === 'directory' => 'From the directory',
                                        ($theme['origin']['source'] ?? null) === 'upload' && $theme['origin']['verified'] => 'Uploaded — verified',
                                        ($theme['origin']['source'] ?? null) === 'upload' => 'Uploaded — not verified',
                                        default => 'Installed',
                                    } }}</span>
                                    @if ($theme['active'])
                                        <span class="rounded bg-[oklch(0.7_0.13_150_/_0.15)] px-2 py-1 text-[10px] font-extrabold uppercase text-[oklch(0.4_0.12_150)]">Active</span>
                                    @elseif (! $theme['compatible'])
                                        <span class="rounded bg-koma-soft px-2 py-1 text-[10px] font-extrabold uppercase text-koma">Incompatible</span>
                                    @endif
                                </div>
                                <p class="mt-0.5 text-[12px] text-faint">Version {{ $theme['version'] }} by {{ $theme['author'] ?: 'Unknown author' }}</p>
                            </div>
                        </div>

                        <p class="mt-4 min-h-10 text-[13.5px] leading-5 text-[#57524c]">{{ $theme['description'] ?: 'No description provided.' }}</p>

                        @foreach ($theme['issues'] as $issue)
                            <p class="mt-3 text-[12px] font-semibold text-koma">{{ $issue }}</p>
                        @endforeach

                        @if ($installsAllowed && isset($themeUpdates[$theme['slug']]))
                            <div class="mt-3 flex flex-wrap items-center gap-3 border-l-2 border-[oklch(0.7_0.13_150_/_0.3)] bg-[oklch(0.7_0.13_150_/_0.12)] px-3 py-2.5 text-[12px]" data-testid="theme-update-{{ $theme['slug'] }}">
                                <span class="font-bold text-[oklch(0.4_0.12_150)]">Version {{ $themeUpdates[$theme['slug']] }} is in the directory.</span>
                                <button type="button" wire:click="updateTheme('{{ $theme['slug'] }}')" wire:loading.attr="disabled" class="font-bold text-koma hover:underline">Update to {{ $themeUpdates[$theme['slug']] }}</button>
                            </div>
                        @endif

                        <div class="mt-5 flex flex-wrap justify-end gap-2">
                            @if ($theme['source'] === 'installed' && ! $theme['active'] && $theme['compatible'])
                                <form method="POST" action="{{ route('admin.themes.live-preview', ['theme' => $theme['slug']]) }}">
                                    @csrf
                                    <button type="submit" class="h-9 border border-line bg-white px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma">Live preview</button>
                                </form>
                            @endif
                            @if ($installsAllowed && $theme['source'] === 'installed' && ! $theme['active'])
                                <button type="button"
                                    wire:click="deleteTheme('{{ $theme['slug'] }}')"
                                    wire:confirm="Delete {{ $theme['name'] }}? Its files are removed."
                                    wire:loading.attr="disabled"
                                    class="h-9 border border-line bg-white px-4 text-[12.5px] font-bold text-[#8a2f25] hover:border-koma">
                                    Delete
                                </button>
                            @endif
                            <button type="button"
                                wire:click="activateTheme('{{ $theme['slug'] }}')"
                                wire:loading.attr="disabled"
                                @disabled($theme['active'] || ! $theme['compatible'])
                                class="h-9 border border-line px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma disabled:cursor-not-allowed disabled:bg-line-soft disabled:text-faint">
                                {{ $theme['active'] ? 'Active theme' : 'Activate' }}
                            </button>
                        </div>
                    </div>
                </article>
            @empty
                <div class="border border-dashed border-line bg-white px-6 py-12 text-center text-sm text-faint lg:col-span-2">
                    No valid theme manifests were found.
                </div>
            @endforelse
        </div>

        @if ($rejectedThemes !== [])
            <section class="border border-line bg-white" data-testid="themes-not-loaded">
                <h2 class="border-b border-line bg-[#faf8f6] px-5 py-3 text-[10.5px] font-extrabold uppercase text-muted">Not loaded</h2>
                @foreach ($rejectedThemes as $rejected)
                    <div class="border-b border-line px-5 py-3 last:border-b-0" wire:key="theme-rejected-{{ $loop->index }}">
                        <div class="font-mono text-[12px] font-bold">{{ $rejected['source'] === 'installed' ? 'storage/app/extensions/themes' : 'themes' }}/{{ $rejected['folder'] }}</div>
                        <p class="mt-1 text-[12.5px] leading-5 text-[#6d3329]">{{ $rejected['reason'] }}</p>
                    </div>
                @endforeach
            </section>
        @endif

        @if ($themeHistory !== [])
            <section class="border border-line bg-white" data-testid="theme-history">
                <h2 class="border-b border-line bg-[#faf8f6] px-5 py-3 text-[10.5px] font-extrabold uppercase text-muted">Recent installs, updates, and deletes</h2>
                <ul class="divide-y divide-line text-[12.5px]">
                    @foreach ($themeHistory as $entry)
                        <li class="flex flex-wrap items-baseline gap-x-3 gap-y-1 px-5 py-2.5" wire:key="theme-history-{{ $loop->index }}">
                            <span class="font-bold">{{ trim(ucfirst($entry['action']).' '.$entry['slug'].' '.($entry['version'] ?? '')) }}</span>
                            <span class="text-muted">{{ match ($entry['source']) { 'directory' => 'from the directory', 'upload' => $entry['verified'] ? 'uploaded, verified' : 'uploaded, not verified', default => '' } }}</span>
                            <span class="ml-auto font-mono text-[11px] text-faint">{{ \Carbon\CarbonImmutable::parse($entry['at'])->utc()->format('Y-m-d H:i') }} UTC</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @elseif ($tab === 'plugins')
        @include('livewire.admin.partials.notice')

        @if ($installsAllowed)
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-[12.5px] leading-5 text-muted">Check for updates asks komaengine.com for its list of plugins. It sends nothing about this site.</p>
                <button type="button" wire:click="checkForUpdates" wire:loading.attr="disabled"
                    class="h-9 border border-line bg-white px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma disabled:opacity-60">
                    <span wire:loading.remove wire:target="checkForUpdates">Check for updates</span>
                    <span wire:loading wire:target="checkForUpdates">Checking…</span>
                </button>
            </div>
        @endif

        <div class="overflow-hidden border border-line bg-white">
            <div class="hidden grid-cols-[minmax(0,1fr)_130px_130px] gap-4 border-b border-line bg-[#faf8f6] px-5 py-3 text-[10.5px] font-extrabold uppercase text-muted md:grid">
                <span>Plugin</span>
                <span>Compatibility</span>
                <span class="text-right">Status</span>
            </div>

            @forelse ($plugins as $plugin)
                <div class="grid grid-cols-1 gap-4 border-b border-line px-5 py-4 last:border-b-0 md:grid-cols-[minmax(0,1fr)_130px_130px]" wire:key="plugin-{{ $plugin['slug'] }}">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="font-display text-[15px] font-extrabold">{{ $plugin['name'] }}</h2>
                            <span class="font-mono text-[10.5px] text-faint">v{{ $plugin['version'] }}</span>
                            <span class="rounded border border-line px-2 py-1 text-[10px] font-extrabold uppercase text-muted" data-testid="plugin-source-{{ $plugin['slug'] }}">{{ match (true) {
                                $plugin['source'] !== 'installed' => 'Bundled',
                                ($plugin['origin']['source'] ?? null) === 'directory' => 'From the directory',
                                ($plugin['origin']['source'] ?? null) === 'upload' && $plugin['origin']['verified'] => 'Uploaded — verified',
                                ($plugin['origin']['source'] ?? null) === 'upload' => 'Uploaded — not verified',
                                default => 'Installed',
                            } }}</span>
                            @if ($plugin['guards_access'])
                                <span class="rounded border border-line px-2 py-1 text-[10px] font-extrabold uppercase text-muted">Guards access</span>
                            @endif
                        </div>
                        <p class="mt-1 text-[13px] leading-5 text-[#57524c]">{{ $plugin['description'] ?: 'No description provided.' }}</p>
                        <p class="mt-1.5 text-[11.5px] text-faint">By {{ $plugin['author'] ?: 'Unknown author' }} / {{ $plugin['slug'] }}</p>

                        @if ($plugin['guard_failure'])
                            <div class="mt-3 border-l-2 border-koma bg-koma-soft px-3 py-2.5 text-[12px] text-[#6d3329]">
                                <div class="font-bold">Failed during {{ $plugin['guard_failure']['stage'] }}: every chapter is closed</div>
                                <div class="mt-0.5">{{ $plugin['guard_failure']['message'] }}</div>
                                <div class="mt-1.5">This plugin guards chapter access, so no reader can open any chapter until it starts again. Fix the plugin, or disable it to open the chapters it restricts to everyone.</div>
                            </div>
                        @elseif ($plugin['failure'])
                            <div class="mt-3 border-l-2 border-koma bg-koma-soft px-3 py-2.5 text-[12px] text-[#6d3329]">
                                <div class="font-bold">{{ $plugin['enabled'] ? 'Failed during '.$plugin['failure']['stage'] : 'Disabled after '.$plugin['failure']['stage'].' failure' }}</div>
                                <div class="mt-0.5">{{ $plugin['failure']['message'] }}</div>
                                <button type="button" wire:click="clearPluginFailure('{{ $plugin['slug'] }}')" class="mt-2 font-bold text-koma hover:underline">Clear notice</button>
                            </div>
                        @endif

                        @if ($plugin['pending_migrations'] > 0)
                            <div class="mt-3 border-l-2 border-koma bg-koma-soft px-3 py-2.5 text-[12px] text-[#6d3329]">
                                <div class="font-bold">Database update pending</div>
                                <div class="mt-0.5">{{ $plugin['pending_migrations'] === 1 ? '1 database update' : $plugin['pending_migrations'].' database updates' }} from this plugin {{ $plugin['pending_migrations'] === 1 ? 'has' : 'have' }} not run. Run it here, or run php artisan migrate --force.</div>
                                <button type="button" wire:click="runDatabaseUpdate('{{ $plugin['slug'] }}')" wire:loading.attr="disabled" class="mt-2 font-bold text-koma hover:underline">Run database update</button>
                            </div>
                        @endif

                        @if ($installsAllowed && isset($updates[$plugin['slug']]))
                            <div class="mt-3 flex flex-wrap items-center gap-3 border-l-2 border-[oklch(0.7_0.13_150_/_0.3)] bg-[oklch(0.7_0.13_150_/_0.12)] px-3 py-2.5 text-[12px]" data-testid="plugin-update-{{ $plugin['slug'] }}">
                                <span class="font-bold text-[oklch(0.4_0.12_150)]">Version {{ $updates[$plugin['slug']] }} is in the directory.</span>
                                <button type="button" wire:click="updatePlugin('{{ $plugin['slug'] }}')" wire:loading.attr="disabled" class="font-bold text-koma hover:underline">Update to {{ $updates[$plugin['slug']] }}</button>
                            </div>
                        @endif
                    </div>

                    <div class="text-[12px]">
                        @if ($plugin['compatible'])
                            <span class="font-bold text-[oklch(0.4_0.12_150)]">Compatible</span>
                        @else
                            <span class="font-bold text-koma">Blocked</span>
                            @foreach ($plugin['issues'] as $issue)
                                <p class="mt-1 text-[11px] leading-4 text-muted">{{ $issue }}</p>
                            @endforeach
                        @endif
                    </div>

                    <div class="flex flex-wrap items-start justify-end gap-2">
                        <button type="button"
                            wire:click="togglePlugin('{{ $plugin['slug'] }}')"
                            wire:loading.attr="disabled"
                            @disabled(! $plugin['compatible'] && ! $plugin['enabled'])
                            @class([
                                'h-9 min-w-[104px] px-4 text-[12.5px] font-bold disabled:cursor-not-allowed disabled:bg-line-soft disabled:text-faint',
                                'border border-line bg-white hover:border-koma hover:text-koma' => $plugin['enabled'],
                                'bg-koma text-white hover:bg-koma-hover' => ! $plugin['enabled'] && $plugin['compatible'],
                            ])>
                            {{ $plugin['enabled'] ? 'Disable' : 'Enable' }}
                        </button>
                        @if ($installsAllowed && $plugin['source'] === 'installed' && ! $plugin['enabled'])
                            <button type="button"
                                wire:click="deletePlugin('{{ $plugin['slug'] }}')"
                                wire:confirm="Delete {{ $plugin['name'] }}? Its files are removed; its database tables and settings are kept."
                                wire:loading.attr="disabled"
                                class="h-9 min-w-[104px] border border-line bg-white px-4 text-[12.5px] font-bold text-[#8a2f25] hover:border-koma">
                                Delete
                            </button>
                        @endif
                    </div>
                </div>
            @empty
                <div class="px-6 py-12 text-center text-sm text-faint">No valid plugin manifests were found.</div>
            @endforelse
        </div>

        @if ($rejectedPlugins !== [] || $missingGuards !== [])
            <section class="border border-line bg-white" data-testid="plugins-not-loaded">
                <h2 class="border-b border-line bg-[#faf8f6] px-5 py-3 text-[10.5px] font-extrabold uppercase text-muted">Not loaded</h2>
                @foreach ($missingGuards as $slug => $failure)
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line px-5 py-3 last:border-b-0" wire:key="plugin-missing-{{ $slug }}" data-testid="plugin-missing-{{ $slug }}">
                        <div class="min-w-0">
                            <div class="font-mono text-[12px] font-bold">{{ $slug }}</div>
                            <p class="mt-1 text-[12.5px] leading-5 text-[#6d3329]">{{ $failure['message'] }}</p>
                            <p class="mt-1 text-[12px] font-bold text-koma">This plugin is enabled and guards chapter access, so every chapter is closed until it loads again. Put its folder back (in every container, if it was copied in by hand), or disable it to open the chapters it restricts to everyone.</p>
                        </div>
                        <button type="button"
                            wire:click="togglePlugin(@js($slug))"
                            wire:loading.attr="disabled"
                            class="h-9 min-w-[104px] border border-line bg-white px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma">
                            Disable
                        </button>
                    </div>
                @endforeach
                @foreach ($rejectedPlugins as $rejected)
                    <div class="border-b border-line px-5 py-3 last:border-b-0" wire:key="plugin-rejected-{{ $loop->index }}">
                        <div class="font-mono text-[12px] font-bold">{{ $rejected['source'] === 'installed' ? 'storage/app/extensions/plugins' : 'plugins' }}/{{ $rejected['folder'] }}</div>
                        <p class="mt-1 text-[12.5px] leading-5 text-[#6d3329]">{{ $rejected['reason'] }}</p>
                        @if ($rejected['closes_chapters'])
                            <p class="mt-1 text-[12px] font-bold text-koma">This plugin is enabled and guards chapter access, so every chapter is closed until it loads again.</p>
                        @elseif ($rejected['enabled'])
                            <p class="mt-1 text-[12px] text-muted">This plugin's slug is enabled, but nothing runs until it loads again.</p>
                        @endif
                    </div>
                @endforeach
            </section>
        @endif

        @if ($history !== [])
            <section class="border border-line bg-white" data-testid="plugin-history">
                <h2 class="border-b border-line bg-[#faf8f6] px-5 py-3 text-[10.5px] font-extrabold uppercase text-muted">Recent installs, updates, and deletes</h2>
                <ul class="divide-y divide-line text-[12.5px]">
                    @foreach ($history as $entry)
                        <li class="flex flex-wrap items-baseline gap-x-3 gap-y-1 px-5 py-2.5" wire:key="plugin-history-{{ $loop->index }}">
                            <span class="font-bold">{{ trim(ucfirst($entry['action']).' '.$entry['slug'].' '.($entry['version'] ?? '')) }}</span>
                            <span class="text-muted">{{ match ($entry['source']) { 'directory' => 'from the directory', 'upload' => $entry['verified'] ? 'uploaded, verified' : 'uploaded, not verified', default => '' } }}</span>
                            <span class="ml-auto font-mono text-[11px] text-faint">{{ \Carbon\CarbonImmutable::parse($entry['at'])->utc()->format('Y-m-d H:i') }} UTC</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @else
        <div class="overflow-hidden border border-line bg-white">
            <div class="hidden grid-cols-[190px_90px_240px_minmax(0,1fr)] gap-4 border-b border-line bg-[#faf8f6] px-5 py-3 text-[10.5px] font-extrabold uppercase text-muted md:grid">
                <span>Hook</span>
                <span>Type</span>
                <span>Arguments</span>
                <span>Trigger</span>
            </div>
            @foreach ($hooks as $hook)
                <div class="grid grid-cols-1 gap-2 border-b border-line px-5 py-4 text-[12.5px] last:border-b-0 md:grid-cols-[190px_90px_240px_minmax(0,1fr)] md:gap-4">
                    <code class="font-mono font-semibold text-ink">{{ $hook['name'] }}</code>
                    <span>
                        <span @class([
                            'rounded px-2 py-1 text-[10px] font-extrabold uppercase',
                            'bg-[oklch(0.56_0.15_245_/_0.12)] text-[oklch(0.42_0.14_245)]' => $hook['type'] === 'action',
                            'bg-[oklch(0.68_0.13_150_/_0.14)] text-[oklch(0.4_0.12_150)]' => $hook['type'] === 'filter',
                        ])>{{ $hook['type'] }}</span>
                    </span>
                    <code class="font-mono text-[11px] text-muted">{{ $hook['arguments'] }}</code>
                    <span class="text-[#57524c]">
                        {{ $hook['trigger'] }}
                        <span class="mt-1.5 block text-[11.5px] text-faint">{{ $hook['used_by'] === [] ? 'Not used on this site.' : 'Used by '.implode(', ', $hook['used_by']).'.' }}</span>
                    </span>
                </div>
            @endforeach
        </div>
    @endif
</div>
