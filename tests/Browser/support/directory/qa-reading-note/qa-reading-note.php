<?php

namespace KomaQa\ReadingNote;

use App\Engine\Plugins\Contracts\Plugin;

/** Browser QA fixture installed from the local directory; it adds nothing. */
class QaReadingNotePlugin implements Plugin
{
    public function register(): void {}

    public function boot(): void {}
}
