<?php

namespace Tests\Fixtures\Plugins;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Illuminate\Routing\Router;
use RuntimeException;

/**
 * Declares `guards_access` and asks signed-out readers to sign in for every
 * chapter. `testing.gatekeeper_fails` set to `register`, `boot`, or `routes`
 * makes it throw there.
 */
class GatekeeperPlugin implements Plugin
{
    public function register(): void
    {
        $fails = config('testing.gatekeeper_fails');

        if ($fails === 'register') {
            throw new RuntimeException('Intentional gatekeeper registration failure.');
        }

        Hook::addFilter('chapter.access', function (ChapterAccessDecision $decision, Chapter $chapter, ?User $viewer): ChapterAccessDecision {
            return $viewer === null ? $decision->deny(ChapterAccessDecision::SIGN_IN_REQUIRED) : $decision;
        });

        if ($fails === 'routes') {
            Koma::plugins()->context('gatekeeper')->routes(function (Router $router): void {
                throw new RuntimeException('Intentional gatekeeper route failure.');
            });
        }
    }

    public function boot(): void
    {
        if (config('testing.gatekeeper_fails') === 'boot') {
            throw new RuntimeException('Intentional gatekeeper boot failure.');
        }
    }
}
