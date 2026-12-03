<?php

namespace Tests\Fixtures\Plugins\Capable;

use App\Engine\Plugins\Contracts\Plugin;
use App\Support\Koma;

/** Declares two capabilities with different default roles. */
class CapablePlugin implements Plugin
{
    public function register(): void
    {
        $context = Koma::plugins()->context('capable');
        $context->capability('manage', 'Manage capable things', ['Administrator', 'Editor']);
        $context->capability('review', 'Review capable things', ['Moderator', 'No Such Role']);
    }

    public function boot(): void
    {
        //
    }
}
