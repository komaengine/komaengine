# Theme development contract

Koma themes are trusted, server-side extensions. A theme lives in a directory
under `themes/`, ships Blade templates and precompiled static assets, and is
discovered from its `theme.json` manifest. Installing a theme grants its Blade
code the same application access as other local source code, so install themes
only from trusted authors.

## Your first theme

The quickest start is a copy of a built-in theme under a new slug:

```bash
cp -R themes/aozora themes/paper-moon
```

In `themes/paper-moon/theme.json`, change `name` to `Paper Moon` and `slug` to
`paper-moon`, and set your own `author`, `description`, and `accent`. Slugs
must be unique: two themes with the same slug collide, and neither is
loaded. Then edit the views in `views/` and the files in `assets/`, and activate
the theme under **Admin → Themes** (`/admin/themes`). The sections below
describe what each part must provide.

## Manifest

Each theme directory must contain a valid JSON manifest:

```json
{
    "name": "Example",
    "slug": "example",
    "version": "1.0.0",
    "description": "A short operator-facing summary.",
    "author": "Theme Author",
    "accent": "#315fc7",
    "preview": "preview.webp",
    "requires": {
        "koma": "1.0.0",
        "php": "8.3.0"
    }
}
```

`slug` is the stable lowercase kebab-case identifier (for example,
`paper-moon`): 1 to 64 lower-case letters, digits, and hyphens, starting with
a letter or digit. A theme whose slug breaks that rule, whose `theme.json` is
not a JSON object, or whose slug another theme folder also uses is not loaded;
the Themes screen lists it under **Not loaded** with the reason, and the site
falls back to another theme if it was active. `accent` is printed into the
page's styles, so it must be a plain colour: `#rrggbb`, or `oklch(L C H)` with
numbers only, as the built-in themes use; anything else is replaced with the
default `#2f6df6`. `requires.koma` and
`requires.php` are minimum versions and use the existing activation gate.
`preview` is a path relative to the theme root. PNG, JPEG, GIF, WebP, AVIF, and
SVG previews are supported; 1280×800 (16:10) is recommended. Missing, invalid,
unsupported, or out-of-directory preview paths show neutral fallback artwork
in admin. Preview URLs identify one theme slug and never resolve through the
active theme.

## View resolution and templates

Every public controller renders the `theme::` namespace. Koma checks the
active theme first, then Aozora when it is not already active, then
`resources/views/theme`. Duplicate directories are removed. This fallback is a
recovery boundary, not a substitute for testing a published theme.

A complete built-in or distributable theme should own these templates:

| Template | Variables |
|---|---|
| `layout.blade.php` | Shared request, authenticated user, site settings; yields `title`, `description`, and `content` |
| `home.blade.php` | `$featured` (`Series|null`), `$latest` (chapter collection), `$popular` (series collection) |
| `browse.blade.php` | `$series` (paginator), `$genres`, `$q`, `$activeGenre`, `$activeStatus` |
| `series.blade.php` | `$series`, `$chapters`, `$firstChapter`, `$comments` (paginator) |
| `reader.blade.php` | `$series`, `$chapter` with pages, `$prev`, `$next`, `$readerMode`, `$comments`; `$preview` is `true` in the admin's preview and otherwise not set (see below) |
| `pagination.blade.php` | Laravel `$paginator` and `$elements` |
| `partials/series-card.blade.php` | `$series` |

These state templates may be overridden. If omitted, Aozora and then the
minimal application templates provide them:

| Template | Variables / responsibility |
|---|---|
| `mature-gate.blade.php` | No controller variables; must POST to the named confirm/decline routes |
| `chapter-locked.blade.php` | `$series`, `$chapter` (its `pages` relation is empty), `$prev`, `$next`, `$decision` (`ChapterAccessDecision`), `$message` (plain text), `$signInUrl` (`string|null`); rendered with HTTP 403 when a plugin locks a chapter (see below) |
| `partials/comments.blade.php` | `$series`, optional `$chapter`, `$comments`; owns signed-out, composer, validation, pending, empty, deleted, reporting, and pagination states |
| `partials/comment-item.blade.php` | `$comment`, `$series`, `$viewer`; preserves escaped plain-text output and policy-gated actions |
| `account.blade.php` | `$user`, `$sections` (rendered account sections), `$saved` (`'profile'`, `'password'`, or null); plain forms that PUT to the named profile and password routes, with errors from the `profile` and `password` bags (see below) |
| `account-comments.blade.php` | `$user`, `$comments` (paginator of rows); the reader's full comment list |
| `partials/account-comment-list.blade.php` | `$comments` (rows from `App\Community\AccountComments`); the list both account views show, and its empty state |

Use `@extends('theme::layout')`, `@include('theme::…')`, and named routes so
fallback templates keep working after activation. Do not assume a specific
database driver, storage path, hostname, or installation subdirectory.

To mark a page whose image is missing, as the built-in readers do, use
`App\Media\PageAvailability::of($chapter->pages)` and its `has($page)`. It
lists each page folder once. Do not call `Storage::disk('media')->exists()`
for each page: on a bucket that is one request per page.

Link images with `$page->url()`, `$series->coverUrl()`,
`$series->coverThumbnailUrl()`, `Koma::logo()`, and `Koma::siteIcon()`, never
with `route('media.…')` or a path of your own. When the site has a CDN, those
return its address for images anyone may see, and this site's address for the
rest (see `docs/storage.md`).

## The chapter preview

Editors, and the uploader of a draft, can open a chapter in your reader before
it is published. `$preview` is then `true`, `$prev` and `$next` are null, and
`$comments` is empty. Leave out the discussion, and link back to
`route('admin.series.chapters.pages', [$series, $chapter])` in place of the
series page, which the viewer may not be allowed to open:

```blade
@includeUnless($preview ?? false, 'theme::partials.comments', [
    'series' => $series, 'chapter' => $chapter, 'comments' => $comments,
])
```

KomaEngine adds the bar that says it is a preview, so every theme shows it. The
bar is fixed to the bottom of the window and sets `--koma-preview-bar` to its
height. Where your reader fills the window or fixes something to the bottom,
make room with a fallback of zero:

```css
.reader-stage { height: calc(100vh - var(--koma-preview-bar, 0px)); }
```

## Locked chapters and chapter badges

A plugin can lock a chapter for some readers (see
[Restricting chapter access](plugin-development.md#restricting-chapter-access)).
The reader then renders `chapter-locked.blade.php` instead of
`reader.blade.php`, with HTTP 403, and the chapter's pages never reach the
template. Show the series and chapter titles, `$message` (the denying
plugin's own words or core's, plain text to print with `{{ }}`), a **Sign
in** link to `$signInUrl` when it is set (signing in returns to the chapter),
links to `$prev`, `$next`, and the series, and the plugin's panel:

```blade
<x-chapter-locked-panel :decision="$decision" :chapter="$chapter" />
```

The panel renders nothing when no plugin supplies one. Plugin markup in it is
trusted; plain strings are escaped.

Plugins can also label chapters in lists, for example "Members". Ask once per
rendered list, so a plugin can look up every chapter in one query, and print
each chapter's labels with the badge component, which escapes them:

```blade
@php($badges = \App\Support\Koma::chapterBadges($chapters))
@foreach ($chapters as $chapter)
    … {{ $chapter->title }} <x-chapter-badges :labels="$badges[$chapter->id] ?? []" />
@endforeach
```

Style `.chapter-locked-panel`, `.chapter-badges`, and `.chapter-badge` in your
theme's CSS. The built-in themes reuse their age-gate card for the locked page.

## Ad spots

Print each spot where an ad would fit your layout. A spot prints nothing until an
administrator turns advertising on and a plugin fills it, so you need no condition
around it:

| Template | Spots |
|---|---|
| `layout.blade.php` | `<x-community-slot zone="header" />` below the header, `<x-community-slot zone="footer" />` in the footer |
| `home.blade.php` | `<x-community-slot zone="home" />` |
| `browse.blade.php` | `<x-community-slot zone="browse" />` below the results |
| `series.blade.php` | `<x-community-slot zone="series" />` between the chapters and the discussion |
| `reader.blade.php` | The three below |

```blade
{{-- Below the chapter and above the discussion. --}}
<x-community-slot zone="reader-after" :chapter="$chapter" />

{{-- After your reader script. --}}
<script src="@themeAsset('reader.js')" defer></script>
<x-community-slot zone="reader-before" :chapter="$chapter" />
<x-community-slot zone="reader-between" :chapter="$chapter" />
```

Print each reader spot once, outside the loop over the pages. `reader-after` is an
ordinary element. The other two are for vertical reading. They print one
`<template data-after-page="…">` for each spot, holding how many pages come before
it, and your reader script moves them in when vertical reading is first used. That
is why they can come last, where a fault in pasted ad code cannot hide your script:

```js
function placeSpots() {
    var spots = document.querySelectorAll('template[data-after-page]');
    // Now that the page has loaded, document.write() in ad code would replace all of it.
    if (spots.length) document.write = document.writeln = function () {};
    spots.forEach(function (spot) {
        var next = pageEls[spot.dataset.afterPage];
        if (next) next.parentNode.insertBefore(spot.content, next);
        spot.remove();
    });
}
```

Here `pageEls` holds the chapter's page elements. Select those with something of
your own, such as `.page[data-index]`, because ad code can contain any class name.
A script that does not know the templates shows a chapter without these two spots.

A theme has the new spots on every page it takes from Aozora. A page with a template
of its own has them once that template prints them.

Each filled spot is an `<aside>` with the classes `community-slot` and
`community-slot-<zone>`. The spots between the header and footer come with basic
styles, so your theme needs none: they are as wide as what they are in, center what
they hold, cut off a banner that is too wide, and leave room above and below. While
`.reader-stage` has the class `paged`, the spots between pages are hidden, and
`reader-after` is at `z-index: 30`, above the areas that turn pages. Any rule of your
own wins over these, whatever its selector. If your reader uses other names or a
higher `z-index`, add the rules it needs:

```css
.community-slot-home { width: min(100% - 28px, 1200px); }
.my-stage.one-page .community-slot { display: none; }
.community-slot-reader-after { z-index: 60; }
```

The preview of a chapter shows no ads in any theme. See
[Community monetization slots](plugin-development.md#community-monetization-slots)
for what plugins are told about each spot.

## The account page

Signed-in readers and staff have an account page at `route('account')`,
rendered with `account.blade.php` in your layout. Theme layouts do not load
Livewire, so the page is plain forms. From top to bottom it shows:

- **Profile:** `name`, `email`, and `current_password` (needed only for a new
  email), sent with `@method('PUT')` to `route('account.profile.update')`.
  Show errors with `@error('email', 'profile')` and `old()`, and "Profile
  saved." when `$saved === 'profile'`.
- **Password:** `current_password`, `password`, and `password_confirmation`
  to `route('account.password.update')`, errors in the `password` bag, and a
  confirmation when `$saved === 'password'`. A change signs the reader out on
  their other devices; say so beside the form.
- **Sections:** each entry of `$sections` has a `title`, `html` (already
  rendered and safe to print with `{{ }}`), and a `url` for **View all** or
  null. Core's **Your comments** is first; plugins' follow. Print them in
  order and add nothing between them.
- **Sign out** (POST to `route('logout')`) and a line saying to contact the
  site to close the account.

`account-comments.blade.php` shows every comment, twenty to a page, with
`{{ $comments->links('theme::pagination') }}`. Each row has an `excerpt`,
`where` and `url` (both null when the reader may no longer see the series, and
`url` alone null when the thread is gone), `posted_at`, and a `status`
label. Print each with `{{ }}`.

Add an **Account** link to `route('account')` before **Sign out** wherever
your layout shows the signed-in reader's actions, the mobile menu included,
with `aria-current="page"` while `request()->routeIs('account', 'account.*')`.

### Buttons and links

Plugin markup and the account views use two theme-neutral classes. Style
them in your theme's accent:

- `koma-button` for a primary button or a link that acts like one, and
  `koma-button koma-button-quiet` for a secondary one;
- `koma-link` for a link in running text: the accent color, underlined.

Your theme's own `a` reset must not hide them: a `koma-link` must still read
as a link.

## Assets

Put dependency-free, production-ready files in `assets/`. Themes must ship
precompiled CSS and JavaScript; production servers are not expected to run npm.
Use `@themeAsset('theme.css')` or
`Koma::themeAsset('images/example.webp')` to create an active-theme URL.

Ordinary assets are intentionally active-theme-only and do not fall back to
Aozora. Every theme must therefore ship every asset referenced by any of its
views and by the Aozora templates it may inherit. Asset and preview resolvers
canonicalize the final file and reject traversal outside the expected theme
directory.

## Site logo and icon

Administrators can upload a logo and a site icon under **Settings →
Branding**. Show the logo wherever your theme shows its own mark, and fall back
to that mark when none is set. `Koma::logo()` returns `null` without a logo, or
an array with `url`, `alt`, `width`, `height`, and `show_title`:

```blade
@php($logo = \App\Support\Koma::logo())
<a href="{{ route('home') }}" class="brand">
    @if ($logo)
        <img class="brand-logo" src="{{ $logo['url'] }}" alt="{{ $logo['alt'] }}"
             width="{{ $logo['width'] }}" height="{{ $logo['height'] }}">
        @if ($logo['show_title']){{ \App\Support\Koma::siteTitle() }}@endif
    @else
        <span class="your-mark">K</span>
        {{ \App\Support\Koma::siteTitle() }}
    @endif
</a>
```

Use `alt` as given: it holds the site title when the administrator chose
**Logo only**, and is empty when you also print the title, so screen readers do
not hear it twice. Size the image in CSS with a `max-height` and `max-width`
and `width: auto; height: auto`, so it is never stretched. Logos can be up to
512 × 256 pixels, any shape, and may have transparent backgrounds.

Add `<x-site-icon />` inside `<head>`. It prints the icon links when a site
icon is set and nothing otherwise, so browsers keep using `/favicon.ico`.
`Koma::siteIcon()` returns the same data (`url`, `type`, `size`) if you need
it yourself.

## Accessibility and state coverage

- Use semantic headings, landmarks, links, buttons, labels, and form error/status
  regions. Do not make a `div` the only interactive target.
- Keep keyboard focus visible and preserve reader keyboard exclusions while a
  user is typing in a form control.
- Provide useful alternative text for meaningful images and empty alt text for
  decorative covers; never encode required information by color alone.
- Support zoom and reflow without horizontal page chrome overflow at 390px.
- Exercise safe and mature catalogs, empty/search results, private staff
  previews, long titles, all reader modes, comment states, pagination, and
  missing media before release.
- Turn on advertising with a plugin that fills every spot with a wide banner, and
  check each page at 390px and the reader in every mode: the page count, the arrow
  keys, the page-turn areas, and switching between modes.
- Check the account page signed in: both forms with errors and after saving,
  an empty and a paged comment list, a plugin section, and the **Account**
  link on desktop and in the mobile menu. Style `koma-button`,
  `koma-button-quiet`, and `koma-link`.

Administrators can inspect previews and activate compatible themes under
**Admin → Themes** (`/admin/themes`). Activation remains subject to the
manifest compatibility checks and does not modify content or API/admin
rendering.

## Installing and keeping a theme

Like plugins, themes are **bundled**, in `themes/` in the application, or
**installed**, in `storage/app/extensions/themes/<slug>/`, which is part of
`storage/` and so persists on the Docker storage volume and across flat-file
updates. A bundled theme always wins: an installed theme with the same slug is
listed under **Not loaded** as "Shadowed by the bundled copy". Installed
themes' views, assets, and previews follow the same rules as bundled ones, and
each theme card says which kind it is.

A bundled theme is a directory under `themes/` in the application. How it gets
there depends on how KomaEngine is installed:

- **Docker Compose from a source checkout:** the image copies `themes/` when it
  is built. Put the theme in the checkout's `themes/` directory and run
  `docker compose --env-file ../koma.docker.env up -d --build --wait`.
- **The published container image:** build a small image of your own on top of
  it, for example:

  ```dockerfile
  FROM ghcr.io/komaengine/komaengine:1.5.0
  COPY paper-moon /var/www/html/themes/paper-moon
  ```

- **Shared hosting:** upload the directory into `themes/` in the application
  directory. The release package contains only the built-in themes, so copy
  your theme into each new release when you
  [update](install/shared-hosting.md#update-and-rollback).

In the admin, **Themes** has three tabs:

- **Installed** lists every theme with where it came from, Activate,
  **Live preview** for an installed theme (the site renders it for you alone,
  in this browser session, until you end the preview on the Themes screen;
  visitors keep seeing the active theme), **Update to x.y.z** after **Check for
  updates**, Delete for an installed theme that is not active, and the recent
  installs, updates, and deletes. Opening it never contacts komaengine.com.
- **Add new** lists the themes in the signed KomaEngine directory that this
  site's KomaEngine and PHP versions can run, with their preview images. Your
  server fetches each preview, keeps it only if it
  matches the SHA-256 in the signed index and is a PNG, JPEG, or WebP of at
  most 512 KB and 4096 pixels a side (never SVG), and serves it to you from the
  admin, so your browser never loads anything from komaengine.com. A preview
  that fails falls back to plain artwork. Install a theme, then activate it
  from the same card.
- **Upload** installs a theme ZIP from your computer and says whether it is a
  verified directory package.

A theme package follows the same rules as a plugin package, with `theme.json`
at its root; see
[Packages, installs, updates, and deletes](plugin-development.md#packages-installs-updates-and-deletes).
Install, update, list, and delete themes with the same `koma:extension:*`
commands and `theme` as the type. A theme must not be active to be deleted.

Full-site backups include the active theme's files and every installed theme,
so a restore brings them back with the rest of the site; installed themes go
back into `storage/app/extensions/themes/`.
