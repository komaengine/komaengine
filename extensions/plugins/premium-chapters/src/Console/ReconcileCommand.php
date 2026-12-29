<?php

namespace KomaEngine\PremiumChapters\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use KomaEngine\PremiumChapters\Reconciler;
use KomaEngine\PremiumChapters\StripeConnection;
use KomaEngine\PremiumChapters\StripeCredentials;
use Stripe\Exception\ApiErrorException;

/**
 * `php artisan premium-chapters:reconcile`: compare recent Stripe activity
 * with this site's unlocks and repair the differences, printing and logging
 * each change. Koma's scheduler runs it every hour; running it again
 * changes nothing more.
 */
class ReconcileCommand extends Command
{
    protected $signature = 'premium-chapters:reconcile
        {--days=3 : How many days of Checkout Sessions, refunds, and disputes to read (1 to 90)}';

    protected $description = 'Repair Premium Chapters unlocks from recent Stripe activity';

    public function handle(Reconciler $reconciler): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 90]]);
        if ($days === false) {
            $this->error('--days must be a whole number from 1 to 90.');

            return self::INVALID;
        }

        $secretKey = StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY);
        if ($secretKey === '') {
            $this->line('Stripe is not set up yet, so there is nothing to reconcile.');

            return self::SUCCESS;
        }

        $changes = 0;
        $report = function (string $change) use (&$changes): void {
            $changes++;
            $this->line($change);
            Log::info('Premium Chapters reconcile: '.$change);
        };

        try {
            $unknown = $reconciler->run(StripeConnection::client($secretKey), $days, $report);
        } catch (ApiErrorException $e) {
            StripeConnection::report('reconcile', $e);
            $this->error('Stripe could not be read ('.class_basename($e).'). '.($changes > 0 ? 'The changes above were saved. ' : '').'Run it again later.');

            return self::FAILURE;
        }

        if ($unknown !== []) {
            $skipped = 'Skipped '.count($unknown).' '.(count($unknown) === 1 ? 'subscription' : 'subscriptions')
                .' this Stripe account does not have, made with other keys such as test keys: '.implode(', ', $unknown).'.';
            $this->warn($skipped);
            Log::info('Premium Chapters reconcile: '.$skipped);
        }

        $this->info($changes === 0 ? 'No changes.' : $changes.' '.($changes === 1 ? 'change' : 'changes').'.');

        return self::SUCCESS;
    }
}
