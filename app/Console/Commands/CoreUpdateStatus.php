<?php

namespace App\Console\Commands;

use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\UpdateState;
use Illuminate\Console\Command;

/**
 * The Updates page's "Can this site update itself?" checklist, for a shell,
 * and the latest update's phase and journal. Read-only: it uses the facts
 * cron and the website last recorded and makes no request.
 */
class CoreUpdateStatus extends Command
{
    protected $signature = 'koma:update:status {--json : Print the checklist and the facts behind it as JSON}';

    protected $description = 'Show whether this site can update itself, and why not';

    public function handle(CoreUpdateEligibility $eligibility, UpdateState $updates): int
    {
        $result = $eligibility->evaluate($eligibility->storedWebFacts());
        $update = $updates->read();
        $result['update'] = $update === null ? null : array_intersect_key($update, array_flip([
            'id', 'from', 'to', 'phase', 'requested_by', 'requested_at', 'error', 'journal', 'next',
        ]));

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->line(match ($result['mode']) {
            'self' => 'This site can update itself.',
            'docker' => 'This site runs under Docker and updates by pulling the new image.',
            default => 'This site updates by hand. Guide: '.$result['guide_url'],
        });

        if ($result['manifest'] !== null) {
            $this->line("Newest verified release: {$result['manifest']['version']} (from {$result['manifest']['min_from']}).");
        }

        foreach ($result['checks'] as $check) {
            $this->line(($check['ok'] ? '  ok    ' : '  fail  ').$check['message']);

            if ($check['fix'] !== null) {
                $this->line('        Fix: '.$check['fix']);
            }
        }

        foreach ($result['commands'] as $command) {
            $this->line('  '.$command);
        }

        if ($update !== null) {
            $this->line("Update {$update['from']} → {$update['to']} ({$update['id']}): {$update['phase']}".($update['error'] ? ". {$update['error']}" : '.'));

            foreach (array_slice($update['journal'] ?? [], -8) as $entry) {
                $this->line("  {$entry['at']}  {$entry['step']}".(isset($entry['note']) ? "  {$entry['note']}" : ''));
            }
        }

        return self::SUCCESS;
    }
}
