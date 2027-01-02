<?php

namespace App\Livewire\Admin;

use App\Engine\Health\Heartbeats;
use App\Jobs\ApplyWatermark;
use App\Media\Migration\MediaMigrationRunner;
use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\RunRefused;
use App\Media\Watermark\Watermark;
use App\Media\Watermark\WatermarkRun;
use App\Models\Page;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The pages already on the site, inside Settings → Media & Storage → Watermark:
 * how many carry the saved mark, and a run (LibraryMarker) that adds it to the
 * others or takes every mark off. A component of its own, so that following a
 * run never touches what is being typed into the settings around it.
 */
class WatermarkLibrary extends Component
{
    /** What a run would do, shown before it starts. @var array<string, mixed>|null */
    #[Locked]
    public ?array $plan = null;

    /** The watermark, or its logo, was saved in the form around this. */
    #[On('watermark-saved')]
    #[On('watermark-logo-changed')]
    public function saved(): void
    {
        $this->plan = null;
        $this->resetErrorBag();
    }

    public function review(string $action, LibraryMarker $marker, MediaMigrationRunner $queue): void
    {
        Gate::authorize('manage_settings');
        abort_unless(in_array($action, [WatermarkRun::APPLY, WatermarkRun::REMOVE], true), 422);
        $this->resetErrorBag();

        // A job that does nothing shows whether a worker is there.
        $this->plan = $marker->plan($action) + ['ping_at' => $this->queueRunsInRequest() ? null : $queue->ping()];
    }

    public function dismiss(): void
    {
        $this->plan = null;
        $this->resetErrorBag();
    }

    public function start(LibraryMarker $marker): void
    {
        $this->attempt(function () use ($marker): void {
            if ($this->plan !== null && ! $this->queueRunsInRequest()) {
                ApplyWatermark::workOn($marker->start($this->plan['action']));
            }
        });
        $this->plan = null;
    }

    public function resume(LibraryMarker $marker): void
    {
        $this->attempt(function () use ($marker): void {
            if (! $this->queueRunsInRequest()) {
                ApplyWatermark::workOn($marker->resume());
            }
        });
    }

    public function pause(LibraryMarker $marker): void
    {
        $this->attempt($marker->pause(...));
    }

    public function cancel(LibraryMarker $marker): void
    {
        $this->attempt($marker->cancel(...));
    }

    public function render(LibraryMarker $marker, Watermark $watermark, Heartbeats $heartbeats): View
    {
        $run = $marker->status();
        $worker = isset($this->plan['ping_at']) ? $heartbeats->answeredSince($this->plan['ping_at']) : null;

        return view('livewire.admin.watermark-library', [
            'run' => $run,
            'list' => $run === null ? [] : LibraryMarker::named($run['list']),
            'pages' => $this->pages($watermark->mark()?->fingerprint()),
            'on' => $watermark->mark() !== null,
            'sync' => $this->queueRunsInRequest(),
            'worker' => $worker,
            // A worker that did not answer may still be started while this is open.
            'poll' => in_array($run['status'] ?? null, ['queued', 'running'], true) || ($run['finishing_page'] ?? false)
                || (isset($this->plan['ping_at']) && $worker !== true && now()->getTimestamp() - $this->plan['ping_at'] < 120),
        ]);
    }

    /** @return array{all: int, same: int, other: int, none: int} */
    private function pages(?string $target): array
    {
        $pages = Page::query()->toBase()->selectRaw(
            'count(*) as total, count(mark) as marked, coalesce(sum(case when mark = ? then 1 else 0 end), 0) as same',
            [$target ?? ''],
        )->first();

        return [
            'all' => (int) $pages->total,
            'same' => (int) $pages->same,
            'other' => (int) $pages->marked - (int) $pages->same,
            'none' => (int) $pages->total - (int) $pages->marked,
        ];
    }

    private function attempt(Closure $change): void
    {
        Gate::authorize('manage_settings');
        $this->resetErrorBag();

        try {
            $change();
        } catch (RunRefused $refused) {
            $this->addError('run', $refused->getMessage());
        }
    }

    private function queueRunsInRequest(): bool
    {
        return config('queue.connections.'.config('queue.default').'.driver') === 'sync';
    }
}
