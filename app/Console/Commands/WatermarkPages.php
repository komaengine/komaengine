<?php

namespace App\Console\Commands;

use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\RunRefused;
use App\Media\Watermark\WatermarkRun;
use App\Models\Page;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Illuminate\Support\Sleep;

class WatermarkPages extends Command
{
    protected $signature = 'koma:watermark
        {action : apply (mark every page already on the site), remove (take every mark off), or status}
        {--json : Print the result as JSON}';

    protected $description = 'Add the saved watermark to the pages already on the site, or remove it from them';

    /** Seconds to wait for a queued batch to hand over after its page. */
    private const HANDOVER = 60;

    private const PRINT_EVERY = 5;

    public function handle(LibraryMarker $marker): int
    {
        $action = $this->argument('action');

        if ($action === 'status') {
            return $this->report($marker->status());
        }
        if (! in_array($action, [WatermarkRun::APPLY, WatermarkRun::REMOVE], true)) {
            return $this->refuse('Choose apply, remove, or status.', self::INVALID);
        }

        // Files that root writes could not be read by the web server.
        if (($refused = ExtensionCommand::refuse($this)) !== null) {
            return $refused;
        }

        try {
            $run = $this->begin($marker, $action);
            // Ctrl+C keeps the place, as Pause does in Settings.
            $this->trap(fn () => [SIGINT, SIGTERM], fn () => $marker->pause());
            $this->work($marker, (string) $run->get('token'));
        } catch (RunRefused $refused) {
            return $this->refuse($refused->getMessage());
        }

        return $this->report($marker->status());
    }

    /** Goes on with an unfinished run of the same kind, or starts one. */
    private function begin(LibraryMarker $marker, string $action): WatermarkRun
    {
        $last = WatermarkRun::current();

        if ($last?->unfinished() && $last->get('action') === $action) {
            $this->say('Continuing from where it stopped.');

            return $marker->resume();
        }

        $plan = $marker->plan($action);
        $run = $marker->start($action);
        $this->say(match (true) {
            $action === WatermarkRun::REMOVE => 'Removing the watermark from '.$this->pages($plan['pages']).'.',
            $plan['bytes'] === 0 => 'Adding the watermark to '.$this->pages($plan['pages']).'.',
            default => 'Adding the watermark to '.$this->pages($plan['pages']).'. This takes about '.Number::fileSize($plan['bytes'], 1).' more storage.',
        }.' Readers are not affected. Press Ctrl+C to pause.');

        return $run;
    }

    private function work(LibraryMarker $marker, string $token): void
    {
        $waiting = now()->getTimestamp() + self::HANDOVER;

        while (true) {
            try {
                if (! $marker->work($token, microtime(true) + self::PRINT_EVERY)) {
                    return;
                }
            } catch (RunRefused $busy) {
                if (! $busy->busy || now()->getTimestamp() > $waiting) {
                    $marker->pause();

                    throw $busy;
                }

                Sleep::for(1)->second();

                continue;
            }

            $waiting = now()->getTimestamp() + self::HANDOVER;
            $status = $marker->status();
            $this->say(number_format($status['total'] - $status['left']).' of '.$this->pages($status['total']).' done.');
        }
    }

    /** @param  array<string, mixed>|null  $status */
    private function report(?array $status): int
    {
        $ok = ! in_array($status['status'] ?? null, ['stopped', 'stalled'], true);

        if ($this->option('json')) {
            $this->line((string) json_encode(['run' => $status] + $this->site(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $ok ? self::SUCCESS : self::FAILURE;
        }

        if ($status === null) {
            $this->line('The pages already on this site have never been marked or unmarked together.');
        } else {
            $this->line(match ($status['status']) {
                'done' => ($status['action'] === WatermarkRun::APPLY ? 'Finished: the watermark was added to ' : 'Finished: the watermark was removed from ')
                    .$this->pages($status['changed']).'.',
                'cancelled' => 'Cancelled after '.$this->pages($status['changed']).'. '.$status['message'],
                'paused' => 'Paused. '.$this->toGo($status).' Run the same command again to continue.',
                'stopped' => 'Stopped: '.$status['message'].' '.$this->toGo($status),
                'stalled' => 'Stalled: nothing has happened for a few minutes. '.$this->toGo($status).' Run php artisan koma:watermark '.$status['action'].' to continue.',
                'queued' => 'Waiting for a queue worker. '.$this->toGo($status),
                default => 'Running. '.$this->toGo($status),
            });

            foreach (LibraryMarker::named($status['list']) as $entry) {
                $this->warn('Left as it was: '.$entry['label'].'. '.$entry['reason']);
            }
            if ($status['skipped'] > count($status['list'])) {
                $this->warn('… and '.$this->pages($status['skipped'] - count($status['list'])).' more.');
            }
        }

        if ($this->argument('action') === 'status') {
            $site = $this->site();
            $this->line('On this site now: '.$this->pages($site['pages']).', '.number_format($site['marked']).' with a watermark.');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{pages: int, marked: int} */
    private function site(): array
    {
        return ['pages' => Page::query()->count(), 'marked' => Page::query()->whereNotNull('mark')->count()];
    }

    /** @param  array<string, mixed>  $status */
    private function toGo(array $status): string
    {
        return $this->pages($status['left']).' to go.';
    }

    private function pages(int $count): string
    {
        return number_format($count).' '.($count === 1 ? 'page' : 'pages');
    }

    private function say(string $line): void
    {
        $this->option('json') ?: $this->line($line);
    }

    private function refuse(string $message, int $code = self::FAILURE): int
    {
        $this->option('json') ? $this->line((string) json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : $this->error($message);

        return $code;
    }
}
