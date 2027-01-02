{{-- The pages already on the site: what they carry, and a run that marks or unmarks them. --}}
@php
    use App\Media\Watermark\WatermarkRun;

    $count = fn (int $pages) => number_format($pages).' '.($pages === 1 ? 'page' : 'pages');
    $size = fn (int $bytes) => \Illuminate\Support\Number::fileSize($bytes, precision: 1);
    $button = 'rounded-[9px] border border-line bg-white px-4 py-2 text-[12.5px] font-bold hover:border-koma disabled:opacity-60';
    $primary = 'rounded-[9px] bg-koma px-4 py-2 text-[12.5px] font-bold text-white hover:bg-koma-hover disabled:opacity-60';
    $alert = 'rounded-[10px] border border-koma/25 bg-koma-soft/50 px-4 py-3 font-semibold text-[#6d3329]';
    $applying = ($run['action'] ?? null) === WatermarkRun::APPLY;
    $todo = $pages['other'] + $pages['none'];
    $marked = $pages['same'] + $pages['other'];
@endphp
<div class="border-t border-line pt-4 text-[12.5px] leading-5" data-testid="watermark-library" @if ($poll) wire:poll.3s @endif>
    <h3 class="text-[13.5px] font-bold">Pages already on this site</h3>

    <p class="mt-1 text-muted" data-testid="watermark-pages">
        @if ($pages['all'] === 0)
            There are none yet.
        @elseif ($on)
            {{ $count($pages['same']) }} with the saved watermark, {{ number_format($pages['other']) }} with an earlier one, and {{ number_format($pages['none']) }} without.
        @elseif ($marked > 0)
            The watermark is off, and {{ $count($marked) }} still {{ $marked === 1 ? 'carries' : 'carry' }} one. Turning it off does not remove it from them.
        @else
            None of them has a watermark.
        @endif
    </p>

    @error('run')<p role="alert" class="mt-3 {{ $alert }}" data-testid="watermark-run-error">{{ $message }}</p>@enderror

    @if ($run && $run['unfinished'])
        @php $done = $run['total'] - $run['left']; $percent = $run['total'] > 0 ? (int) floor($done / $run['total'] * 100) : 100; @endphp
        <div class="mt-3" data-testid="watermark-run" data-status="{{ $run['status'] }}">
            <p id="watermark-run-progress">
                <span class="font-bold">{{ $applying ? 'Adding the watermark' : 'Removing the watermark' }}</span>
                · {{ number_format($done) }} of {{ $count($run['total']) }} done
            </p>
            <div role="progressbar" aria-labelledby="watermark-run-progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}" class="mt-2 h-2 overflow-hidden rounded-full bg-line-soft">
                <div class="h-full rounded-full bg-koma transition-[width] duration-700 ease-out" style="width: {{ max(2, $percent) }}%"></div>
            </div>
            <div class="mt-3" role="status">
                @switch ($run['status'])
                    @case('queued')
                        @if ($run['queued_for'] > 60)
                            <p><span class="font-bold text-[#8a2f25]">No queue worker has started it yet.</span> Start the queue worker, or run <code class="break-words font-mono">php artisan koma:watermark {{ $run['action'] }}</code> on the server.</p>
                        @else
                            <p class="text-muted">Waiting for the queue worker…</p>
                        @endif
                        @break
                    @case('running')
                        <p class="text-muted">Readers can keep reading. You can leave this page and come back.</p>
                        @break
                    @case('stalled')
                        <p><span class="font-bold text-[#8a2f25]">Nothing has happened for a few minutes.</span> The queue worker may be busy with an import, or it may have stopped. If it has, start it again, then choose Resume.</p>
                        @break
                    @case('paused')
                        <p class="text-muted">Paused. Resume goes on from here.</p>
                        @break
                    @case('stopped')
                        <p class="{{ $alert }}">{{ $run['message'] }}</p>
                        @break
                @endswitch
            </div>
            <div class="mt-3 flex flex-wrap gap-2">
                @if (in_array($run['status'], ['queued', 'running'], true))
                    <button type="button" wire:click="pause" wire:loading.attr="disabled" class="{{ $button }}">Pause</button>
                @elseif ($sync)
                    <p class="w-full">To resume, run <code class="break-words font-mono">php artisan koma:watermark {{ $run['action'] }}</code> on the server.</p>
                @else
                    <button type="button" wire:click="resume" wire:loading.attr="disabled" class="{{ $primary }}">Resume</button>
                @endif
                <button type="button" wire:click="cancel" wire:loading.attr="disabled" class="{{ $button }}"
                    wire:confirm="Cancel? {{ $applying ? 'Pages marked so far keep the watermark, and the others stay as they are.' : 'Pages done so far stay without the watermark, and the others keep it.' }}">Cancel</button>
            </div>
        </div>
    @elseif ($plan)
        @php $adding = $plan['action'] === WatermarkRun::APPLY; @endphp
        <div class="mt-3 rounded-[10px] border border-line p-4" data-testid="watermark-plan">
            @if ($plan['problem'])
                <p role="alert" class="font-semibold text-[#8a2f25]">{{ $plan['problem'] }}</p>
            @else
                <p class="text-[13px] font-bold">{{ $adding ? 'Add the saved watermark to '.$count($plan['pages']).'?' : 'Remove the watermark from '.$count($plan['pages']).'?' }}</p>
                <ul class="mt-2 list-disc pl-5 text-muted">
                    @if ($adding)
                        <li>It uses the watermark as it is saved. Changes in the form above count once you save them.</li>
                        @if ($plan['bytes'] > 0)
                            <li>It takes about {{ $size($plan['bytes']) }} more storage{{ $plan['free'] === null ? '' : ', and '.$size($plan['free']).' is free' }}.</li>
                        @endif
                        <li>The originals are kept, so you can remove the watermark later.</li>
                    @else
                        <li>Readers get the originals again, and the marked copies are deleted.</li>
                        @if ($on)
                            <li>The watermark stays on, so new pages still get it. To stop that, choose Nothing (off) above and save.</li>
                        @endif
                    @endif
                    <li>Readers can keep reading while it runs. You can pause or cancel it.</li>
                </ul>
                <p class="mt-3" data-testid="watermark-worker" data-worker="{{ $sync ? 'sync' : var_export($worker, true) }}">
                    @if ($sync)
                        <span class="font-bold text-[#8a2f25]">This site has no queue worker</span> (QUEUE_CONNECTION=sync). Run <code class="break-words font-mono">php artisan koma:watermark {{ $plan['action'] }}</code> on the server instead.
                    @elseif ($worker === true)
                        <span class="font-bold text-[oklch(0.38_0.1_150)]">A queue worker answered.</span>
                    @elseif ($worker === null)
                        <span class="text-faint">Checking for a queue worker…</span>
                    @else
                        <span class="font-bold text-[#8a2f25]">No queue worker has answered.</span> This waits until one runs. You can also run <code class="break-words font-mono">php artisan koma:watermark {{ $plan['action'] }}</code> on the server.
                    @endif
                </p>
            @endif
            <div class="mt-3 flex flex-wrap gap-2">
                @if (! $plan['problem'] && ! $sync)
                    <button type="button" wire:click="start" wire:loading.attr="disabled" class="{{ $primary }}">{{ $adding ? 'Add the watermark' : 'Remove the watermark' }}</button>
                @endif
                <button type="button" wire:click="dismiss" class="{{ $button }}">{{ $plan['problem'] ? 'Close' : 'Not now' }}</button>
            </div>
        </div>
    @else
        @if ($run)
            <p role="status" class="mt-3 {{ $run['status'] === 'done' ? 'rounded-[10px] bg-[oklch(0.7_0.13_150_/_0.12)] px-4 py-3 font-semibold text-[oklch(0.38_0.1_150)]' : 'rounded-[10px] bg-[#faf8f6] px-4 py-3' }}" data-testid="watermark-run" data-status="{{ $run['status'] }}">
                @if ($run['status'] === 'done')
                    {{ $applying ? 'Added the watermark to' : 'Removed the watermark from' }} {{ $count($run['changed']) }}, {{ \Illuminate\Support\Carbon::createFromTimestamp($run['finished_at'])->diffForHumans() }}.
                @else
                    {{ $run['message'] ?? 'Cancelled after '.$count($run['changed']).'. The others are as they were.' }}
                @endif
            </p>
        @endif
        @if (($on && $todo > 0) || $marked > 0)
            <div class="mt-3 flex flex-wrap gap-2">
                @if ($on && $todo > 0)
                    <button type="button" wire:click="review('apply')" wire:loading.attr="disabled" class="{{ $button }}">Add to {{ $count($todo) }}…</button>
                @endif
                @if ($marked > 0)
                    <button type="button" wire:click="review('remove')" wire:loading.attr="disabled" class="{{ $button }}">Remove from {{ $count($marked) }}…</button>
                @endif
            </div>
        @endif
    @endif

    @if ($list && ! $plan)
        <details class="mt-3" data-testid="watermark-skipped">
            <summary class="cursor-pointer font-bold">{{ $count($run['skipped']) }} left as {{ $run['skipped'] === 1 ? 'it was' : 'they were' }}</summary>
            <ul class="mt-2 list-disc pl-5 text-muted">
                @foreach ($list as $entry)
                    <li>{{ $entry['label'] }}. {{ $entry['reason'] }}</li>
                @endforeach
                @if ($run['skipped'] > count($run['list']))
                    <li>And {{ number_format($run['skipped'] - count($run['list'])) }} more.</li>
                @endif
            </ul>
        </details>
    @endif
</div>
