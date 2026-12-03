<?php

namespace App\Engine\Updates;

use RuntimeException;

/**
 * A run of the updater must stop where it is, as if its process had died:
 * another run took the update over after this one held the lock for too
 * long. Nothing catches it to clean up; the next run resumes from the
 * journal.
 */
class UpdateInterruptedException extends RuntimeException {}
