<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * The release's stylesheet is built from core's own views, so a class that
 * only a plugin uses does nothing. resources/css/app.css lists what is read.
 * Classes that a view puts together in PHP are not checked.
 */

test('the directory plugins use only classes that a release has styles for', function (string $slug) {
    $read = fn (array $files): string => collect($files)->map(fn ($file): string => File::get((string) $file))->implode("\n");
    $core = $read([
        ...collect(File::allFiles(resource_path()))->filter(fn ($file): bool => Str::endsWith($file->getFilename(), ['.blade.php', '.js', '.css'])),
        ...File::glob(base_path('vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php')),
        ...collect(File::allFiles(base_path('themes')))->filter(fn ($file): bool => $file->getExtension() === 'css'),
    ]);
    // As written in views, and as selectors in stylesheets.
    $styled = array_flip([...preg_split('/[\s"\'`<>]+/', $core), ...preg_split('/[\s{}:,>]+/', $core)]);

    $unstyled = collect(File::allFiles(base_path("extensions/plugins/{$slug}/resources/views")))
        ->flatMap(function ($view) use ($styled, $slug): array {
            $source = File::get((string) $view);
            preg_match_all('/\sclass="([^"]*)"/', $source, $plain);
            preg_match_all('/@class\(\[(.*?)\]\)/s', $source, $lists);
            // In a list, the strings are classes, but not in its conditions, such as $result['ok'].
            preg_match_all("/'([^']*)'/", preg_replace('/\$\w+\[[^\]]*\]/', '', implode(' ', $lists[1])), $listed);
            $classes = preg_split('/\s+/', preg_replace('/\{\{.*?\}\}/s', ' ', implode(' ', [...$plain[1], ...$listed[1]])), flags: PREG_SPLIT_NO_EMPTY);

            return collect($classes)->unique()
                ->reject(fn (string $class): bool => isset($styled[$class]) || isset($styled[".{$class}"]) || str_contains($source, ".{$class}") || str_starts_with($class, "{$slug}-"))
                ->map(fn (string $class): string => $view->getRelativePathname().': '.$class)
                ->all();
        });

    expect($unstyled->values()->all())->toBe([]);
})->with(['koma-ads', 'premium-chapters']);
