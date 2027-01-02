<?php

use App\Engine\Health\ReadinessChecks;
use App\Engine\Settings\Settings;
use App\Models\User;
use App\Support\TrustedProxies;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

uses(RefreshDatabase::class);

const PROXY = '198.51.100.7';

beforeEach(function () {
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    // What a page of the site knows about the visit.
    Route::middleware('web')->get('/_visit', fn () => response()->json([
        'ip' => request()->ip(), 'secure' => request()->isSecure(), 'url' => url('/x'), 'asset' => asset('a.css'),
    ]));

    $this->trust = fn (?string $value) => config(['trustedproxy' => TrustedProxies::parse($value)]);
    $this->from = fn (string $address, array $headers = []) => $this->withServerVariables(['REMOTE_ADDR' => $address])
        ->withHeaders($headers)->get('http://manga.test/_visit')->assertOk()->json();
});

test('without a named proxy, forwarded headers change nothing', function (?string $value) {
    ($this->trust)($value);

    $visit = ($this->from)(PROXY, [
        'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example',
        'X-Forwarded-Port' => '444', 'X-Forwarded-Prefix' => '/evil', 'Forwarded' => 'for=203.0.113.9;proto=https',
    ]);

    expect($visit)->toBe(['ip' => PROXY, 'secure' => false, 'url' => 'http://manga.test/x', 'asset' => 'http://manga.test/a.css']);
})->with(['not set' => null, 'empty' => '', 'another proxy' => '192.0.2.1,2001:db8::/32', 'only refused entries' => '*, nginx']);

test('a named proxy says who the visitor is and that they came over HTTPS', function (string $value, string $proxy) {
    ($this->trust)($value);

    expect(($this->from)($proxy, ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https']))
        ->toBe(['ip' => '203.0.113.9', 'secure' => true, 'url' => 'https://manga.test/x', 'asset' => 'https://manga.test/a.css']);
})->with([
    'an address' => [PROXY, PROXY],
    'a range' => ['198.51.100.0/24', PROXY],
    'the second of a list' => ['10.0.0.0/8, 198.51.100.7', PROXY],
    'IPv6' => ['2001:db8:1::/48', '2001:db8:1::5'],
    'beside a refused entry' => ['nginx,198.51.100.7', PROXY],
]);

test('an address just outside a named range is not believed', function () {
    ($this->trust)('198.51.100.0/25');

    expect(($this->from)('198.51.100.128', ['X-Forwarded-For' => '203.0.113.9'])['ip'])->toBe('198.51.100.128');
});

test('a visitor cannot make up an address through a named proxy', function () {
    ($this->trust)(PROXY.',10.0.0.0/8');

    // The proxy adds the address it saw after what the visitor sent.
    expect(($this->from)(PROXY, ['X-Forwarded-For' => '192.0.2.66, 203.0.113.9'])['ip'])->toBe('203.0.113.9')
        // Two proxies of one's own on the way.
        ->and(($this->from)(PROXY, ['X-Forwarded-For' => '192.0.2.66, 203.0.113.9, 10.1.2.3'])['ip'])->toBe('203.0.113.9');
});

test('a named proxy cannot change the host name, port, or folder of links', function () {
    ($this->trust)(PROXY);

    $visit = ($this->from)(PROXY, [
        'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example',
        'X-Forwarded-Port' => '444', 'X-Forwarded-Prefix' => '/evil', 'Forwarded' => 'for=192.0.2.66;host=evil.example',
    ]);

    expect($visit['url'])->toBe('https://manga.test/x')->and($visit['ip'])->toBe('203.0.113.9');
});

test('wrong passwords lock out one visitor behind a named proxy, and everyone behind an unnamed one', function (?string $value, string $other) {
    ($this->trust)($value);
    $this->seed(RolePermissionSeeder::class);
    User::factory()->create(['email' => 'reader@koma.test', 'password' => 'correct-horse']);

    // The sign-in form as a browser sends it, so that the middleware runs.
    $signIn = function (string $visitor, string $password): string {
        $this->withServerVariables(['REMOTE_ADDR' => PROXY])->withHeaders(['X-Forwarded-For' => $visitor]);
        preg_match('/wire:snapshot="([^"]*auth\.login[^"]*)"/', $this->get('/login')->assertOk()->getContent(), $form);

        $answer = $this->withHeaders(['X-Livewire' => 'true'])->postJson(app(HandleRequests::class)->getUpdateUri(), ['components' => [[
            'snapshot' => html_entity_decode($form[1], ENT_QUOTES),
            'updates' => ['email' => 'reader@koma.test', 'password' => $password],
            'calls' => [['path' => '', 'method' => 'login', 'params' => []]],
        ]]])->assertOk()->getContent();

        return match (true) {
            str_contains($answer, 'Too many attempts') => 'locked out',
            str_contains($answer, 'do not match our records') => 'wrong password',
            default => auth()->check() ? 'signed in' : 'unknown',
        };
    };

    $tries = array_map(fn (int $try) => $signIn('203.0.113.9', "wrong-{$try}"), range(1, 6));

    expect($tries)->toBe([...array_fill(0, 5, 'wrong password'), 'locked out'])
        ->and($signIn('203.0.113.10', 'correct-horse'))->toBe($other);
})->with(['named' => [PROXY, 'signed in'], 'not named' => [null, 'locked out']]);

test('the limits by address tell two visitors behind a named proxy apart', function () {
    ($this->trust)(PROXY);
    Route::middleware(['web', 'throttle:password-reset'])->post('/_reset', fn () => 'ok');
    config(['koma.account.password_reset_per_minute' => 2]);
    $ask = fn (string $visitor, string $email) => $this->withServerVariables(['REMOTE_ADDR' => PROXY])
        ->withHeaders(['X-Forwarded-For' => $visitor])->post('/_reset', ['email' => $email])->getStatusCode();

    expect([$ask('203.0.113.9', 'a@koma.test'), $ask('203.0.113.9', 'b@koma.test'), $ask('203.0.113.9', 'c@koma.test'), $ask('203.0.113.10', 'd@koma.test')])
        ->toBe([200, 200, 429, 200]);
});

test('entries are read with commas or spaces, and anything but an address or a range is refused', function (?string $value, ?array $proxies, array $refused) {
    expect(TrustedProxies::parse($value))->toBe(['proxies' => $proxies, 'refused' => $refused]);
})->with([
    'nothing' => [null, null, []],
    'only separators' => [' , ', null, []],
    'several' => ["203.0.113.7, 10.0.0.0/8\n2001:db8::1,2001:db8::/32,", ['203.0.113.7', '10.0.0.0/8', '2001:db8::1', '2001:db8::/32'], []],
    'the same twice' => ['10.0.0.1,10.0.0.1', ['10.0.0.1'], []],
    'everyone' => ['*,**,0.0.0.0/0,::/0', [], ['*', '**', '0.0.0.0/0', '::/0']],
    'the names the framework knows' => ['REMOTE_ADDR,PRIVATE_SUBNETS,private_ranges', [], ['REMOTE_ADDR', 'PRIVATE_SUBNETS', 'private_ranges']],
    'not addresses' => ['nginx,10.0.0,300.1.1.1,10.0.0.1:80,[::1]', [], ['nginx', '10.0.0', '300.1.1.1', '10.0.0.1:80', '[::1]']],
    'not ranges' => ['10.0.0.0/33,10.0.0.0/,10.0.0.0/8/8,10.0.0.0/-1,10.0.0.0/x,2001:db8::/129', [], ['10.0.0.0/33', '10.0.0.0/', '10.0.0.0/8/8', '10.0.0.0/-1', '10.0.0.0/x', '2001:db8::/129']],
    'the widest ranges' => ['10.0.0.0/1,2001:db8::/128', ['10.0.0.0/1', '2001:db8::/128'], []],
]);

test('the doctor and System health name what is not used', function () {
    ($this->trust)('10.0.0.0/8,nginx,*');
    $warnings = app(ReadinessChecks::class)->run('bootstrap')['warnings'] ?? [];

    expect(implode("\n", $warnings))->toContain('TRUSTED_PROXIES: "nginx", "*" are not used.');

    ($this->trust)('10.0.0.0/8');
    expect(implode("\n", app(ReadinessChecks::class)->run('bootstrap')['warnings'] ?? []))->not->toContain('TRUSTED_PROXIES');
});

test('System health shows the address KomaEngine sees, and when it is a proxy', function (?string $value, string $sender, array $headers, string $state, array $sees) {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    ($this->trust)($value);

    $page = $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => $sender])->withHeaders($headers)->get(route('admin.health'))->assertOk();

    $page->assertSee('data-testid="health-visitor-address" data-state="'.$state.'"', false)->assertSeeTextInOrder(['KomaEngine sees your address as', ...$sees]);
})->with([
    'reached directly' => [null, '203.0.113.9', [], 'direct', ['203.0.113.9', 'If that is not your own address']],
    'a proxy nobody named' => [null, PROXY, ['X-Forwarded-For' => '203.0.113.9'], 'unnamed', [PROXY, 'Check this', 'name it in']],
    'a named proxy' => [PROXY, PROXY, ['X-Forwarded-For' => '203.0.113.9'], 'named', ['203.0.113.9', 'Your proxy at', PROXY, 'passed it on']],
    'a named proxy that says nothing' => [PROXY, PROXY, [], 'silent', [PROXY, 'Check this', 'X-Forwarded-For']],
    'a web server that put the address in place itself' => [null, '203.0.113.9', ['X-Forwarded-For' => '203.0.113.9'], 'direct', ['203.0.113.9']],
]);
