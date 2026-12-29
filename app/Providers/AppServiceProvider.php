<?php

namespace App\Providers;

use App\Engine\Health\Heartbeats;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\SettingsConfigBridge;
use App\Engine\Updates\TestUpdateFeed;
use App\Livewire\ActionMessages;
use App\Media\MediaStorage;
use App\Media\PublicMedia;
use App\Media\UnavailableMediaAdapter;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Rule E's decisions are remembered for one request (or queued job).
        $this->app->scoped(PublicMedia::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The media disk for settings that cannot be used (MediaStorage).
        Storage::extend(MediaStorage::UNAVAILABLE_DRIVER, function ($app, array $config) {
            $adapter = new UnavailableMediaAdapter;

            return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
        });

        $this->app->make(SettingsConfigBridge::class)->apply();
        TestUpdateFeed::apply();

        if (config('livewire.temporary_file_upload.rules') === null) {
            config()->set('livewire.temporary_file_upload.rules', [
                'required',
                'file',
                'max:'.max(
                    (int) config('koma.uploads.page_max_kb', 20480),
                    (int) config('koma.uploads.page_temporary_max_kb', 25600),
                ),
            ]);
        }

        // The uploader sends one request for each page. Livewire's own limit of
        // 60 in a minute would stop a long chapter part way.
        if (config('livewire.temporary_file_upload.middleware') === null) {
            config()->set('livewire.temporary_file_upload.middleware',
                'throttle:'.max(60, (int) config('koma.uploads.page_requests_per_minute', 1200)).',1');
        }

        Livewire::listen('dehydrate', new ActionMessages);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Back to the discussion with what was typed, not to a bare 429 page.
        $slowDown = fn (string $message) => fn (Request $request, array $headers) => $request->expectsJson()
            ? response()->json(['message' => $message], 429, $headers)
            : redirect(url()->previous().'#comments')->withInput()->withErrors(['body' => $message]);

        RateLimiter::for('comments', fn (Request $request) => Limit::perMinute(
            (int) config('koma.comments.rate_limit_per_minute', 5),
        )->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response($slowDown('That was a lot of comments at once. Wait a minute, then try again.')));

        RateLimiter::for('comment-reports', fn (Request $request) => Limit::perMinute(
            (int) config('koma.comments.report_rate_limit_per_minute', 6),
        )->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
            ->response($slowDown('That was a lot of reports at once. Wait a minute, then try again.')));

        // Profile and password changes on the account page, which check the
        // current password, so a stolen session cannot guess it quickly.
        RateLimiter::for('account', fn (Request $request) => Limit::perMinute(
            (int) config('koma.account.update_rate_limit_per_minute', 6),
        )->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Forgotten-password requests and attempts, per IP address and per
        // email address, so neither one address nor one inbox can be flooded.
        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute((int) config('koma.account.password_reset_per_minute', 5))
                ->by('ip:'.$request->ip()),
            Limit::perHour((int) config('koma.account.password_reset_per_hour', 5))
                ->by('email:'.mb_strtolower(trim((string) $request->input('email')))),
        ]);

        // Plugin webhooks carry no session, so they are limited per address.
        RateLimiter::for(PluginRoutes::WEBHOOK_LIMITER, fn (Request $request) => Limit::perMinute(
            (int) config('koma.plugins.webhook_rate_limit_per_minute', 120),
        )->by((string) $request->ip()));

        // Administrators implicitly pass every capability check.
        Gate::before(function (User $user, string $ability) {
            return $user->hasRole('Administrator') ? true : null;
        });

        // Can this user reach the admin dashboard at all?
        Gate::define('access-admin', fn (User $user) => $user->canAccessAdmin());

        // Record when a queue worker last finished a job, for the health page.
        Queue::after(fn (JobProcessed $event) => $this->app->make(Heartbeats::class)
            ->recordProcessedJob($event->job->getQueue()));
    }
}
