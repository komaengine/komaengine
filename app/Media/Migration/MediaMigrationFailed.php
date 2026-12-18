<?php

namespace App\Media\Migration;

use RuntimeException;
use Throwable;

/**
 * A media migration that stopped, with a fixed code that the migration's
 * state records and a message for the operator. Messages name object keys
 * and the variables to fix, never an endpoint's answer, a key, or a secret.
 */
final class MediaMigrationFailed extends RuntimeException
{
    public function __construct(public readonly string $problem, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
