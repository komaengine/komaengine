<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

// Bucket prefixes and path-less disks from Tests\Support\Buckets never
// outlive the test that made them.
uses()->afterEach(fn () => Tests\Support\Buckets::cleanUp())
    ->in('Feature', '../extensions/plugins/koma-ads/tests', '../extensions/plugins/premium-chapters/tests');

// Koma Ads and Premium Chapters reach sites only through the directory, so
// their tests find them where an installed extension lives, never among the
// bundled plugins. They read each plugin in place and install nothing there.
uses()->beforeEach(function () {
    config(['koma.paths.installed_plugins' => base_path('extensions/plugins')]);
    // Koma Ads needs 1.5.0, which VERSION does not say until that release is cut.
    if (version_compare(config('koma.version'), '1.5.0', '<')) {
        config(['koma.version' => '1.5.0']);
    }
    app()->forgetInstance(App\Engine\Plugins\PluginManager::class);
})->in('../extensions/plugins/koma-ads/tests', '../extensions/plugins/premium-chapters/tests');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}
