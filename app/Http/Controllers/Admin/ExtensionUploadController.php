<?php

namespace App\Http\Controllers\Admin;

use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

/**
 * Plugins → Upload and Themes → Upload: install a ZIP sent from the
 * administrator's computer. The route says which type it is.
 */
class ExtensionUploadController extends Controller
{
    public function __invoke(Request $request, ExtensionInstaller $installer, string $type = 'plugin'): RedirectResponse
    {
        abort_unless(in_array($type, ['plugin', 'theme'], true), 404);
        Gate::authorize($type === 'plugin' ? 'manage_plugins' : 'manage_themes');

        if (! ExtensionInstaller::allowed()) {
            return back()->with('error', ExtensionInstaller::DISABLED_MESSAGE);
        }

        $maxKb = (int) config('koma.extensions.upload_max_kb', 51200);
        $request->validate([
            'package' => ['required', 'file', 'extensions:zip', 'max:'.$maxKb],
        ], [
            'package.required' => "Choose a {$type} ZIP file.",
            'package.uploaded' => 'The server did not finish receiving the file; check the PHP upload limits.',
            'package.file' => 'The file was not received.',
            'package.extensions' => 'Choose a .zip file.',
            'package.max' => 'The file is larger than '.number_format($maxKb).' KB.',
        ]);

        $file = $request->file('package');

        if (! $file instanceof UploadedFile || ! is_string($file->getRealPath())) {
            return back()->withErrors(['package' => 'The file was not received.']);
        }

        try {
            $package = $installer->installFromUpload($type, $file->getRealPath());
        } catch (ExtensionOperationException $exception) {
            return back()->withErrors(['package' => $exception->getMessage()]);
        }

        return redirect()->route("admin.{$type}s.upload")->with("{$type}_upload", [
            'slug' => $package->slug,
            'name' => (string) ($package->manifest['name'] ?? $package->slug),
            'version' => $package->version,
            'verified' => $package->verified,
            'sha256' => $package->sha256,
        ]);
    }
}
