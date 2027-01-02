@php
    $troubleshooting = $docsUrl.'/install/troubleshooting.md';
    $okPill = 'rounded-full bg-[oklch(0.7_0.13_150_/_0.12)] px-2.5 py-1 text-[11px] font-bold text-[oklch(0.38_0.1_150)]';
    $badPill = 'rounded-full bg-[#fbeae6] px-2.5 py-1 text-[11px] font-bold text-[#8a2f25]';
    $section = 'rounded-2xl border border-line bg-white p-5 sm:p-[22px]';
    $when = fn (?\Carbon\CarbonInterface $at) => $at
        ? $at->diffForHumans().' ('.$at->utc()->format('Y-m-d H:i').' UTC)'
        : null;
    $queue = $background['queue'];
@endphp
<div class="flex max-w-[960px] flex-col gap-4">
    <section class="{{ $section }}" data-testid="health-summary">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="font-display text-xl font-extrabold tracking-tight">
                    @if ($problems === 0)
                        Everything looks healthy
                    @else
                        {{ $problems }} {{ $problems === 1 ? 'item needs' : 'items need' }} attention
                    @endif
                </h2>
                <p class="mt-1.5 max-w-2xl text-[13.5px] leading-6 text-muted">
                    The checks run each time this page loads. Nothing on this page changes your site.
                </p>
            </div>
            <button type="button" wire:click="$refresh" wire:loading.attr="disabled"
                class="rounded-[9px] border border-line bg-white px-4 py-2 text-[12.5px] font-bold hover:border-koma disabled:opacity-60">
                <span wire:loading.remove wire:target="$refresh">Check again</span>
                <span wire:loading wire:target="$refresh">Checking…</span>
            </button>
        </div>
    </section>

    <section class="{{ $section }}">
        <h2 class="font-display text-base font-extrabold">Readiness</h2>
        <p class="mt-1 text-[12.5px] leading-5 text-faint">The same checks as <code class="font-mono">php artisan koma:doctor --mode=operational</code>.</p>
        <ul class="mt-4 divide-y divide-line">
            @foreach ($checks as $check)
                <li class="py-3" data-testid="health-check-{{ $check['name'] }}">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-[13.5px] font-bold">{{ $check['label'] }}</span>
                        <span class="{{ $check['ok'] ? $okPill : $badPill }}">{{ $check['ok'] ? 'OK' : 'Needs attention' }}</span>
                    </div>
                    @isset($check['detail'])
                        <p class="mt-1 text-[12.5px] leading-5 text-faint" data-testid="health-check-detail">{{ $check['detail'] }}</p>
                    @endisset
                    @unless ($check['ok'])
                        <p class="mt-1.5 text-[12.5px] leading-5 text-muted">
                            {{ $check['fix'] }}
                            @if ($check['anchor'] !== '')
                                <a href="{{ $troubleshooting }}#{{ $check['anchor'] }}" target="_blank" rel="noopener noreferrer" class="font-bold text-[#8a2f25] underline">Troubleshooting</a>
                            @endif
                        </p>
                    @endunless
                </li>
            @endforeach
            @foreach ($warnings as $warning)
                <li class="py-3" data-testid="health-warning">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-[13.5px] font-bold">{{ $warning }}</span>
                        <span class="shrink-0 {{ $badPill }}">Warning</span>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="{{ $section }}">
        <h2 class="font-display text-base font-extrabold">Background work</h2>
        <div class="mt-4 divide-y divide-line text-[13px]">
            <div class="py-3" data-testid="health-scheduler">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-bold">Scheduler last ran</h3>
                    <p class="flex items-center gap-2">
                        <span class="text-muted">{{ $when($background['scheduler_at']) ?? 'Not seen yet' }}</span>
                        <span class="{{ $background['scheduler_stale'] ? $badPill : $okPill }}">{{ $background['scheduler_stale'] ? 'Needs attention' : 'OK' }}</span>
                    </p>
                </div>
                @if ($background['scheduler_stale'])
                    <p class="mt-1.5 text-[12.5px] leading-5 text-muted">
                        {{ $background['worker'] === 'scheduler'
                            ? 'The scheduler should run every minute; it publishes scheduled chapters and starts the queue worker.'
                            : 'The scheduler should run every minute; it publishes scheduled chapters.' }}
                        @if ($background['worker'] === 'docker')
                            Check that the Docker <code class="font-mono">scheduler</code> service is running.
                        @else
                            Check that the cron job below exists and uses the full path to PHP.
                        @endif
                        <a href="{{ $troubleshooting }}#scheduled-chapters-do-not-publish" target="_blank" rel="noopener noreferrer" class="font-bold text-[#8a2f25] underline">Troubleshooting</a>
                    </p>
                @endif
            </div>
            <div class="py-3" data-testid="health-queue">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="font-bold">Queue worker last finished a job</h3>
                    <p class="text-muted">
                        @if ($background['last_job'])
                            {{ $when($background['last_job']['at']) }} on <span class="font-mono">{{ $background['last_job']['queue'] ?? 'unknown' }}</span>
                        @else
                            No job finished yet
                        @endif
                    </p>
                </div>
                @if ($queue)
                    <dl class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div class="rounded-xl border border-line bg-paper p-3"><dt class="text-[11px] font-bold uppercase tracking-wide text-faint">Waiting</dt><dd class="mt-1 font-mono font-semibold">{{ $queue['waiting'] }}</dd></div>
                        <div class="rounded-xl border border-line bg-paper p-3"><dt class="text-[11px] font-bold uppercase tracking-wide text-faint">Running</dt><dd class="mt-1 font-mono font-semibold">{{ $queue['running'] }}</dd></div>
                        <div class="rounded-xl border border-line bg-paper p-3"><dt class="text-[11px] font-bold uppercase tracking-wide text-faint">Oldest waiting</dt><dd class="mt-1 font-mono font-semibold">{{ $queue['oldest_waiting']?->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) ?? '—' }}</dd></div>
                        <div class="rounded-xl border border-line bg-paper p-3"><dt class="text-[11px] font-bold uppercase tracking-wide text-faint">Failed</dt><dd class="mt-1 font-mono font-semibold">{{ $queue['failed'] }}</dd></div>
                    </dl>
                @else
                    <p class="mt-1.5 text-[12.5px] leading-5 text-faint">Job counts are shown for the database queue only.</p>
                @endif
                @if ($background['queue_stale'])
                    <p class="mt-2 flex flex-wrap items-center gap-2 text-[12.5px] leading-5 text-muted" data-testid="health-queue-warning">
                        <span class="{{ $badPill }}">Needs attention</span>
                        A job has waited more than {{ $staleMinutes }} minutes and none is running, so the queue worker is not starting.
                        <a href="{{ $troubleshooting }}#archive-jobs-stay-queued-or-fail" target="_blank" rel="noopener noreferrer" class="font-bold text-[#8a2f25] underline">Troubleshooting</a>
                    </p>
                @endif
                @if ($queue && $queue['failed'] > 0)
                    <p class="mt-2 text-[12.5px] leading-5 text-muted">Run <code class="font-mono">php artisan queue:failed</code> to see why. A failed archive import can be retried from Import Archive.</p>
                @endif
            </div>
            @if ($mediaMove)
                {{-- A media move runs on the queue worker; Settings → Media & Storage follows and controls it --}}
                <div class="py-3" data-testid="health-media-move" data-phase="{{ $mediaMove['phase'] }}" data-activity="{{ $mediaMove['activity'] }}">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-bold">Media move</h3>
                        <p class="flex items-center gap-2">
                            <span class="text-muted">{{ $mediaMove['phase'] === 'completed' ? 'Removing the old copy' : $mediaMove['step'] }}</span>
                            <span class="{{ in_array($mediaMove['activity'], ['queued', 'running'], true) && $mediaMove['error'] === null ? $okPill : $badPill }}">
                                {{ match (true) {
                                    $mediaMove['waiting_for_switch'] => 'Waiting for the switch',
                                    $mediaMove['activity'] === 'running' => 'Running',
                                    $mediaMove['activity'] === 'queued' => 'Queued',
                                    $mediaMove['activity'] === 'stalled' => 'Stalled',
                                    $mediaMove['error'] !== null => 'Stopped',
                                    default => 'Not running',
                                } }}
                            </span>
                        </p>
                    </div>
                    <p class="mt-1.5 text-[12.5px] leading-5 text-muted">
                        From {{ $mediaMove['source'] }} to {{ $mediaMove['target'] }}:
                        {{ number_format(min($mediaMove['copied'], $mediaMove['objects'])) }} of {{ number_format($mediaMove['objects']) }} files copied,
                        {{ number_format(min($mediaMove['verified'], $mediaMove['objects'])) }} verified.
                        @if ($mediaMove['frozen_since'])
                            Media changes have been paused for {{ \Carbon\CarbonImmutable::createFromTimestamp($mediaMove['frozen_since'])->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE) }}.
                        @endif
                        @if ($mediaMove['error'])
                            <span class="block font-semibold text-[#8a2f25]">{{ $mediaMove['error'] }}</span>
                        @endif
                        <a href="{{ route('admin.settings', ['tab' => 'media']) }}" class="font-bold text-[#8a2f25] underline">Settings → Media &amp; Storage</a>
                    </p>
                </div>
            @endif
            <div class="py-3">
                <h3 class="font-bold">How the queue runs</h3>
                <p class="mt-1 text-[12.5px] leading-5 text-muted" data-testid="health-worker-mode">
                    @switch ($background['worker'])
                        @case('docker')
                            Docker Compose runs the scheduler and the queue worker as their own services.
                            @break
                        @case('scheduler')
                            The scheduler starts the queue worker (<code class="font-mono">KOMA_QUEUE_VIA_SCHEDULER=true</code>), so the one cron job below runs both.
                            @break
                        @default
                            A separate queue worker must run beside the scheduler, such as the Ubuntu guide's systemd service or a second cron job.
                    @endswitch
                </p>
            </div>
        </div>

        @if ($background['worker'] !== 'docker')
            <div class="mt-2 rounded-[10px] border border-line bg-[#faf8f6] p-4"
                x-data="{
                    copied: false,
                    copy() {
                        const text = this.$refs.cron.textContent.trim();
                        const select = () => {
                            const range = document.createRange();
                            range.selectNodeContents(this.$refs.cron);
                            window.getSelection().removeAllRanges();
                            window.getSelection().addRange(range);
                        };
                        if (! navigator.clipboard) { select(); return; }
                        navigator.clipboard.writeText(text)
                            .then(() => { this.copied = true; setTimeout(() => this.copied = false, 2000); })
                            .catch(select);
                    },
                }">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-[12px] font-bold uppercase tracking-wide text-muted">Cron job for this site</h3>
                    <button type="button" x-on:click="copy()" class="rounded-[9px] border border-line bg-white px-3 py-1.5 text-[12px] font-bold hover:border-koma">
                        <span x-show="! copied">Copy</span>
                        <span x-show="copied" x-cloak>Copied</span>
                    </button>
                </div>
                <code x-ref="cron" class="mt-2 block break-all font-mono text-[12.5px] leading-5 text-[#3d3935]" data-testid="health-cron">{{ $background['cron']['line'] }}</code>
                <p class="mt-2 text-[12px] leading-4 text-faint">
                    Add it in your hosting panel to run every minute (<code class="font-mono">* * * * *</code>).
                    @unless ($background['cron']['php_known'])
                        Replace <code class="font-mono">php</code> with the full path to the PHP your panel guide names.
                    @endunless
                </p>
            </div>
        @endif
    </section>

    <section class="{{ $section }}">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="font-display text-base font-extrabold">PHP</h2>
            <span class="font-mono text-[12.5px] text-muted">PHP {{ $phpVersion }}</span>
        </div>
        <p class="mt-1 text-[12.5px] leading-5 text-faint">The values this website runs with. Change them in your hosting panel's PHP settings.</p>
        {{-- Focusable, so keyboard users can scroll the table on a narrow screen. --}}
        <div class="mt-3 overflow-x-auto rounded-md focus-visible:outline focus-visible:outline-2 focus-visible:outline-koma" tabindex="0" role="region" aria-label="PHP limits">
            <table class="w-full text-left text-[13px]">
                <thead>
                    <tr class="border-b border-line text-[11px] uppercase tracking-wide text-faint">
                        <th scope="col" class="py-2 pr-3 font-bold">Setting</th>
                        <th scope="col" class="py-2 pr-3 font-bold">This site</th>
                        <th scope="col" class="py-2 pr-3 font-bold">Recommended</th>
                        <th scope="col" class="py-2 font-bold"><span class="sr-only">Status</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($php as $limit)
                        <tr data-testid="health-php-{{ $limit['name'] }}">
                            <th scope="row" class="py-2.5 pr-3 font-mono font-semibold">{{ $limit['name'] }}</th>
                            <td class="py-2.5 pr-3 font-mono">{{ $limit['current'] }}</td>
                            <td class="py-2.5 pr-3 font-mono text-muted">{{ $limit['recommended'] }} or more</td>
                            <td class="py-2.5 text-right"><span class="{{ $limit['ok'] ? $okPill : $badPill }}">{{ $limit['ok'] ? 'OK' : 'Too low' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid gap-4 md:grid-cols-2">
        <div class="flex flex-col gap-4">
        <section class="{{ $section }}" data-testid="health-disk">
            <h2 class="font-display text-base font-extrabold">Disk space</h2>
            @if ($disk)
                <p class="mt-3 flex flex-wrap items-center gap-2 text-[13px]">
                    <span><span class="font-mono font-semibold">{{ \Illuminate\Support\Number::fileSize($disk['free'], 1) }}</span> free of {{ \Illuminate\Support\Number::fileSize($disk['total'], 1) }} for local storage (<code class="font-mono">storage/</code>)</span>
                    <span class="{{ $disk['low'] ? $badPill : $okPill }}">{{ $disk['low'] ? 'Low' : 'OK' }}</span>
                </p>
                @if ($disk['low'])
                    <p class="mt-1.5 text-[12.5px] leading-5 text-muted">Uploads and archive imports need room to unpack. Free some space or ask your host for more.</p>
                @endif
            @else
                <p class="mt-3 text-[13px] text-muted">This host does not report disk space to PHP.</p>
            @endif
        </section>

        <section class="{{ $section }}" data-testid="health-watermark">
            <h2 class="font-display text-base font-extrabold">Watermark</h2>
            <p class="mt-3 flex flex-wrap items-center gap-2 text-[13px]">
                <span>
                    @if (! $watermark['on'])
                        Off. New pages are not marked.
                    @elseif ($watermark['kind'])
                        On. New pages are marked with a {{ $watermark['kind'] === 'text' ? 'line of text' : 'logo' }}.
                    @else
                        On, but new pages are not marked.
                    @endif
                </span>
                @if ($watermark['problem'])
                    <span class="{{ $badPill }}">Needs attention</span>
                @elseif ($watermark['on'] && ! $watermark['unchecked'])
                    <span class="{{ $okPill }}">OK</span>
                @endif
            </p>
            <p class="mt-1.5 text-[12.5px] leading-5 text-muted">
                {{ $watermark['problem'] ?? ($watermark['unchecked'] ? 'Its logo could not be checked, because media storage cannot be reached.' : $watermark['can']) }}
                <a href="{{ route('admin.settings', ['tab' => 'media']) }}" class="font-bold text-[#8a2f25] underline">Settings → Media &amp; Storage</a>
            </p>
        </section>

        <section class="{{ $section }}" data-testid="health-visitor-address" data-state="{{ $visit['state'] }}">
            <h2 class="font-display text-base font-extrabold">Visitor addresses</h2>
            <p class="mt-3 flex flex-wrap items-center gap-2 text-[13px]">
                <span>KomaEngine sees your address as <span class="break-all font-mono font-semibold">{{ $visit['visitor'] }}</span>.</span>
                @if (in_array($visit['state'], ['unnamed', 'silent'], true))
                    <span class="{{ $badPill }}">Check this</span>
                @endif
            </p>
            <p class="mt-1.5 text-[12.5px] leading-5 text-muted">
                @switch ($visit['state'])
                    @case ('named')
                        Your proxy at <span class="break-all font-mono">{{ $visit['sender'] }}</span> passed it on. If it is not your own address, another proxy on the way is missing from <code class="font-mono">TRUSTED_PROXIES</code>.
                        @break
                    @case ('silent')
                        That is a proxy named in <code class="font-mono">TRUSTED_PROXIES</code>, and it did not pass your address on, so all visitors count as one. Set it to send <code class="font-mono">X-Forwarded-For</code>.
                        @break
                    @case ('unnamed')
                        That looks like a proxy or a CDN, because it passed on another address. All visitors who come through it count as one, so one visitor's wrong passwords can keep the others out. If it is yours, name it in <code class="font-mono">TRUSTED_PROXIES</code>.
                        @break
                    @default
                        If that is not your own address, a proxy or a CDN stands in front of the site and needs to be named.
                @endswitch
                <a href="{{ $docsUrl }}/install/reverse-proxy.md" target="_blank" rel="noopener noreferrer" class="font-bold text-[#8a2f25] underline">A proxy or CDN in front of your site</a>
            </p>
        </section>
        </div>

        <section class="{{ $section }}" data-testid="health-release">
            <h2 class="font-display text-base font-extrabold">Release</h2>
            <dl class="mt-3 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-[13px]">
                <dt class="text-muted">Version</dt><dd class="font-mono font-semibold">{{ $release['version'] }}</dd>
                <dt class="text-muted">Commit</dt><dd class="break-all font-mono">{{ $release['commit'] }}</dd>
                <dt class="text-muted">Build</dt><dd class="break-all font-mono">{{ $release['build_id'] }}</dd>
                <dt class="text-muted">Official build</dt><dd data-testid="health-official">{{ $release['official'] ? 'Yes' : 'No' }}</dd>
                <dd class="col-start-2 text-[12.5px] leading-5 text-muted">
                    @if ($release['reason'])
                        <span class="block" data-testid="health-official-reason">{{ $release['reason'] }}</span>
                    @endif
                    This page cannot check signatures. <a href="{{ $docsUrl }}/SUPPLY_CHAIN.md#verify-a-release" target="_blank" rel="noopener noreferrer" class="font-bold text-[#8a2f25] underline">Verify a release</a> tells you how.
                </dd>
                @if ($testKeys)
                    <dt class="text-muted">Signing keys</dt><dd class="font-bold text-[#8a2f25]" data-testid="health-test-keys">Test signing keys are trusted</dd>
                @endif
                @if ($testFeed)
                    <dt class="text-muted">Update feed</dt><dd class="break-all font-bold text-[#8a2f25]" data-testid="health-test-feed">A test feed: {{ $testFeed }}</dd>
                @endif
                <dt class="text-muted">Update checks</dt>
                <dd data-testid="health-update">
                    @if (! $update['allowed'])
                        Turned off on this server
                    @elseif (! $update['enabled'])
                        Off · <a href="{{ route('admin.updates') }}" class="font-bold text-[#8a2f25] underline">Updates</a>
                    @elseif ($update['update_available'])
                        <a href="{{ $update['latest']['release_url'] }}" target="_blank" rel="noopener noreferrer" class="font-bold text-[#8a2f25] underline">{{ $update['latest']['version'] }} is available</a>
                    @elseif ($update['checked_at'])
                        Up to date, checked {{ $update['checked_at']->diffForHumans() }}
                    @else
                        On, not checked yet
                    @endif
                </dd>
                <dt class="text-muted">One-click updates</dt>
                <dd data-testid="health-self-update" data-mode="{{ $selfUpdate['mode'] }}">
                    @php $failing = array_values(array_filter($selfUpdate['checks'], fn (array $check) => ! $check['ok'])); @endphp
                    @if ($selfUpdate['mode'] === 'docker')
                        Docker: update by pulling the new image
                    @elseif (array_column($selfUpdate['checks'], 'key') === ['layout'])
                        This site updates by hand
                    @elseif ($failing === [])
                        Ready: all {{ count($selfUpdate['checks']) }} checks pass
                    @else
                        <span class="font-bold text-[#8a2f25]">{{ count($failing) }} of {{ count($selfUpdate['checks']) }} checks fail</span> · <a href="{{ route('admin.updates') }}" class="font-bold text-[#8a2f25] underline">Updates</a>
                        @include('livewire.admin.partials.update-check-list', ['checks' => $failing])
                    @endif
                </dd>
            </dl>
        </section>
    </div>
</div>
