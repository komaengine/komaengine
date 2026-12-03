<?php

namespace Tests\Fixtures\Plugins\MarginNote;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\User;
use App\Support\Koma;

/** Adds a "Margin notes" account section that names the reader. */
class MarginNotePlugin implements Plugin
{
    public function register(): void
    {
        Koma::plugins()->context('margin-note')
            ->accountSection('notes', 'Margin notes', fn (User $reader) => 'Notes for '.$reader->name);
    }

    public function boot(): void {}
}
