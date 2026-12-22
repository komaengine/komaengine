<?php

use App\Engine\Account\AccountSections;
use App\Engine\Admin\AdminPages;
use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginConsole;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Extensions;
use App\Models\User;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use KomaEngine\PremiumChapters\Http\CheckoutController;
use KomaEngine\PremiumChapters\Paywall;
use KomaEngine\PremiumChapters\PremiumChaptersPlugin;
use Livewire\Livewire;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);

    // Enabled from the Plugins screen, which creates the tables, but not
    // started yet: the first start below is the one that fails.
    expect(app(PluginManager::class)->enable('premium-chapters'))->toBeTrue();
    $this->site = seedPremiumSite();
    Exceptions::fake();
});

/** The module, failing in register() or in boot() as a broken install would. */
final class FailingPremiumChapters extends PremiumChaptersPlugin
{
    public function __construct(private readonly string $stage) {}

    public function register(): void
    {
        if ($this->stage === 'register') {
            throw new RuntimeException('Intentional Premium Chapters registration failure.');
        }

        parent::register();
    }

    public function boot(): void
    {
        throw new RuntimeException('Intentional Premium Chapters boot failure.');
    }
}

/**
 * Starts the enabled plugins again and loads the route files, as the next
 * request does, with the module failing where asked.
 */
function startPremiumChapters(?string $fails = null): PluginManager
{
    app()->offsetUnset(PremiumChaptersPlugin::class);
    if ($fails !== null) {
        app()->bind(PremiumChaptersPlugin::class, fn () => new FailingPremiumChapters($fails));
    }

    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(AdminPages::class);
    app()->forgetInstance(PluginCapabilities::class);
    app()->forgetInstance(PluginRoutes::class);
    app()->forgetInstance(PluginConsole::class);
    app()->forgetInstance(AccountSections::class);
    app(PluginManager::class)->boot();

    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();

    return app(PluginManager::class);
}

test('a module that fails to start stays enabled and closes every chapter until it starts again', function (string $stage, string $message) {
    $plugins = startPremiumChapters($stage);

    expect($plugins->isEnabled('premium-chapters'))->toBeTrue()
        ->and(app(Settings::class)->get('enabled_plugins'))->toBe(['premium-chapters'])
        ->and($plugins->failures()['premium-chapters'])->toMatchArray(['stage' => $stage, 'message' => $message])
        ->and(array_keys($plugins->failedGuards()))->toBe(['premium-chapters']);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === $message);

    $access = app(ChapterAccess::class);
    foreach ([$this->site->paid, $this->site->free] as $chapter) {
        foreach ([null, $this->site->reader, $this->site->editor] as $viewer) {
            foreach ([ChapterAccess::READER, ChapterAccess::MEDIA, ChapterAccess::COMMENT] as $context) {
                $decision = $access->decide($chapter, $viewer, $context);

                expect($decision->reason())->toBe(ChapterAccessDecision::PLUGIN_ERROR)
                    ->and($decision->deniedBy())->toBe('premium-chapters');
            }
        }
    }

    $images = $this->site->pages->map(fn ($page) => route('media.page', [$this->site->series, $this->site->paid, $page]));
    foreach ([null, $this->site->reader, $this->site->editor] as $viewer) {
        $viewer === null ? auth()->logout() : $this->actingAs($viewer);

        foreach ([$this->site->paid, $this->site->free] as $chapter) {
            $this->get(premiumReaderUrl($chapter))
                ->assertForbidden()
                ->assertSee('This chapter cannot be opened right now. Please try again later.')
                ->assertDontSee('this chapter for USD')
                ->assertDontSee('Buy for')
                ->assertDontSee('/pages/', false);
        }
        foreach ($images as $image) {
            $this->get($image)->assertNotFound();
        }
    }

    // The next request fails the same way and is closed the same way, rather
    // than finding the module disabled and the paid chapter free.
    expect(startPremiumChapters($stage)->failedGuards())->toHaveKey('premium-chapters');
    auth()->logout();
    $this->get(premiumReaderUrl($this->site->paid))->assertForbidden();
    $this->get($images[0])->assertNotFound();

    // The first request that starts it cleanly reads by its prices again.
    $plugins = startPremiumChapters();

    expect($plugins->isEnabled('premium-chapters'))->toBeTrue()
        ->and($plugins->failedGuards())->toBe([])
        ->and(app(ChapterAccess::class)->decide($this->site->paid, $this->site->reader, ChapterAccess::READER)->reason())
        ->toBe(Paywall::PURCHASE_REQUIRED);
    $this->get(premiumReaderUrl($this->site->paid))->assertForbidden()->assertSee('Sign in to buy this chapter for USD 1.99.');
    $this->get(premiumReaderUrl($this->site->free))->assertOk();
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden()->assertSee('Buy for USD 1.99');
    $this->actingAs($this->site->editor)->get($images[0])->assertOk();
})->with([
    'in register()' => ['register', 'Intentional Premium Chapters registration failure.'],
    'in boot()' => ['boot', 'Intentional Premium Chapters boot failure.'],
]);

test('a process that cannot find the module keeps paid chapters closed to guests instead of disabling it', function () {
    // A container without the module's folder, as when it was copied by hand
    // into another container only.
    config(['koma.paths.installed_plugins' => base_path('extensions/no-plugins-here')]);
    $plugins = startPremiumChapters();

    expect($plugins->isEnabled('premium-chapters'))->toBeTrue()
        ->and(app(Settings::class)->get('enabled_plugins'))->toBe(['premium-chapters'])
        ->and($plugins->failedGuards())->toBe([
            'premium-chapters' => ['stage' => 'loading', 'message' => 'The plugin manifest could not be found.'],
        ]);

    $image = route('media.page', [$this->site->series, $this->site->paid, $this->site->pages[0]]);
    $this->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('This chapter cannot be opened right now. Please try again later.')
        ->assertDontSee('/pages/', false);
    $this->get($image)->assertNotFound();
    expect(app(ChapterAccess::class)->decide($this->site->paid, null, ChapterAccess::READER)->deniedBy())
        ->toBe('premium-chapters');

    // A container that has the folder sells the paid chapter again.
    config(['koma.paths.installed_plugins' => base_path('extensions/plugins')]);
    $plugins = startPremiumChapters();

    expect($plugins->isEnabled('premium-chapters'))->toBeTrue()
        ->and($plugins->failedGuards())->toBe([]);
    $this->get(premiumReaderUrl($this->site->paid))->assertForbidden()->assertSee('Sign in to buy this chapter for USD 1.99.');
    $this->get($image)->assertNotFound();
    $this->get(premiumReaderUrl($this->site->free))->assertOk();
});

test('Buy starts no Checkout while the module fails to start', function () {
    $stripe = routedStripe();

    // A failure in boot() leaves the routes register() added in place.
    startPremiumChapters('boot');

    $this->actingAs($this->site->reader)
        ->post(route('plugin.premium-chapters.buy', [$this->site->series, '1']))
        ->assertRedirect(premiumReaderUrl($this->site->paid))
        ->assertSessionHas(CheckoutController::STATUS, 'This chapter is not on sale right now.');

    expect($stripe->requests)->toBe([]);
});

test('staff disabling a module that failed to start opens its paid chapters, as disabling always does', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    startPremiumChapters('register');

    Livewire::actingAs($admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSeeInOrder([
            'Premium Chapters',
            'Guards access',
            'Failed during register: every chapter is closed',
            'Intentional Premium Chapters registration failure.',
        ])
        ->call('togglePlugin', 'premium-chapters')
        ->assertDontSee('every chapter is closed')
        ->assertSee('Disabled after register failure');

    expect(app(PluginManager::class)->isEnabled('premium-chapters'))->toBeFalse()
        ->and(app(PluginManager::class)->failedGuards())->toBe([]);

    // The next request does not start the module at all.
    expect(startPremiumChapters('register')->failedGuards())->toBe([]);
    auth()->logout();
    $this->get(premiumReaderUrl($this->site->paid))->assertOk();
    $this->get(route('media.page', [$this->site->series, $this->site->paid, $this->site->pages[0]]))->assertOk();
});
