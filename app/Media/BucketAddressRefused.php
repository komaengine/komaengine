<?php

namespace App\Media;

use RuntimeException;

/**
 * A bucket check that did not connect, with the fixed failure code to
 * report: address_refused, or unreachable when the host has no address.
 */
final class BucketAddressRefused extends RuntimeException
{
    public function __construct(public readonly string $problem)
    {
        parent::__construct('The bucket address was not contacted.');
    }
}
