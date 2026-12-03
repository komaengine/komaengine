<?php

namespace Tests\Fixtures\Plugins\Courier;

use App\Engine\Plugins\Contracts\Plugin;
use App\Support\Koma;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use RuntimeException;

/**
 * Declares a public page, a public form endpoint, and a signed webhook. With
 * the `plugin.courier.mode` setting at "throw", its route callback throws.
 */
class CourierPlugin implements Plugin
{
    public const SECRET = 'courier-fixture-signing-key';

    public function register(): void
    {
        $context = Koma::plugins()->context('courier');
        $throws = $context->settings()->get('mode') === 'throw';

        $context->routes(function (Router $router) use ($throws): void {
            if ($throws) {
                throw new RuntimeException('The courier fixture routes failed on purpose.');
            }

            $router->get('board', fn () => 'Courier board')->name('board');
            $router->post('notes', fn (Request $request) => response()->json([
                'note' => $request->input('note'),
                'session' => $request->hasSession(),
            ]))->name('notes');
        });

        $context->webhooks(function (Router $router): void {
            $router->post('delivery', function (Request $request) {
                $expected = hash_hmac('sha256', $request->getContent(), self::SECRET);

                if (! hash_equals($expected, (string) $request->header('X-Courier-Signature'))) {
                    return response()->json(['message' => 'Invalid signature.'], 400);
                }

                return response()->json([
                    'event' => $request->json('event'),
                    'session' => $request->hasSession(),
                ]);
            })->name('delivery');
        });
    }

    public function boot(): void
    {
        //
    }
}
