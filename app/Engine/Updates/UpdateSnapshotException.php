<?php

namespace App\Engine\Updates;

use RuntimeException;

/** A pre-update database snapshot or its restore could not be done safely. */
class UpdateSnapshotException extends RuntimeException {}
