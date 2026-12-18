@php
    $utc = fn (?string $at) => $at ? \Carbon\CarbonImmutable::parse($at)->utc() : null;
    $manifest = $feed['manifest'];
    // The daily check can know of a release whose signed manifest did not verify.
    $announced = $manifest === null && $update['update_available'] ? $update['latest'] : null;
    $newVersion = $manifest['version'] ?? $announced['version'] ?? null;
    $releaseUrl = $manifest['release_url'] ?? $announced['release_url'] ?? null;
    $mode = $eligibility['mode'];
    // A site reached through a release link updates by hand by design; any
    // other non-Docker site updates itself once its failing checks are fixed.
    $layout = $mode === 'manual' && array_column($eligibility['checks'], 'key') === ['layout'];
    $selfSite = $mode !== 'docker' && ! $layout;
    $status = match (true) {
        $newVersion === null => $lastChecked ? 'latest' : 'unchecked',
        $mode === 'docker' => 'docker',
        $layout => 'manual',
        $manifest === null => 'unverified',
        $failing !== [] => 'blocked',
        ! $isAdministrator => 'admin-only',
        default => 'available',
    };
    $link = 'font-bold text-koma underline';
    $linkButton = 'font-bold text-koma underline hover:text-koma-hover';
@endphp
<div class="max-w-4xl">
    {{-- When an update that changed the version under this page has ended, load the page again from
         the new version, with its own scripts, styles, and state. Not while it is under way: the new
         version may not have updated the database yet. The admin layout stamps the version the page
         was loaded with; a page from before the stamp existed has none, so it reloads too. Once per
         version at most, so a page that somehow still differs cannot reload over and over. Alpine
         runs x-init as a statement only when its "if (…)" closes on the first line. --}}
    @unless ($underWay)
        <span hidden wire:key="koma-version-{{ $update['current'] }}" data-testid="page-version" data-version="{{ $update['current'] }}"
            x-data x-init="if (document.documentElement.dataset.komaVersion !== $el.dataset.version && sessionStorage.getItem('koma-reloaded-for') !== $el.dataset.version) {
                sessionStorage.setItem('koma-reloaded-for', $el.dataset.version);
                window.location.reload();
            }"></span>
    @endunless
    @if ($testKeys || $testFeed)
        <p class="mb-4 rounded-xl border border-koma/30 bg-koma-soft px-4 py-3 text-[13px] font-bold leading-6 text-[#8a2f25]" role="alert" data-testid="updates-test-mode">
            Test mode:
            @if ($testKeys)<span data-testid="updates-test-keys">test signing keys are trusted</span>@endif{{ $testKeys && $testFeed ? ';' : '' }}
            @if ($testFeed)<span data-testid="updates-test-feed">updates come from a test feed, <span class="break-all font-mono text-[12.5px]">{{ $testFeed }}</span></span>@endif
        </p>
    @endif

    <section class="rounded-2xl border border-line bg-white p-5 sm:p-6" data-testid="update-summary">
        <p class="text-[15px] font-bold">Current version: <span class="font-mono" data-testid="current-version">{{ $update['current'] }}</span></p>
        <p class="mt-1 text-[13px] leading-6 text-muted" data-testid="update-check-status">
            @if ($lastChecked)
                Last checked {{ $lastChecked->utc()->format('F j, Y \a\t H:i') }} UTC.
            @elseif (! $feedAllowed)
                Update checks are turned off on this server (<code class="font-mono">KOMA_UPDATE_CHECK=false</code>).
            @elseif ($update['enabled'])
                The first daily check runs within the hour.
            @else
                Not checked yet.
            @endif
            @if ($feedAllowed || $hasExtensions)
                <button type="button" wire:click="checkNow" wire:loading.attr="disabled" class="{{ $linkButton }}">
                    <span wire:loading.remove wire:target="checkNow">{{ $lastChecked ? 'Check again' : 'Check now' }}</span>
                    <span wire:loading wire:target="checkNow">Checking…</span>
                </button>
            @endif
        </p>
        @if ($feed['error'])
            <p class="mt-2 text-[13px] font-semibold leading-5 text-[#8a2f25]" data-testid="manifest-error">The last check failed: {{ $feed['error'] }}</p>
        @endif
        @if ($notice)
            <div class="mt-3">@include('livewire.admin.partials.notice')</div>
        @endif
    </section>

    @if ($outcome)
        @php
            $summary = \App\Engine\Updates\UpdateProgress::summary($outcome);
            $done = $outcome['phase'] === 'done';
            $keptUntil = \App\Engine\Updates\UpdateProgress::previousKeptUntil($outcome);
        @endphp
        <section @class([
                'mt-4 rounded-2xl border p-5 sm:p-6',
                'border-[oklch(0.7_0.13_150_/_0.35)] bg-[oklch(0.7_0.13_150_/_0.08)] text-[oklch(0.33_0.09_150)]' => $done,
                'border-koma/30 bg-koma-soft text-[#6d3329]' => ! $done,
            ]) role="{{ $done ? 'status' : 'alert' }}" data-testid="update-outcome" data-phase="{{ $outcome['phase'] }}">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="font-display text-lg font-extrabold tracking-tight" data-testid="update-outcome-title">{{ $summary['title'] }}</h2>
                    <p class="mt-1 text-[13.5px] leading-6">{{ $summary['detail'] }}</p>
                </div>
                @if ($isAdministrator)
                    <button type="button" wire:click="dismissOutcome" class="rounded-[9px] border border-current/25 bg-white/60 px-3 py-1.5 text-[12.5px] font-bold" data-testid="update-outcome-dismiss">Dismiss</button>
                @endif
            </div>
            @if (! $done && ! empty($outcome['error']))
                <p class="mt-3 text-[13.5px] font-semibold leading-6" data-testid="update-outcome-error">{{ $outcome['error'] }}</p>
            @endif
            @if ($keptUntil)
                <p class="mt-2 text-[13px] leading-6" data-testid="update-previous-kept">
                    {{ $outcome['from'] }} is kept beside the site as <code class="break-all font-mono text-[12px]">{{ basename((string) ($outcome['previous'] ?? '')) }}</code>
                    until {{ $keptUntil->format('F j, Y') }}, and after that until a later update succeeds.
                </p>
            @elseif ($outcome['phase'] === 'rolled_back' && ! empty($outcome['failed']))
                <p class="mt-2 text-[13px] leading-6">
                    {{ $outcome['to'] }} is kept beside the site as <code class="break-all font-mono text-[12px]">{{ basename((string) $outcome['failed']) }}</code> for at least 14 days, so you can look at what went wrong.
                </p>
            @endif
            <details class="mt-3 text-[13px] leading-5 text-[#3d3935]" data-testid="update-outcome-steps">
                <summary class="cursor-pointer font-bold">Show steps</summary>
                @include('livewire.admin.partials.update-steps', ['state' => $outcome])
            </details>
        </section>
    @endif

    @if ($underWay)
        @php
            $summary = \App\Engine\Updates\UpdateProgress::summary($current);
            $lastStep = collect($current['journal'] ?? [])->reject(fn ($entry) => ($entry['step'] ?? null) === 'resumed')->last();
            $stopped = ($current['phase'] ?? null) === 'rolling_back' && ($lastStep['step'] ?? null) === 'rollback_stopped';
            $progress = \App\Engine\Updates\UpdateProgress::progress($current);
            $lastStepText = $lastStep ? \App\Engine\Updates\UpdateProgress::step((string) ($lastStep['step'] ?? '')) : null;
        @endphp
        {{-- Brought into view when Update now starts it, and followed every few seconds. While the
             site switches versions a check can go unanswered (maintenance, folders being renamed);
             that is said here instead of in Livewire's error window, and the page keeps checking.
             Ten unanswered checks in a row (about 30 seconds) that are not maintenance load the page again. --}}
        <section wire:poll.3s
            x-data="{ unanswered: false, missed: 0, stopWatching: null,
                init() {
                    this.$nextTick(() => { this.$el.scrollIntoView({ block: 'start' }); this.$refs.progressTitle.focus({ preventScroll: true }) });
                    this.stopWatching = this.$wire.$interceptRequest(({ onError, onFailure, onSuccess }) => {
                        onError(({ response, preventDefault }) => {
                            preventDefault();
                            this.unanswered = true;
                            if (response.status !== 503 && ++this.missed >= 10) window.location.reload();
                        });
                        onFailure(() => { this.unanswered = true });
                        onSuccess(() => { this.unanswered = false; this.missed = 0 });
                    });
                },
                destroy() { this.stopWatching?.() } }"
            class="mt-4 scroll-mt-4 rounded-2xl border border-line bg-white p-5 sm:p-6"
            aria-labelledby="update-progress-title" data-testid="update-progress" data-phase="{{ $current['phase'] ?? '' }}">
            <div aria-live="polite">
                <h2 id="update-progress-title" x-ref="progressTitle" tabindex="-1" class="font-display text-xl font-extrabold tracking-tight focus:outline-none" data-testid="update-progress-title">{{ $summary['title'] }}</h2>
                @if ($summary['detail'] !== '')
                    <p class="mt-1.5 max-w-2xl text-[13.5px] leading-6 text-muted" data-testid="update-progress-detail">{{ $summary['detail'] }}</p>
                @endif
                <div class="mt-4" data-testid="update-progress-bar" data-rolling-back="{{ $progress['rolling_back'] ? 'true' : 'false' }}">
                    <div role="progressbar" aria-labelledby="update-progress-title" aria-valuemin="0" aria-valuemax="100"
                        aria-valuenow="{{ $progress['percent'] }}" aria-valuetext="{{ $progress['percent'] }}%{{ $lastStepText ? ', '.$lastStepText : '' }}"
                        class="h-2.5 overflow-hidden rounded-full bg-line-soft">
                        <div @class(['h-full rounded-full transition-[width] duration-700 ease-out', 'bg-koma' => ! $progress['rolling_back'], 'bg-[#8a2f25]' => $progress['rolling_back']])
                            style="width: {{ max(2, $progress['percent']) }}%"></div>
                    </div>
                    <p class="mt-1 text-right font-mono text-[12px] text-muted" aria-hidden="true">{{ $progress['percent'] }}%</p>
                </div>
                @if ($lastStep)
                    <p class="mt-1 text-[13px] leading-5" data-testid="update-current-step"><span class="font-bold">Last step:</span> {{ $lastStepText }}</p>
                @endif
            </div>
            <p x-show="unanswered" x-cloak class="mt-3 text-[13px] leading-5 text-muted" role="status" data-testid="update-progress-unanswered">
                The site did not answer the last check, which can happen while it switches versions. This page keeps checking.
            </p>
            @if (! empty($current['error']))
                <p class="mt-3 rounded-xl border border-koma/30 bg-koma-soft px-4 py-3 text-[13px] font-semibold text-[#6d3329]" @if ($stopped) role="alert" @endif data-testid="update-progress-error">{{ $current['error'] }}</p>
            @endif
            @if ($stopped)
                <p class="mt-3 text-[13px] leading-6"><a href="{{ $recoveryGuideUrl }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">Finish or undo an update by hand</a></p>
            @endif
            @if ($isAdministrator && in_array($current['phase'] ?? null, ['requested', 'staged'], true))
                <button type="button" wire:click="cancelUpdate" wire:loading.attr="disabled"
                    class="mt-4 rounded-[9px] border border-line bg-white px-4 py-2 text-[12.5px] font-bold hover:border-koma">Cancel the update</button>
            @endif
        </section>
    @else
        <section id="update-now" @if ($waitingForCron) wire:poll.10s @endif class="mt-4 scroll-mt-4 rounded-2xl border border-line bg-white p-5 sm:p-6" data-testid="update-status" data-status="{{ $status }}">
            <h2 class="font-display text-xl font-extrabold tracking-tight" data-testid="update-status-title">
                {{ match ($status) {
                    'latest' => 'You have the latest version of KomaEngine.',
                    'unchecked' => $sinceUpdate ? 'KomaEngine has not checked for a newer version since the last update.' : 'KomaEngine has not checked for a newer version yet.',
                    default => "KomaEngine {$newVersion} is available.",
                } }}
            </h2>
            @if ($newVersion !== null && $releaseUrl)
                <p class="mt-1 text-[13px]"><a href="{{ $releaseUrl }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">Release notes</a></p>
            @endif

            @if ($status === 'available' && $confirming)
                <div class="mt-4 rounded-xl border border-koma/30 bg-paper p-4 sm:p-5" role="region" aria-labelledby="update-confirm-title" data-testid="update-confirm"
                    x-data x-init="$nextTick(() => $refs.title.focus())">
                    <h3 id="update-confirm-title" x-ref="title" tabindex="-1" class="font-display text-lg font-extrabold focus:outline-none">Update to {{ $newVersion }}?</h3>
                    <ul class="mt-2 list-disc space-y-1.5 pl-5 text-[13px] leading-5">
                        <li>This site goes from {{ $update['current'] }} to {{ $newVersion }}. The scheduler does it in steps about a minute apart, and this page follows them.</li>
                        <li>For a few minutes the site is in maintenance: visitors see a maintenance page, and you can keep using the site from this browser.</li>
                        <li>Before switching, KomaEngine keeps the current version and a copy of the database on this server, and goes back to them by itself if the new version fails its checks.
                            <span class="font-bold">That copy is not a backup.</span> Create one first with
                            <code class="font-mono text-[12px]">php artisan koma:site-backup:create</code> and keep it off this server.
                            @if ($mediaInBucket)
                                This site's media is in a bucket, which the update does not touch. The full-site backup downloads all of it to this server,
                                so it needs room for it and takes as long as that download, and a provider that charges for downloads bills for it.
                            @endif
                            <a href="{{ $backupGuideUrl }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">How to back up</a></li>
                    </ul>
                    <div class="mt-4 flex flex-wrap gap-2">
                        <button type="button" wire:click="updateNow" wire:loading.attr="disabled"
                            class="rounded-[11px] bg-koma px-5 py-2.5 text-[13px] font-bold text-white hover:bg-koma-hover">Update to {{ $newVersion }}</button>
                        <button type="button" wire:click="closeConfirmation"
                            class="rounded-[11px] border border-line bg-white px-5 py-2.5 text-[13px] font-bold hover:border-koma">Not now</button>
                    </div>
                </div>
            @elseif ($status === 'available')
                <p class="mt-3 max-w-2xl text-[13.5px] leading-6 text-muted">Before it switches, KomaEngine keeps {{ $update['current'] }} and a copy of the database, and goes back to them by itself if {{ $newVersion }} fails its checks.</p>
                <button type="button" wire:click="confirmUpdate" data-testid="update-now"
                    class="mt-4 rounded-[11px] bg-koma px-5 py-2.5 text-[13px] font-bold text-white hover:bg-koma-hover">Update to {{ $newVersion }}</button>
            @elseif ($status === 'admin-only')
                <p class="mt-3 text-[13.5px] leading-6 text-muted" data-testid="update-by-hand">Only an administrator can start an update.</p>
            @elseif ($status === 'unverified')
                <p class="mt-3 max-w-2xl text-[13.5px] leading-6 text-muted" data-testid="update-by-hand">Its signed release manifest is not verified yet, so it cannot be installed from here. Check again later, or
                    <a href="{{ $eligibility['guide_url'] }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">update by hand</a>.</p>
            @elseif ($status === 'docker')
                <p class="mt-3 text-[13.5px] leading-6 text-muted" data-testid="update-by-hand">Docker installs update by pulling the new image or rebuilding it:</p>
                <pre class="mt-3 overflow-x-auto rounded-xl bg-[#1d1b19] p-4 font-mono text-[12px] leading-6 text-[#f3efe9]" data-testid="docker-commands">{{ implode("\n", $eligibility['commands']) }}</pre>
            @elseif ($mode === 'docker')
                <p class="mt-3 text-[13px] leading-6 text-muted">Docker installs update by pulling the new image or rebuilding it.
                    <a href="{{ $eligibility['guide_url'] }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">How to update</a></p>
            @elseif ($layout)
                <div class="mt-3 text-[13.5px] leading-6 text-muted" data-testid="update-by-hand">
                    <p>This site updates by hand:</p>
                    @include('livewire.admin.partials.update-check-list', ['checks' => $failing])
                    <p><a href="{{ $eligibility['guide_url'] }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">How to update</a></p>
                </div>
            @endif

            @if ($selfSite && $failing !== [] && $waitingForCron)
                <p class="mt-4 text-[13px] leading-6 text-muted" data-testid="update-waiting-cron">
                    Waiting for cron: the update cleared what cron last reported, and cron reports again on its next run, within a minute or two. This page refreshes until it has.
                </p>
            @elseif ($selfSite && $failing !== [])
                <div class="mt-4 rounded-xl border border-[oklch(0.75_0.12_75_/_0.5)] bg-[oklch(0.95_0.05_85)] p-4 text-[#5c4210]" data-testid="update-problems">
                    <p class="text-[13.5px] font-bold">
                        {{ ($status === 'blocked' ? 'This site cannot install it until ' : 'This site cannot update itself until ').(count($failingShown) === 1 ? 'this is' : 'these are').' fixed:' }}
                    </p>
                    @include('livewire.admin.partials.update-check-list', ['checks' => $failingShown])
                    @if ($unknownCount > 0)
                        <p class="mt-1 text-[13px]" data-testid="update-problems-waiting">{{ $unknownCount === 1 ? '1 more check waits' : $unknownCount.' more checks wait' }} for cron to report.</p>
                    @endif
                    <p class="mt-1 text-[13px]"><a href="{{ $eligibility['guide_url'] }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">Or update by hand</a></p>
                </div>
            @endif
            @if ($selfSite && $passing !== [])
                <details class="mt-4 text-[13px] leading-5" data-testid="all-checks">
                    <summary class="cursor-pointer font-bold text-[#4b4641]">{{ $failing === [] ? 'All '.count($passing).' one-click update checks pass' : 'Show the '.count($passing).' checks that pass' }}</summary>
                    @include('livewire.admin.partials.update-check-list', ['checks' => $passing])
                </details>
            @endif

            @if ($autoAvailable || $autoOn)
                <p class="mt-4 border-t border-line-soft pt-4 text-[13px] leading-6 text-muted" data-testid="auto-patches">
                    @if ($autoOn && $autoAvailable)
                        Patch releases of {{ $autoSeries }} install automatically at {{ $autoAt }}; minor and major releases wait for you.
                    @elseif ($autoOn)
                        <span class="font-semibold text-[#8a2f25]" data-testid="auto-patches-paused">Automatic patch updates are on, but paused: they run only while update checks are on and every check passes.</span>
                    @else
                        Patch releases of {{ $autoSeries }} can install automatically at {{ $autoAt }}; minor and major releases always wait for you.
                    @endif
                    @if ($isAdministrator)
                        <button type="button" wire:click="{{ $autoOn ? 'disableAutoPatches' : 'enableAutoPatches' }}" class="{{ $linkButton }}">{{ $autoOn ? 'Turn off automatic patch updates' : 'Turn on automatic patch updates' }}</button>
                    @endif
                </p>
            @endif
        </section>
    @endif

    @if ($hasExtensions)
        <section class="mt-4 rounded-2xl border border-line bg-white p-5 sm:p-6" data-testid="extension-updates">
            <h2 class="font-display text-base font-extrabold">Plugins and themes</h2>
            @if ($extensions === null)
                <p class="mt-1 text-[13px] leading-6 text-muted">Not checked in the last hour. The check at the top of this page includes the plugins and themes you installed.</p>
            @elseif ($extensions === [])
                <p class="mt-1 text-[13px] leading-6 text-muted">Your plugins and themes are up to date.</p>
            @else
                <ul class="mt-2 divide-y divide-line-soft border-y border-line-soft text-[13px] leading-5">
                    @foreach ($extensions as $extension)
                        <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5" data-testid="extension-update">
                            <span><span class="font-bold">{{ $extension['name'] }}</span> {{ $extension['from'] }} → {{ $extension['to'] }}</span>
                            <a href="{{ $extension['url'] }}" class="{{ $link }}">Update on the {{ $extension['type'] === 'theme' ? 'Themes' : 'Plugins' }} page</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif

    @if ($history !== [])
        <section class="mt-4 rounded-2xl border border-line bg-white p-5 sm:p-6" aria-labelledby="update-history-title" data-testid="update-history">
            <h2 id="update-history-title" class="font-display text-base font-extrabold">Update history</h2>
            <ul class="mt-2 divide-y divide-line-soft border-y border-line-soft">
                @foreach ($history as $entry)
                    @php $phase = $entry['phase'] ?? ''; @endphp
                    <li data-testid="update-history-entry" data-phase="{{ $phase }}">
                        <details class="py-2.5 text-[13px] leading-5">
                            <summary class="flex cursor-pointer flex-wrap items-baseline gap-x-4 gap-y-1">
                                <span class="font-bold">{{ $entry['from'] ?? '?' }} → {{ $entry['to'] ?? '?' }}</span>
                                <span @class([
                                    'rounded-full px-2 py-0.5 text-[11.5px] font-bold',
                                    'bg-[oklch(0.7_0.13_150_/_0.15)] text-[oklch(0.4_0.12_150)]' => $phase === 'done',
                                    'bg-koma-soft text-[#8a2f25]' => in_array($phase, ['rolled_back', 'failed', 'rolling_back'], true),
                                    'bg-paper text-muted' => ! in_array($phase, ['done', 'rolled_back', 'failed', 'rolling_back'], true),
                                ])>{{ \App\Engine\Updates\UpdateProgress::outcome($entry) }}</span>
                                <span class="text-muted">{{ $utc($entry['requested_at'] ?? null)?->format('Y-m-d H:i') }} UTC · {{ ($entry['requested_by'] ?? '') === \App\Engine\Updates\AutoPatchUpdates::REQUESTED_BY ? 'Automatic' : ($entry['requested_by'] ?? '') }}</span>
                            </summary>
                            @if (! empty($entry['error']) && $phase !== 'done')
                                <p class="mt-2 font-semibold text-[#8a2f25]">{{ $entry['error'] }}</p>
                            @endif
                            @include('livewire.admin.partials.update-steps', ['state' => $entry])
                        </details>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="mt-4 px-1 text-[13px] leading-6 text-muted" data-testid="update-checks">
        <p data-testid="updating-policy">
            KomaEngine installs an update only when an administrator starts it on this page,
            or, if automatic patch updates are on, a patch release on its own.
            It checks the release's signature and every file first, and goes back to the current version by itself if the new one fails its checks.
            <a href="{{ $updateGuideUrl }}" target="_blank" rel="noopener noreferrer" class="{{ $link }}">How to update</a>
        </p>
        <p class="mt-2">
            @if (! $update['allowed'])
                The server's configuration turns daily update checks off (<code class="font-mono">KOMA_UPDATE_CHECK=false</code>).
            @elseif ($update['enabled'])
                Daily update checks are on.
                <button type="button" wire:click="disableChecks" class="{{ $linkButton }}">Turn off update checks</button>
            @else
                Daily update checks are off.
                <button type="button" wire:click="enableChecks" class="{{ $linkButton }}">Enable update checks</button>
            @endif
        </p>
        @if ($update['enabled'] && $update['failed'])
            <p class="mt-1">The last daily check, {{ $update['attempted_at']->diffForHumans() }}, got no usable answer. It tries again within a day.</p>
        @endif
        <details class="mt-2" data-testid="outbound-requests">
            <summary class="cursor-pointer font-bold text-[#4b4641]">What checking sends</summary>
            <div class="mt-2 max-w-2xl">
                <p>KomaEngine contacts komaengine.com only for the requests below, and each one sends nothing about your site: no address, version, or counts.</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    <li><span class="font-bold text-[#3d3935]">Update checks</span>, when turned on: once a day,
                        <code class="break-all font-mono text-[12.5px]">{{ $feedUrl }}</code>, whose version is compared with this site's here,
                        and the signed release manifest <code class="break-all font-mono text-[12.5px]">{{ $manifestUrl }}</code> with its signature.</li>
                    <li><span class="font-bold text-[#3d3935]">Check now</span> or <span class="font-bold text-[#3d3935]">Check again</span>, at the top: the signed release manifest and its signature, and the signed directory when plugins or themes from it are installed.</li>
                    <li><span class="font-bold text-[#3d3935]">Update</span>, or an automatic patch update: the manifest again, and the release ZIP it names, from komaengine.com/downloads/.</li>
                    <li><span class="font-bold text-[#3d3935]">Add new</span> under Plugins or Themes: the signed directory, and the packages and preview images you pick.</li>
                </ul>
                <p class="mt-2">Like any web server, komaengine.com logs each request's IP address, and deletes its logs after 14 days.</p>
            </div>
        </details>
    </section>
</div>
