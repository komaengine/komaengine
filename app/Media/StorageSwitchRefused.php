<?php

namespace App\Media;

use RuntimeException;

/**
 * A Settings switch of media storage that changed nothing, with a message
 * for the administrator that names no credential or provider answer.
 */
final class StorageSwitchRefused extends RuntimeException {}
