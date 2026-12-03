<?php

namespace Tests\Fixtures\Plugins\Keepsake;

use App\Engine\Plugins\Contracts\Plugin;

/** Owns the plugin_keepsake_notes table through its own migration. */
class KeepsakePlugin implements Plugin
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        //
    }
}
