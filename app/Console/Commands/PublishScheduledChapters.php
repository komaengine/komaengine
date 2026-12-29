<?php

namespace App\Console\Commands;

use App\Models\Chapter;
use Illuminate\Console\Command;
use Throwable;

class PublishScheduledChapters extends Command
{
    protected $signature = 'koma:publish-scheduled';

    protected $description = 'Publish chapters whose scheduled publication time has arrived';

    public function handle(): int
    {
        $published = 0;
        $failed = 0;

        Chapter::query()
            ->due()
            ->orderBy('id')
            ->chunkById(100, function ($chapters) use (&$published, &$failed) {
                foreach ($chapters as $chapter) {
                    try {
                        if ($chapter->publishDue()) {
                            $published++;
                        }
                    } catch (Throwable $exception) {
                        // A plugin's announcement failed. The chapter is out;
                        // the others that are due must not wait for it.
                        report($exception);
                        $failed++;
                    }
                }
            });

        $this->info($published === 1
            ? 'Published 1 scheduled chapter.'
            : "Published {$published} scheduled chapters.");

        if ($failed > 0) {
            $this->warn("A plugin failed for {$failed} more. See the application log.");
        }

        return self::SUCCESS;
    }
}
