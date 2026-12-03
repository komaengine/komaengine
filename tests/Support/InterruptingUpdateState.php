<?php

namespace Tests\Support;

use App\Engine\Updates\UpdateInterruptedException;
use App\Engine\Updates\UpdateState;

/**
 * A state file whose run stops dead at one journal step, as if its process
 * were killed there: just before writing the step, or just after. Nothing
 * in the updater cleans up after UpdateInterruptedException, and the lock
 * is released as the system releases a dead process's lock. It stops the
 * first $times times the step comes up.
 */
final class InterruptingUpdateState extends UpdateState
{
    public int $stopped = 0;

    public function __construct(private string $step, private bool $afterWriting = true, private int $times = 1) {}

    public function record(array $state, string $step, ?string $phase = null, array $changes = [], ?string $note = null): array
    {
        if (! $this->afterWriting) {
            $this->stopAt($step);
        }

        $state = parent::record($state, $step, $phase, $changes, $note);

        if ($this->afterWriting) {
            $this->stopAt($step);
        }

        return $state;
    }

    private function stopAt(string $step): void
    {
        if ($step === $this->step && $this->stopped < $this->times) {
            $this->stopped++;

            throw new UpdateInterruptedException(($this->afterWriting ? 'Killed after journaling ' : 'Killed before journaling ').$step.'.');
        }
    }
}
