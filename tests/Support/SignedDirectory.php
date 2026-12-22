<?php

namespace Tests\Support;

use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Trust\TrustedKeys;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/**
 * A fake komaengine.com for tests: a throwaway Ed25519 key pinned in config,
 * package ZIPs built on the fly, and a signed directory index, all served
 * through Http::fake. Nothing leaves the test.
 */
final class SignedDirectory
{
    public const INDEX = 'https://komaengine.com/directory/index.json';

    public const DOWNLOADS = 'https://komaengine.com/downloads/';

    public const UPDATE = 'https://komaengine.com/releases/update.json';

    /** @var array<string, string> url => body */
    public array $served = [];

    private string $secret;

    private string $keyId;

    private int $serial = 0;

    public function __construct(public readonly string $root)
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $this->keyId = TrustedKeys::idFor($public);
        File::ensureDirectoryExists($root);
        config([
            'koma.trust.keys' => [$this->keyId => base64_encode($public)],
            'koma.trust.test_keys' => null,
            'koma.trust.hosts' => ['https://komaengine.com/'],
            'koma.extensions.directory_url' => self::INDEX,
        ]);
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => array_key_exists($request->url(), $this->served)
            ? Http::response($this->served[$request->url()])
            : Http::response('missing', 404));
    }

    /** Build a package ZIP; plugin.json and its entry file are written unless $files sets them. */
    public function zip(string $type, string $slug, string $version = '1.0.0', array $manifest = [], array $files = []): string
    {
        $path = $this->root."/{$slug}-{$version}-".bin2hex(random_bytes(3)).'.zip';
        $manifest += ['name' => ucwords(str_replace('-', ' ', $slug)), 'slug' => $slug, 'version' => $version,
            'description' => "The {$slug} fixture.", 'author' => 'KomaEngine Tests', 'requires' => ['koma' => '0.1.0']];
        if ($type === 'plugin') {
            $manifest += ['class' => 'DirectoryFixturePlugin', 'entry' => 'plugin.php'];
            $files += ['plugin.php' => "<?php\n"];
        }
        $files += ["{$type}.json" => json_encode($manifest)];
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $contents) {
            $zip->addFromString("{$slug}/{$name}", $contents);
        }
        $zip->close();

        return $path;
    }

    /**
     * Serve each package and list it in a freshly signed index.
     *
     * A package may carry a theme preview: 'preview' => bytes served under
     * /downloads/, with 'preview_sha256' to list a different hash and
     * 'preview_name' to serve it under another name.
     *
     * @param  list<array{type: string, slug: string, version: string, zip: string, description?: string, preview?: string, preview_sha256?: string, preview_name?: string}>  $packages
     */
    public function publish(array $packages): void
    {
        $entries = [];
        foreach ($packages as $package) {
            $bytes = File::get($package['zip']);
            $url = self::DOWNLOADS."{$package['slug']}-{$package['version']}.zip";
            $this->served[$url] = $bytes;
            $preview = [];
            if (isset($package['preview'])) {
                $previewUrl = self::DOWNLOADS.($package['preview_name'] ?? "{$package['slug']}-{$package['version']}-preview.png");
                $this->served[$previewUrl] = $package['preview'];
                $preview = ['preview_url' => $previewUrl, 'preview_sha256' => $package['preview_sha256'] ?? hash('sha256', $package['preview'])];
            }
            $entries[] = $preview + [
                'type' => $package['type'], 'slug' => $package['slug'],
                'name' => ucwords(str_replace('-', ' ', $package['slug'])), 'version' => $package['version'],
                'description' => $package['description'] ?? "The {$package['slug']} fixture.", 'author' => 'KomaEngine',
                'requires' => $package['requires'] ?? ['koma' => '0.1.0'], 'zip_url' => $url,
                'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'homepage' => 'https://komaengine.com/',
            ];
        }
        $now = CarbonImmutable::now('UTC');
        $body = json_encode(['schema' => 'koma-directory-v1', 'serial' => ++$this->serial,
            'generated_at' => $now->subHour()->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => $now->addDays(29)->format('Y-m-d\TH:i:s\Z'), 'packages' => $entries]);
        $this->served[self::INDEX] = $body;
        $this->served[self::INDEX.'.sig'] = json_encode(['key_id' => $this->keyId,
            'signature' => base64_encode(sodium_crypto_sign_detached($body, $this->secret))]);
        Cache::forget(ExtensionDirectory::CACHE_KEY);
    }

    /**
     * Serve a signed update.json; $fields override a valid manifest for
     * 9.9.9 from 0.1.0, and $sign = false serves a signature over other bytes.
     *
     * @param  array<string, mixed>  $fields
     */
    public function publishUpdate(array $fields = [], bool $sign = true): void
    {
        $now = CarbonImmutable::now('UTC');
        $document = $fields + ['schema' => 'koma-update-v1', 'serial' => ++$this->serial,
            'generated_at' => $now->subHour()->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => $now->addDays(29)->format('Y-m-d\TH:i:s\Z'),
            'version' => '9.9.9', 'released' => '2026-11-20',
            'zip_url' => self::DOWNLOADS.'komaengine-20261120-120000.zip', 'zip_sha256' => str_repeat('a', 64),
            'zip_bytes' => 12345678, 'min_from' => '0.1.0', 'requires' => ['php' => '8.3.0'],
            'release_url' => 'https://github.com/komaengine/komaengine/releases/tag/v9.9.9'];
        $body = json_encode($document);
        $this->served[self::UPDATE] = $body;
        $this->served[self::UPDATE.'.sig'] = json_encode(['key_id' => $this->keyId,
            'signature' => base64_encode(sodium_crypto_sign_detached($sign ? $body : $body.' ', $this->secret))]);
        config(['koma.updates.manifest_url' => self::UPDATE]);
    }

    /** A real PNG of the given size, made with GD. */
    public static function png(int $width = 320, int $height = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 47, 109, 246));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** Serve $bytes at $url, such as a core release ZIP under /downloads/. */
    public function serve(string $url, string $bytes): void
    {
        $this->served[$url] = $bytes;
    }

    public function offline(): void
    {
        $this->served = [];
        Cache::forget(ExtensionDirectory::CACHE_KEY);
    }
}
