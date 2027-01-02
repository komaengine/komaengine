<?php

use KomaEngine\KomaAds\CodeCheck;

/*
 * Which pasted code would break the page it is on.
 */

require_once dirname(__DIR__).'/src/CodeCheck.php';

uses(Tests\TestCase::class);

test('code that ends what it starts is fine', function (string $code) {
    expect(CodeCheck::problem($code))->toBeNull();
})->with([
    'plain text' => 'Read our sponsor < 5 minutes & more',
    'a banner' => '<a href="https://shop.example/?a=1&b=2"><img src="https://shop.example/b.png" alt=""></a>',
    'an ad unit' => '<script async src="https://ads.example/show.js?client=ca-1" crossorigin="anonymous"></script><ins class="unit" style="display:block" data-ad-slot="1"></ins><script>(adsbygoogle = window.adsbygoogle || []).push({});</script>',
    'a script that writes tags' => '<script>document.write("<div>" + "<scr" + "ipt src=\'x\'></scr" + "ipt>");</script>',
    'old comments around a script' => "<script>\n<!--\nvar a = 1;\n//-->\n</script>",
    'a script in a comment in a script' => '<script><!-- <script>x</script> --></script>',
    'an empty comment in a script' => '<script>var a = "<!-->"; b = "<script>";</script>',
    'an if comment' => '<!--[if IE]><p>Old</p><![endif]--><p>New</p>',
    'the short comments' => '<!--><b>x</b><!---><b>y</b>',
    'a comment closed with a mark' => '<!-- a --!><b>x</b>',
    'a > in a value' => '<div data-a="1 > 0" data-b=\'<div>\'>x</div>',
    'values without quotes' => '<img src=https://ads.example/a/b.gif?x=1 width=1 height=1><iframe src=https://ads.example/f/></iframe>',
    'ends that may be left out' => '<ul><li>One<li>Two</ul><table><tr><td>1<td>2</table><p>End',
    'a drawing' => '<svg viewBox="0 0 1 1"><path d="M0 0"/><g><circle r="1"/></g></svg>',
    'an empty drawing' => '<svg width="1" height="1"/><b>x</b>',
    'a whole page' => '<!DOCTYPE html><html><head><title>x</title></head><body><div>x</div></body></html>',
    'any case' => '<DIV><Script>x</SCRIPT ></div>',
    'text that looks like a tag' => '<noscript><div></noscript><textarea><b></textarea>',
    'an own element' => '<amp-ad width="300" height="250"></amp-ad>',
    'tags closed in the wrong order' => '<center><a href="x"><img src="y"></center></a><b><i>Sponsor</b></i><a href="x"><div>y</a></div>',
    'a stray =' => '<img src="x" ="">',
    'a list left open in a closed div' => '<div><ul><li>x</div>',
    'an extra </p>' => '<b>x</b></p>',
    'inside each other' => '<div><div><span><b>x</b></span></div></div>',
    'an empty attribute' => '<div data-a= ></div><div data-b=></div>',
    'spaces around =' => '<div data-a = "x>y"></div>',
]);

test('code that breaks off in the middle is not', function (string $code, string $problem) {
    expect(CodeCheck::problem($code))->toContain($problem);
})->with([
    'an open comment' => ['<b>x</b><!-- Network A', 'opens a comment'],
    'a comment closed only by half' => ['<!-- a -- >', 'opens a comment'],
    'a comment opened again' => ['<!-- a --><b>x</b><!-- b', 'opens a comment'],
    'an open script' => ['<script src="https://ads.example/x.js">', '<script> that it never closes'],
    'a script with an end tag in a word' => ['<script>x</scripts>', '<script> that it never closes'],
    'an open style' => ['<style>.a { color: red }', '<style> that it never closes'],
    'an open frame' => ['<iframe src="https://ads.example/f">', '<iframe> that it never closes'],
    'an open noscript' => ['<noscript><img src="x">', '<noscript> that it never closes'],
    'an open script in capitals' => ['<SCRIPT>x', '<script> that it never closes'],
]);

test('code that takes in the rest of the page, or closes it, is not', function (string $code, string $problem) {
    expect(CodeCheck::problem($code))->toContain($problem);
})->with([
    'a script hidden by its own comment' => ['<script><!-- <script>x</script>', 'cut off or never closed'],
    'an open div' => ['<div><div>x</div>', '<div> that it never closes'],
    'an open link' => ['<a href="x"><img src="y">', '<a> that it never closes'],
    'an open bold in a closed div' => ['<div><b>x</div>', '<b> that it never closes'],
    'an open div around a paragraph' => ['<div><p>x', '<div> that it never closes'],
    'an open table' => ['<table><tr><td>x</td></tr>', 'It opens a tag that it never closes.'],
    'an open table in a closed div' => ['<div><table><tr><td>x</td></tr></div>', 'never closes'],
    'an open table in a closed center' => ['<center><table><tr><td>x</center>', 'never closes'],
    'an open object in a closed div' => ['<div><object data="x"></div>', 'never closes'],
    'an open list in a closed div' => ['<div><select><option>x</div>', 'never close'],
    'an open div in a closed span' => ['<span><div>x</span>', 'never closes'],
    'a closed div too many' => ['<div>x</div></div>', 'closes a tag that it never opened'],
    'a closed aside' => ['</aside><p>x', 'closes a tag that it never opened'],
    'a tag cut off' => ['<b>x</b><img src="https://ads.example/x.png"', 'cut off or never closed'],
    'a value cut off' => ['<a href=https://ads.example/x', 'cut off or never closed'],
    'a quote cut off' => ['<div class="a>x</div>', 'cut off or never closed'],
    'an end tag cut off' => ['<div>x</div', 'cut off or never closed'],
    'a div closed like an image' => ['<div/>', '<div> that it never closes'],
    'plaintext, closed or not' => ['<plaintext>x</plaintext>', 'cut off or never closed'],
    'an open template' => ['<template><b>x</b>', 'cut off or never closed'],
    'an end tag that is a comment' => ['<a href="x"></</a>', '<a> that it never closes'],
])->skip(! class_exists(Dom\HTMLDocument::class), 'PHP reads pages as browsers do from 8.4.');

test('large or odd code is read quickly', function (string $code) {
    $started = hrtime(true);
    CodeCheck::problem($code);
    expect(hrtime(true) - $started)->toBeLessThan(1_000_000_000)
        ->and(preg_last_error())->toBe(PREG_NO_ERROR);
})->with([
    'many tags' => fn () => str_repeat('<div a="b">', 4500),
    'one long tag' => fn () => '<div '.str_repeat('a ', 24900),
    'one long name' => fn () => '<div '.str_repeat('a', 49900),
    'many = signs' => fn () => '<div '.str_repeat('a=', 24900),
    'many spaces' => fn () => '<div a'.str_repeat(' ', 49900).'"',
    'many open brackets' => fn () => str_repeat('<', 50000),
    'many comments' => fn () => str_repeat('<!--', 12500),
    'many scripts' => fn () => '<script>'.str_repeat('<!--<script ', 4100),
    'long code' => fn () => '<script>'.str_repeat('var a = "<b>";', 3500).'</script>',
]);

test('a long but sound tag is not called cut off', function () {
    expect(CodeCheck::problem('<div data-a="'.str_repeat('x', 49000).'"></div>'))->toBeNull()
        ->and(CodeCheck::problem('<div '.str_repeat('a="1" ', 7000).'></div>'))->toBeNull()
        ->and(CodeCheck::problem('<!--'.str_repeat('x ', 24000).'--><b>x</b>'))->toBeNull()
        ->and(CodeCheck::problem('<script>'.str_repeat('x<', 24000).'</script>'))->toBeNull();
});

test('it knows code that writes into the page', function () {
    expect(CodeCheck::writes('<script>document.write("x")</script>'))->toBeTrue()
        ->and(CodeCheck::writes('<script>document . writeln ("x")</script>'))->toBeTrue()
        ->and(CodeCheck::writes('<script>document.writer = 1; mydocument.body.append("x")</script>'))->toBeFalse();
});
