<?php

namespace App\Media\Watermark;

final readonly class MarkResult
{
    /** @param  string|null  $reason  for the administrator, when it was skipped */
    public function __construct(public MarkOutcome $outcome, public ?string $reason = null) {}
}
