<?php

namespace Tests\Support;

use App\Media\ProcessedImage;
use App\Media\Watermark\Mark;
use App\Media\Watermark\PageStamper;
use Closure;

/** Lets something happen to a page while its mark is being drawn, once. */
final class StampThen extends PageStamper
{
    private ?Closure $meanwhile;

    public function __construct(Closure $meanwhile)
    {
        parent::__construct();
        $this->meanwhile = $meanwhile;
    }

    public function stamp(string $original, Mark $mark): ProcessedImage
    {
        $stamped = parent::stamp($original, $mark);
        [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
        $meanwhile === null ?: $meanwhile();

        return $stamped;
    }
}
