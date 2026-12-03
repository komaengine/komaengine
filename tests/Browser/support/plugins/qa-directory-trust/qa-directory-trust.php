<?php

namespace KomaQa\DirectoryTrust;

use App\Engine\Plugins\Contracts\Plugin;

/**
 * Browser QA only, layered onto the QA image and never shipped. The QA stacks
 * run with APP_ENV=production, where KOMA_TRUST_TEST_KEYS is ignored, so this
 * adds the run's throwaway public key (trusted-key.json, written by
 * browser-qa-smoke.sh) to koma.trust.keys the way a release pins its own.
 */
class QaDirectoryTrustPlugin implements Plugin
{
    public function register(): void
    {
        $file = __DIR__.'/trusted-key.json';
        $key = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (is_array($key) && is_string($key['key_id'] ?? null) && is_string($key['public_key'] ?? null)) {
            config(['koma.trust.keys' => (array) config('koma.trust.keys', []) + [$key['key_id'] => $key['public_key']]]);
        }
    }

    public function boot(): void {}
}
