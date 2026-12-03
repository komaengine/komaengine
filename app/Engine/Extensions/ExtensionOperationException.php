<?php

namespace App\Engine\Extensions;

use RuntimeException;

/** An install, update, or delete was refused or failed; the message is for an operator. */
final class ExtensionOperationException extends RuntimeException {}
