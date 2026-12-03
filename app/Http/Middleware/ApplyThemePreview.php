<?php

namespace App\Http\Middleware;

use App\Engine\Themes\ThemeManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Themes → Live preview: while an administrator who can manage themes has a
 * preview in their session, the site renders that theme for their requests
 * only. Everyone else, and the stored active theme, are unaffected.
 */
class ApplyThemePreview
{
    public function __construct(private readonly ThemeManager $themes) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->hasSession() ? $request->session()->get(ThemeManager::PREVIEW_SESSION_KEY) : null;

        if (is_string($slug)) {
            if ($request->user()?->can('manage_themes') && $this->themes->preview($slug)) {
                return $next($request);
            }

            $request->session()->forget(ThemeManager::PREVIEW_SESSION_KEY);
        }

        // A process that serves more than one request must not carry a preview
        // from an earlier one.
        $this->themes->stopPreview();

        return $next($request);
    }
}
