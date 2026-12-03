<?php

namespace App\Engine\Updates;

use RuntimeException;

/** A core update step was refused or failed; the message says why. */
class CoreUpdateException extends RuntimeException {}
