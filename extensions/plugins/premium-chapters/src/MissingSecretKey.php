<?php

namespace KomaEngine\PremiumChapters;

use RuntimeException;

/** Stripe must be read and no secret key is saved or set in the environment. */
final class MissingSecretKey extends RuntimeException
{
    public function __construct(string $doing)
    {
        parent::__construct('Premium Chapters needs the Stripe secret key to '.$doing.'.');
    }
}
