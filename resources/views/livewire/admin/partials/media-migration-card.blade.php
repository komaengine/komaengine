{{-- The migration card (S10): koma:media:migrate from Settings. Plan a move,
     start it, follow its queued batches, resume or cancel it, finish an
     environment-managed switch, and remove the old copy. Every action runs
     the command's engine; this only shows its state. --}}
@php
    $m = $storage['migration'];
    $s = $m['status'];
    $plan = $migrationPlan;
    $size = fn (int $bytes) => \Illuminate\Support\Number::fileSize($bytes, precision: 1);
    $files = fn (int $count) => number_format($count).' '.($count === 1 ? 'file' : 'files');
    $ago = fn (?int $at) => $at ? \Illuminate\Support\Carbon::createFromTimestamp($at)->diffForHumans() : '';
    $for = fn (int $since) => \Illuminate\Support\Carbon::createFromTimestamp($since)->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE);
    $about = function (?int $seconds): string {
        if ($seconds === null) {
            return '';
        }
        $minutes = (int) ceil($seconds / 60);

        return match (true) {
            $seconds < 60 => 'under a minute',
            $minutes < 90 => 'about '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes'),
            $minutes < 48 * 60 => 'about '.round($minutes / 60).' hours',
            default => 'about '.round($minutes / 1440).' days',
        };
    };
    $button = 'shrink-0 rounded-[9px] border border-line bg-white px-4 py-2 font-bold hover:border-koma disabled:opacity-60';
    $primary = 'shrink-0 rounded-[9px] bg-koma px-4 py-2 font-bold text-white hover:bg-koma-hover disabled:opacity-60';
    $rowClass = 'flex flex-col gap-0.5 sm:flex-row sm:justify-between sm:gap-3';
    $steps = ['copy' => 'Copy', 'freeze' => 'Pause changes', 'delta' => 'Last changes', 'verify' => 'Verify', 'switch' => 'Switch', 'completed' => 'Done'];
    $stepIndex = fn (string $phase) => match ($phase) {
        'plan', 'copy' => 0, 'freeze' => 1, 'delta' => 2, 'verify' => 3, 'switch', 'restart', 'unfreeze' => 4, default => 5,
    };
    $canAbort = $s !== null && in_array($s['phase'], \App\Media\Migration\MediaMigrationState::BEFORE_SWITCH, true);
@endphp
<div class="mt-4 rounded-[10px] border border-line p-4 text-[12.5px] leading-5" data-testid="migration-card"
    @if ($m['poll']) wire:poll.3s @endif>
    <h3 class="text-[13.5px] font-bold">Move media</h3>

    @if ($migrationNotice)
        <p role="status" class="mt-3 rounded-[10px] bg-[oklch(0.7_0.13_150_/_0.12)] px-4 py-3 font-semibold text-[oklch(0.38_0.1_150)]" data-testid="migration-notice">{{ $migrationNotice }}</p>
    @endif
    @error('migration')
        <p role="alert" class="mt-3 rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 font-semibold text-[#6d3329]" data-testid="migration-error">{{ $message }}</p>
    @enderror

    @if ($m['unfinished'])
        {{-- A move in progress --}}
        @php
            $index = $stepIndex($s['phase']);
            $copied = min($s['copied'], $s['objects']);
            $copiedBytes = min($s['copied_bytes'], $s['bytes']);
            $fraction = match ($s['phase']) {
                'copy' => $s['bytes'] > 0 ? $copiedBytes / $s['bytes'] : ($s['objects'] > 0 ? $copied / $s['objects'] : 1),
                'verify' => $s['bytes'] > 0 ? min(1, $s['verified_bytes'] / $s['bytes']) : 1,
                default => null,
            };
        @endphp
        <p class="mt-2 font-semibold" data-testid="migration-title">Moving media from {{ $s['source'] }} to {{ $s['target'] }}</p>
        <ol class="mt-3 flex flex-wrap gap-x-3 gap-y-1 text-[12px]" aria-label="Steps">
            @foreach ($steps as $key => $label)
                <li @class([
                    'flex items-center gap-1.5',
                    'font-bold text-[#1c1a18]' => $loop->index === $index,
                    'text-[oklch(0.38_0.1_150)]' => $loop->index < $index,
                    'text-faint' => $loop->index > $index,
                ]) @if ($loop->index === $index) aria-current="step" @endif>
                    <span aria-hidden="true">{{ $loop->index + 1 }}.</span>{{ $label }}@if ($loop->index < $index)<span class="sr-only"> (done)</span>@endif
                </li>
            @endforeach
        </ol>
        <p id="migration-step" class="mt-3" data-testid="migration-step">
            <span class="font-bold">{{ $s['step'] }}</span>
            @switch ($s['phase'])
                @case('copy')
                    · {{ number_format($copied) }} of {{ $files($s['objects']) }} copied ({{ $size($copiedBytes) }} of {{ $size($s['bytes']) }})
                    @break
                @case('verify')
                    · {{ number_format(min($s['verified'], $s['objects'])) }} of {{ $files($s['objects']) }} verified
                    @break
                @case('delta')
                    · copying what changed while the first copy ran
                    @break
                @case('freeze')
                    · waiting a few seconds for uploads already under way
                    @break
            @endswitch
        </p>
        @if ($fraction !== null)
            <div role="progressbar" aria-labelledby="migration-step" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ (int) floor($fraction * 100) }}"
                class="mt-2 h-2 overflow-hidden rounded-full bg-line-soft" data-testid="migration-progress">
                <div class="h-full rounded-full bg-koma transition-[width] duration-700 ease-out" style="width: {{ max(2, (int) floor($fraction * 100)) }}%"></div>
            </div>
        @endif
        @if ($s['frozen_since'])
            <p class="mt-3 rounded-[10px] bg-[#faf8f6] px-4 py-3" data-testid="migration-frozen">
                <span class="font-bold">Media changes are paused</span> ({{ $for($s['frozen_since']) }} so far): uploads, page changes, covers, logos, imports, and deletions wait until the move ends. Readers are not affected.
            </p>
        @endif

        @if ($s['waiting_for_switch'])
            {{-- Environment-managed: the operator changes the environment, then Finish --}}
            <div class="mt-3 rounded-[10px] border border-line bg-paper p-4" data-testid="migration-switch-steps">
                <p class="font-semibold">Every file is copied to {{ $s['target'] }}, and every copy is verified.</p>
                <p class="mt-1 text-muted">Media changes stay paused until the switch is finished. The server environment chooses this site's storage, so the switch is made there:</p>
                <ol class="mt-2 flex flex-col gap-1.5">
                    @foreach ($m['instructions'] as $step)
                        <li class="break-words">{{ $step }}</li>
                    @endforeach
                </ol>
                <p class="mt-2 text-faint">Finish checks that the site now uses {{ $s['target'] }}, restarts the queue workers, and opens media changes again.</p>
            </div>
            @if (in_array($s['activity'], ['queued', 'running'], true))
                <p class="mt-3 text-muted" role="status" data-testid="migration-activity" data-activity="{{ $s['activity'] }}">Finishing on the queue worker…</p>
            @elseif ($s['outcome'])
                <p role="alert" class="mt-3 rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 font-semibold text-[#6d3329]" data-testid="migration-outcome">{{ $s['outcome']['message'] }}</p>
            @endif
        @elseif ($s['error'] && ! in_array($s['activity'], ['queued', 'running'], true))
            <p role="alert" class="mt-3 rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 font-semibold text-[#6d3329]" data-testid="migration-stopped">{{ $s['error'] }}</p>
            <p class="mt-2 text-faint">Resume continues from where it stopped; nothing switches until every copy is verified. Cancel keeps media on {{ $s['source'] }}.</p>
        @else
            @if ($s['outcome'])
                <p role="alert" class="mt-3 rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 font-semibold text-[#6d3329]" data-testid="migration-outcome">{{ $s['outcome']['message'] }}</p>
            @endif
            <p class="mt-3 text-muted" role="status" data-testid="migration-activity" data-activity="{{ $s['activity'] }}">
                @switch ($s['activity'])
                    @case('queued')
                        @if ($s['queued_at'] && now()->getTimestamp() - $s['queued_at'] > \App\Media\Migration\MediaMigrationRunner::QUEUE_WAIT)
                            <span class="font-bold text-[#8a2f25]">No queue worker has started the next batch ({{ $ago($s['queued_at']) }}).</span>
                            Start the queue worker: the move waits in the queue and continues when one runs.
                        @else
                            Waiting for the queue worker to start the next batch…
                        @endif
                        @break
                    @case('running')
                        Working, a batch at a time on the queue worker. This page follows the move; you can leave it and come back.
                        @break
                    @case('stalled')
                        <span class="font-bold text-[#8a2f25]">No progress since {{ $ago($s['last_seen']) }}:</span> the queue worker may have stopped. Start it again, then choose Resume.
                        @break
                    @default
                        The move is not running. Resume continues it from where it stopped.
                @endswitch
            </p>
        @endif

        <div class="mt-3 flex flex-wrap gap-2">
            @if ($s['waiting_for_switch'])
                <button type="button" wire:click="finishMigration" wire:loading.attr="disabled" wire:target="finishMigration" class="{{ $primary }}"
                    @disabled(in_array($s['activity'], ['queued', 'running'], true))>Finish</button>
            @elseif (! in_array($s['activity'], ['queued', 'running'], true))
                <button type="button" wire:click="resumeMigration" wire:loading.attr="disabled" wire:target="resumeMigration" class="{{ $primary }}">Resume</button>
            @endif
            @if ($canAbort)
                <button type="button" wire:click="abortMigration" wire:loading.attr="disabled" wire:target="abortMigration" class="{{ $button }}"
                    wire:confirm="Cancel the move? Media stays on {{ $s['source'] }}, and media changes open again. What was copied stays on {{ $s['target'] }}.">Cancel the move</button>
            @endif
        </div>
    @elseif ($plan)
        {{-- The plan, reviewed before it starts --}}
        @php $toBucket = $plan['direction'] === 'bucket'; @endphp
        <p class="mt-2 font-semibold" data-testid="migration-plan-title">Move media to {{ $plan['target'] }}?</p>
        <dl class="mt-3 flex flex-col gap-2 text-[13px]" data-testid="migration-plan">
            <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">From</dt><dd class="break-words font-semibold sm:text-right">{{ $plan['source'] }}</dd></div>
            <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">To</dt><dd class="break-words font-semibold sm:text-right">{{ $plan['target'] }}
                <span class="block text-[12px] font-normal text-faint">{{ $plan['target_state'] === 'reused'
                    ? 'Holds '.$files($plan['target_objects']).' of this site\'s from an earlier move: they are copied over, and any this site no longer has are removed.'
                    : 'Empty.' }}</span></dd></div>
            <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">Media</dt><dd class="font-semibold sm:text-right" data-testid="migration-plan-size">{{ $files($plan['objects']) }}, {{ $size($plan['bytes']) }}</dd></div>
            <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">Files the database names</dt><dd class="font-semibold sm:text-right">{{ number_format($plan['references']) }}
                @if ($plan['missing_references'] > 0)<span class="block text-[12px] font-normal text-[#8a2f25]">{{ $files($plan['missing_references']) }} missing already; they stay missing.</span>@endif</dd></div>
            <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">Bucket downloads</dt><dd class="font-semibold sm:text-right">about {{ $size($plan['bucket_download_bytes']) }}
                <span class="block text-[12px] font-normal text-faint">{{ $toBucket ? 'Each file is read back after the copy and again in the final check.' : 'Each file is downloaded once.' }}</span></dd></div>
            <div class="{{ $rowClass }}"><dt class="shrink-0 text-muted">Time</dt><dd class="font-semibold sm:text-right" data-testid="migration-plan-estimate">
                @if ($plan['estimate_seconds'] !== null)
                    {{ $about($plan['estimate_seconds']) }}
                    @if ($plan['sampled'] > 0)<span class="block text-[12px] font-normal text-faint">From a sample of {{ $files($plan['sampled']) }} copied just now.</span>@endif
                @else
                    No estimate <span class="block text-[12px] font-normal text-faint">No file small enough to sample quickly.</span>
                @endif
            </dd></div>
        </dl>

        <div class="mt-3 rounded-[10px] bg-[#faf8f6] px-4 py-3 text-muted" data-testid="migration-plan-freeze">
            <p>Every file is copied and read back while readers keep reading. For the last pass, <span class="font-bold">media changes are paused</span>: uploads, page changes, covers, logos, imports, and deletions wait until the move ends, and readers are never paused.</p>
            <p class="mt-1.5">
                @if ($plan['managed_by'] === 'settings')
                    Once every copy is verified, this site switches to {{ $plan['target'] }} by itself, the queue workers restart, and media changes open again.
                @else
                    Once every copy is verified, the move stops with media changes still paused: you change MEDIA_DISK_DRIVER in the server environment, restart KomaEngine, and choose Finish here.
                @endif
                The old copy stays on {{ $plan['source'] }} until you remove it.
            </p>
        </div>

        <p class="mt-3" data-testid="migration-worker" data-worker="{{ $m['sync_queue'] ? 'sync' : var_export($m['worker'], true) }}">
            @if ($m['sync_queue'])
                <span class="font-bold text-[#8a2f25]">This site runs queued work inside the web request</span> (QUEUE_CONNECTION=sync), where a long move would be cut off. Use <code class="font-mono">php artisan koma:media:migrate --to={{ $plan['direction'] }}</code> instead.
            @elseif ($m['worker'] === true)
                <span class="font-bold text-[oklch(0.38_0.1_150)]">A queue worker answered.</span> The move runs there, a batch at a time.
            @elseif ($m['worker'] === null)
                <span class="text-faint">Checking for a queue worker…</span>
            @else
                <span class="font-bold text-[#8a2f25]">No queue worker has answered. Start the queue worker first:</span> the move runs there, a batch at a time, and waits in the queue until one runs.
                @switch ($m['worker_mode'])
                    @case('docker') Check that the Docker <code class="font-mono">worker</code> service is running. @break
                    @case('scheduler') The scheduler starts one every minute: check the cron job on System → Health. @break
                    @default Start it as your install guide says, such as the Ubuntu guide's systemd service.
                @endswitch
            @endif
        </p>

        <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" wire:click="startMigration" wire:loading.attr="disabled" wire:target="startMigration" class="{{ $primary }}"
                @disabled($m['sync_queue'])>Start the move</button>
            <button type="button" wire:click="cancelMigrationPlan" class="{{ $button }}">Not now</button>
        </div>
    @else
        {{-- The last move, the old copy it left, and the way to plan the next --}}
        @if ($s && $s['phase'] === 'completed')
            <p class="mt-2" data-testid="migration-last">
                Last move: {{ $files($s['objects']) }} ({{ $size($s['bytes']) }}) moved from {{ $s['source'] }} to {{ $s['target'] }}, {{ $ago($s['finished_at']) }}.
                @if ($s['pruned_at'])
                    The old copy was removed ({{ $files($s['pruned']) }}, {{ $size($s['pruned_bytes']) }}).
                @elseif (! $m['pruning'])
                    The old copy stays on {{ $s['source'] }} until you remove it.
                @endif
            </p>
            @if ($m['pruning'])
                <p class="mt-2 text-muted" role="status" data-testid="migration-pruning" data-activity="{{ $s['activity'] }}">
                    @if ($s['activity'] === 'stalled')
                        <span class="font-bold text-[#8a2f25]">Removing the old copy has made no progress since {{ $ago($s['last_seen']) }}:</span> the queue worker may have stopped. Start it again, then choose Remove the old copy.
                    @else
                        Removing the old copy on {{ $s['source'] }}, a batch at a time on the queue worker…
                    @endif
                </p>
            @endif
            @if ($s['outcome'] && ! $m['pruning'])
                <p role="alert" class="mt-3 rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 font-semibold text-[#6d3329]" data-testid="migration-outcome">{{ $s['outcome']['message'] }}</p>
            @endif

            @if ($prunePreview)
                <div class="mt-3 rounded-xl border border-koma/30 bg-paper p-4" role="region" aria-labelledby="prune-confirm-title" data-testid="prune-confirm"
                    x-data x-init="$nextTick(() => $refs.title.focus())">
                    <h4 id="prune-confirm-title" x-ref="title" tabindex="-1" class="font-display text-[15px] font-extrabold focus:outline-none">Remove the old copy?</h4>
                    <p class="mt-2">
                        This removes <span class="font-bold">{{ $files($prunePreview['objects']) }} ({{ $size($prunePreview['bytes']) }})</span> from {{ $prunePreview['source'] }}.
                        Each file goes only after its copy on {{ $prunePreview['target'] }} is read back and matches; a file that does not match is kept.
                    </p>
                    <p class="mt-2 font-bold text-[#8a2f25]">This cannot be undone. Check that the site works on {{ $prunePreview['target'] }} first, and keep a backup.</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button type="button" wire:click="confirmPrune" wire:loading.attr="disabled" wire:target="confirmPrune" class="{{ $primary }}">Remove {{ $files($prunePreview['objects']) }}</button>
                        <button type="button" wire:click="cancelPrune" class="{{ $button }}">Keep the old copy</button>
                    </div>
                </div>
            @elseif (! $s['pruned_at'] && ! $m['pruning'])
                <div class="mt-3">
                    <button type="button" wire:click="previewPrune" wire:loading.attr="disabled" wire:target="previewPrune" class="{{ $button }}">Remove the old copy…</button>
                </div>
            @endif
        @elseif ($s && $s['phase'] === 'aborted')
            <p class="mt-2 text-muted" data-testid="migration-last">The last move, to {{ $s['target'] }}, was cancelled {{ $ago($s['finished_at']) }}; media stayed on {{ $s['source'] }}.</p>
        @endif

        @if ($m['has_media'] && ! $m['pruning'] && ! $prunePreview)
            <div class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-center" data-testid="migration-start">
                @if ($m['target_ready'])
                    <button type="button" wire:click="planMigration" wire:loading.attr="disabled" wire:target="planMigration" class="{{ $button }}">
                        <span wire:loading.remove wire:target="planMigration">{{ $m['to'] === 'bucket' ? 'Plan a move to the bucket' : 'Plan a move to the local disk' }}</span>
                        <span wire:loading wire:target="planMigration">Planning…</span>
                    </button>
                    <span class="text-faint">
                        This site already has media. A move copies and checks every file while readers keep reading, then switches the site. Planning moves nothing: it checks both sides and times a short sample.
                    </span>
                @else
                    <p class="text-faint"><span class="font-bold text-muted">Move media to the bucket:</span> {{ $m['target_hint'] }}</p>
                @endif
            </div>
        @endif
    @endif
</div>
