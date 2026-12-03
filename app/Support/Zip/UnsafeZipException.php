<?php

namespace App\Support\Zip;

use RuntimeException;

/** A ZIP was refused before or while it was unpacked. */
final class UnsafeZipException extends RuntimeException {}
