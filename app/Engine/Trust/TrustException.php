<?php

namespace App\Engine\Trust;

use RuntimeException;

/**
 * A signed document, signature, or trusted key was refused. The message is
 * short and written for an operator; it never quotes the document.
 */
final class TrustException extends RuntimeException {}
