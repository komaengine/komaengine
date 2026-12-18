<?php

namespace App\Media\Migration;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

/**
 * A media write refused while a media migration holds its write freeze. Its
 * message is the one administrators see; it is expected, so never reported.
 */
final class MediaWritesFrozen extends RuntimeException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct(MediaWriteFreeze::MESSAGE);
    }
}
