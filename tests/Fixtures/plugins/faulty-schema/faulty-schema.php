<?php

namespace Tests\Fixtures\Plugins\FaultySchema;

use App\Engine\Plugins\Contracts\Plugin;

/** Its second migration throws, so enabling it must fail. */
class FaultySchemaPlugin implements Plugin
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
