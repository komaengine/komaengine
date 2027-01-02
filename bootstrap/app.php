<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;

// What PHP warned about before the first line ran, such as files it left out of
// the request. Kept now, because any later warning takes its place, even a
// suppressed one: without an .env file, looking for it is enough.
defined('KOMA_STARTUP_WARNING') || define('KOMA_STARTUP_WARNING', (string) (error_get_last()['message'] ?? ''));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Plugin webhooks, after every other route and outside the web and
        // api groups: no session and no CSRF check.
        then: fn () => require __DIR__.'/../routes/webhooks.php',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Which proxies are believed is TRUSTED_PROXIES, in config/trustedproxy.php.
        $middleware->trustProxies(headers: \App\Support\TrustedProxies::HEADERS);
        // Maintenance mode reads its bypass cookie before cookies are
        // decrypted. Update now gives the administrator one (it carries its
        // own HMAC), so it must go out unencrypted.
        $middleware->encryptCookies(except: ['laravel_maintenance']);
        $middleware->web(append: [
            \App\Http\Middleware\EnsureKomaInstalled::class,
            \App\Http\Middleware\DiscourageSearchEngines::class,
            // A password change signs the account out on every other device.
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \App\Http\Middleware\ApplyThemePreview::class,
        ]);
        $middleware->api(prepend: [
            \App\Http\Middleware\EnsureKomaInstalled::class,
        ]);
        // Media answers a CDN may keep go out without cookies; global, so it
        // sees the cookies the web group adds. Nothing changes without a CDN.
        $middleware->append(\App\Http\Middleware\ShareableMediaResponses::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (PostTooLargeException $exception, Request $request) {
            if ($request->is('admin/archives/import')) {
                return redirect()->route('admin.archives.import', [
                    'upload_error' => 'post_too_large',
                ]);
            }

            return null;
        });

        $exceptions->render(function (\App\Community\CommentsDisabledException $exception, Request $request) {
            return $request->expectsJson()
                ? response()->json(['message' => $exception->getMessage()], 403)
                : response($exception->getMessage(), 403);
        });

        // Any media write that no screen or endpoint handles itself, while a
        // media migration pauses them: a temporary refusal, never a 500.
        $exceptions->render(function (\App\Media\Migration\MediaWritesFrozen $exception, Request $request) {
            $headers = ['Retry-After' => (string) \App\Media\Migration\MediaWriteFreeze::RETRY_AFTER];

            return $request->expectsJson()
                ? response()->json(['message' => $exception->getMessage()], 503, $headers)
                : response($exception->getMessage(), 503, $headers);
        });
    })->create();
