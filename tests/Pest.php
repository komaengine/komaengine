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
    ->in('Feature', '../extensions/plugins/premium-chapters/tests');

// Premium Chapters reaches sites only through the directory, so its tests
// find it where an installed extension lives, never among the bundled
// plugins. They read the module in place and install nothing there.
uses()->beforeEach(function () {
    config(['koma.paths.installed_plugins' => base_path('extensions/plugins')]);
    app()->forgetInstance(App\Engine\Plugins\PluginManager::class);
})->in('../extensions/plugins/premium-chapters/tests');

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
