<?php

namespace Koma\Plugins\HelloKoma;

use App\Models\Series;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * `php artisan hello-koma:greet`: says hello on the command line and in the
 * application log. The plugin also runs it once a day from the scheduler,
 * which discards command output, so the log line is how you see it ran.
 */
class GreetCommand extends Command
{
    protected $signature = 'hello-koma:greet';

    protected $description = 'Say hello from the Hello Koma example plugin';

    public function handle(): int
    {
        $message = 'Hello from Koma! This site has '.Series::query()->published()->count().' published series.';

        $this->info($message);
        Log::info('Hello Koma: '.$message);

        return self::SUCCESS;
    }
}
