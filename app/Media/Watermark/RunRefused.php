<?php

namespace App\Media\Watermark;

use RuntimeException;

/** Why the pages already on the site are not being marked now, in words for the administrator. */
final class RunRefused extends RuntimeException
{
    /** @param  bool  $busy  another batch is at work, so trying again in a moment will do */
    public function __construct(string $message, public readonly bool $busy = false)
    {
        parent::__construct($message);
    }
}
