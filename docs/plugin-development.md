# Plugin development

Koma plugins are trusted, server-side extensions installed by an operator. A
plugin registers filters and actions through `App\Support\Facades\Hook`; it
should keep provider credentials, network delivery, consent, and retention in
the plugin rather than in Koma core. Plugins run with the same access as the
rest of the application, so install them only from authors you trust.

This guide starts with a minimal plugin, then walks through
[Members-only chapters](#walkthrough-members-only-chapters), the plugin that
ships with KomaEngine and uses every extension point: chapter access, the
locked page and badges, an admin page and menu item, settings, a capability,
and its own table. The sections after the walkthrough are the reference for
each one.

## Your first plugin

A plugin is a directory under `plugins/` with a `plugin.json` manifest and one
PHP entry file. This example adds a note to the admin footer and logs each
published chapter.

`plugins/reading-note/plugin.json`:

```json
{
    "name": "Reading Note",
    "slug": "reading-note",
    "version": "1.0.0",
    "description": "Adds a note to the admin footer and logs published chapters.",
    "author": "Your Name",
    "requires": {
        "koma": "1.0.0",
        "php": "8.3.0"
    },
    "class": "Acme\\ReadingNote\\ReadingNotePlugin",
    "entry": "reading-note.php"
}
```

`plugins/reading-note/reading-note.php`:

```php
<?php

namespace Acme\ReadingNote;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\Chapter;
use App\Support\Facades\Hook;
use Illuminate\Support\Facades\Log;

class ReadingNotePlugin implements Plugin
{
    public function register(): void
    {
        Hook::addFilter('admin.footer_text', fn (string $text): string => $text.' · Reading Note');

        Hook::addAction('chapter.published', function (Chapter $chapter): void {
            Log::info('Chapter published', ['series_id' => $chapter->series_id, 'chapter_id' => $chapter->id]);
        });
    }

    public function boot(): void
    {
        // Runs after every enabled plugin has registered.
    }
}
```

`class` and `entry` are required; `slug` defaults to the directory name and
must be unique. `requires.koma` and `requires.php` are minimum versions, and a
plugin that does not meet them is not loaded. Koma loads only the entry file,
so require any other files you need from it.

Since 1.3 Koma checks every manifest before a plugin loads, and lists any
folder it does not load under **Not loaded** on the Plugins screen with the
reason:

- The slug, written or taken from the folder name, must be 1 to 64 lower-case
  letters, digits, and hyphens, starting with a letter or digit (the rule
  site backups already use). `Reading-Note` or `reading_note` is not loaded.
- `entry` must be a file inside the plugin's own folder, after following any
  links. A parent path (`../`), an absolute path, a link that points out of
  the folder, or a missing file stops the plugin from loading.
- Two folders with the same slug both stay out until one is removed. If that
  slug was enabled, the Plugins screen records the reason; a plugin that
  guards access keeps every chapter closed meanwhile rather than opening
  them.
- `plugin.json` must be a JSON object. A plugin that restricts chapters
also sets `"guards_access": true`; see
[Plugins that guard access](#plugins-that-guard-access).

Enable the plugin under **Admin → Plugins** (`/admin/plugins`). `register()`
runs early in every process (web requests, queue workers, the scheduler, and
artisan commands) and should only add hooks, bind services, and declare
things through the plugin's context; `boot()` runs once all enabled plugins
have registered. If either throws, Koma records the error, disables the
plugin, and shows the reason on the Plugins screen. A plugin that guards
access is kept enabled instead, and a `chapter.access` callback that throws
is handled differently too; see
[Restricting chapter access](#restricting-chapter-access).

## Walkthrough: Members-only chapters

`plugins/members-only` ships with KomaEngine, disabled. Once an operator
enables it under **Admin → Plugins**, staff mark chapters under **Series &
Chapters → Members-only**, and a signed-out reader who opens one of those
chapters gets a locked page asking them to sign in instead of the pages. It
uses nothing but the extension points in this guide:

```text
plugins/members-only/
  plugin.json
  members-only.php                       the plugin class, which loads src/
  src/MembersOnlyChapters.php            reads and writes the plugin's table
  src/ChaptersPage.php                   the admin page, a Livewire component
  database/migrations/2026_10_29_000000_create_plugin_members_only_chapters_table.php
  resources/views/chapters-page.blade.php
  resources/views/locked-panel.blade.php
```

### The manifest and entry file

```json
{
    "name": "Members-only chapters",
    "slug": "members-only",
    "version": "1.0.0",
    "requires": { "koma": "1.3.0", "php": "8.3.0" },
    "guards_access": true,
    "class": "Koma\\Plugins\\MembersOnly\\MembersOnlyPlugin",
    "entry": "members-only.php"
}
```

`guards_access` tells Koma that the plugin locks chapters, so if it fails to
start, Koma closes every chapter rather than disabling the plugin and opening
the members-only ones; see
[Plugins that guard access](#plugins-that-guard-access). Koma loads only the
entry file, so `members-only.php` requires the classes in `src/` before it
declares the plugin class.

### Declaring the capability, admin page, and menu item

`register()` gets the plugin's [context](#admin-pages-and-menu-items) and
declares what it adds to the admin:

```php
$context = Koma::plugins()->context('members-only');

$manage = $context->capability('manage', 'Manage members-only chapters', ['Administrator', 'Editor']);
$page = $context->adminPage('chapters', 'chapters', ChaptersPage::class, $manage, 'Members-only chapters');

Hook::addFilter('admin.menu', function (array $menu) use ($page, $manage): array {
    foreach ($menu['primary'] as &$item) {
        if ($item['route'] === 'admin.series.index') {
            $item['children'][] = ['route' => $page, 'label' => 'Members-only', 'can' => $manage];
        }
    }
    unset($item);

    return $menu;
});
```

The [capability](#settings-and-capabilities) `members-only.manage` is granted
to Administrators and Editors the first time the plugin boots, and appears on
**Users & Roles**. The page is served at `/admin/plugins/members-only/chapters`
to those who hold it, and the menu item appears under **Series & Chapters**
for them only.

### The table

The plugin keeps one row per members-only chapter, in a
[table](#database-tables) its migration creates when the plugin is enabled:

```php
Schema::create('plugin_members_only_chapters', function (Blueprint $table) {
    $table->foreignId('chapter_id')->primary()->constrained()->cascadeOnDelete();
    $table->timestamp('created_at')->nullable();
});
```

The name starts with `plugin_members_only_`, deleting a chapter deletes its
row, and disabling the plugin keeps the table, so chapters marked before are
still marked if it is enabled again. Full-site backups include the table.
`MembersOnlyChapters` reads it, and is bound with `app()->scoped()` so each
request looks a chapter up once, however many page images it loads.

### Locking chapters

The [`chapter.access`](#restricting-chapter-access) filter denies signed-out
viewers a members-only chapter, with the operator's message, and lets
everyone else through:

```php
$settings = $context->settings();

Hook::addFilter('chapter.access', function (
    ChapterAccessDecision $decision,
    Chapter $chapter,
    ?User $viewer,
    string $context,
) use ($settings): ChapterAccessDecision {
    if ($viewer === null && app(MembersOnlyChapters::class)->isMembersOnly($chapter)) {
        return $decision->deny(
            ChapterAccessDecision::SIGN_IN_REQUIRED,
            (string) $settings->get('message', MembersOnlyPlugin::DEFAULT_MESSAGE),
        );
    }

    return $decision;
});
```

The same decision covers the reader (`$context` `reader`), every page image
(`media`), and comments (`comment`), so a signed-out reader gets the locked
page, a 404 for each page image, and no comment access. The message is a
[setting](#settings-and-capabilities) that the admin page edits, and the
locked page shows it in place of core's "Sign in to read this chapter."
(see [What the locked page says](#what-the-locked-page-says)). Because the
reason is `sign_in_required`, the page still offers a **Sign in** link that
returns to the chapter. The callback's own `$context` is the access context,
so the plugin's settings are taken before it. Signed-in readers, editors previewing drafts included, are never
denied. Staff tools outside the decision (archive export, full-site backups,
and the command line) still include every page.

### The locked panel and the badge

The [panel and badge filters](#the-locked-panel-and-chapter-badges) add a
link to create an account under the message and a "Members" badge in chapter
lists. The panel is one of the plugin's own views,
`members-only::locked-panel`, and appears only while the site lets readers
register:

```php
Hook::addFilter('reader.locked_panel', function (Htmlable $content, ChapterAccessDecision $decision): Htmlable {
    if ($decision->deniedBy() !== 'members-only' || ! Koma::setting('allow_registration', true)) {
        return $content;
    }

    return new HtmlString(view('members-only::locked-panel', ['registerUrl' => route('register')])->render());
});

Hook::addFilter('chapter.badges', function (array $badges, Collection $chapters): array {
    foreach (app(MembersOnlyChapters::class)->membersOnlyIds($chapters) as $id) {
        $badges[$id][] = 'Members';
    }

    return $badges;
});
```

The panel checks `deniedBy()` so it never speaks for another plugin's denial.
Its link carries `koma-link`, which every built-in theme underlines in its
accent (see [Buttons and links](#buttons-and-links)). Creating an account
from the locked page returns the reader to the chapter, as signing in does.
The badge looks up the whole list in one query.

### The admin page

`ChaptersPage` is an ordinary Livewire component with
`#[Layout('components.layouts.admin')]`. It lists a series' chapters with a
button that marks each one, and a form for the locked page's message. The route
already requires `members-only.manage`, and each action checks it again:

```php
public function toggle(int $chapterId, MembersOnlyChapters $chapters): void
{
    Gate::authorize('members-only.manage');

    $chapter = Chapter::query()->where('series_id', $this->seriesId)->findOrFail($chapterId);
    $chapters->set($chapter, ! $chapters->isMembersOnly($chapter));
}

public function saveMessage(): void
{
    Gate::authorize('members-only.manage');

    $this->validate(['message' => ['required', 'string', 'max:300']]);
    Koma::plugins()->context('members-only')->settings()->set('message', trim($this->message));
}
```

Its view uses only styling classes that core's admin screens already use.
Core's stylesheet is built from core's views, so a class no core view uses
has no style in a plugin view.

### What it leaves out

The plugin needs no public page or webhook, so it declares no
[routes](#public-pages-and-webhooks), and no
[commands](#commands-and-scheduled-tasks). A plugin that sells access, for
example, would add a public checkout page and a webhook for the payment
service in the same `register()`, and a scheduled command that checks its
records against the service's.

### Trying it

1. Enable **Members-only chapters** under **Admin → Plugins**. Enabling it
   creates its table.
2. Open **Series & Chapters → Members-only**, pick a series, and set a
   published chapter to **Members only**.
3. Open that chapter in a private window: the locked page appears, with the
   message, a **Sign in** link, and a link to create an account, and the
   series page shows a **Members** badge on it. Signed in, the chapter reads
   as usual.
4. Disable the plugin and every chapter opens again; enable it and the marks
   are back.

## Hook reference

Filters receive a value and return it, changed or not. Actions are
notifications and return nothing.

| Hook | Type | Arguments |
|---|---|---|
| `admin.footer_text` | Filter | `string $text` |
| `admin.menu` | Filter | `array $menu` with `primary`, `manage`, and `system` item lists (see [Admin pages and menu items](#admin-pages-and-menu-items)) |
| `chapter.access` | Filter | `ChapterAccessDecision $decision`, `Chapter $chapter`, `?User $viewer`, `string $context` (see below) |
| `reader.locked_panel` | Filter | `Htmlable $content`, `ChapterAccessDecision $decision`, `Chapter $chapter`, `?User $viewer` (see below) |
| `chapter.badges` | Filter | `array $badges`, `Collection $chapters`, `?User $viewer`; returns `[chapter_id => ['Label', …]]` (see below) |
| `monetization.slot` | Filter | `Htmlable $content`, `string $slot`, `array $context` (see [Ad spots](#community-monetization-slots)) |
| `monetization.ad_free` | Filter | `bool $adFree`, `?User $viewer`; return `true` to show this reader no ads |
| `archive.gallery_adapters` | Filter | `array $adapters` of `GalleryArchiveAdapter` instances |
| `archive.import.multiple_enabled` | Filter | `bool $enabled`; only a strict `true` enables multi-file intake |
| `archive.import.multiple_max_files` | Filter | `int $maximum` |
| `koma.booted` | Action | none; fired after plugins have booted |
| `series.saved`, `series.deleted` | Action | `Series $series` |
| `chapter.saved`, `chapter.deleted`, `chapter.published`, `chapter.scheduled` | Action | `Chapter $chapter` |
| `chapter.submitted` | Action | `Chapter $chapter`; it is a draft waiting for an editor, not public |
| `chapter.reviewed` | Action | `Chapter $chapter`, `string $decision` (`approved` or `returned`), `User $editor`; an editor who publishes a waiting chapter in the series editor approves it. It runs once the decision is saved, so a callback that throws is reported and undoes nothing |
| `page.saved`, `page.deleted` | Action | `Page $page` |
| `reader.view` | Action | `Chapter $chapter` |
| `analytics.event` | Action | `CommunityAnalyticsEvent $event` (see below) |
| `comment.created` | Action | `Comment $comment` |
| `comment.reported` | Action | `CommentReport $report`, `Comment $comment` |
| `comment.moderated` | Action | `Comment $comment`, `string $action`, `User $moderator` |
| `archive.import.finished` | Action | `SeriesArchiveImport $import` |
| `watermark.finished` | Action | `string $action` (`apply` or `remove`), `int $changed`, `int $skipped` pages. It runs once, after the watermark was added to or removed from the pages already on the site; `page.saved` does not run for each of them |
| `user.registered` | Action | `User $user` |

Views can fire hooks too: `@action('hook.name', ...)` runs an action and
`@filter('hook.name', $value)` prints a filtered value. **Admin → Plugins →
Hooks** lists every hook with what triggers it, and says which enabled
plugins (or KomaEngine itself) have added callbacks to it on that site.

## Admin pages and menu items

Beyond hooks, a plugin registers things with Koma through its context, which
it gets in `register()` by its own slug:

```php
use Acme\ReadingNote\OverviewPage;
use App\Support\Koma;

$context = Koma::plugins()->context('reading-note');

$context->adminPage('overview', 'overview', OverviewPage::class, 'edit_series', 'Reading Note');
$context->livewire('stats-card', StatsCard::class); // <livewire:reading-note.stats-card />
```

- **Views.** Templates in the plugin's `resources/views` folder are available
  as `reading-note::name`, with no registration.
- **Admin pages.** `adminPage($name, $path, $component, $capability, $title)`
  serves a full-page Livewire component at `/admin/plugins/<slug>/<path>`,
  named `admin.plugin.<slug>.<name>`, with `$title` as the page heading. The
  path is lowercase words joined by hyphens, with `/` between segments and
  `{parameter}` segments that reach the component's `mount()`. Give the
  component `#[Layout('components.layouts.admin')]`, as core admin pages have.
  Only signed-in staff who hold `$capability` can open the page, and Livewire
  checks the capability again on every update from it. When the plugin is
  disabled the page returns 404, even from a cached route file. Actions that
  need a further capability should still call `Gate::authorize()`.
- **Livewire components.** `livewire($name, $class)` registers a component as
  `<slug>.<name>`. Admin page components are registered the same way.
- **Menu items.** The `admin.menu` filter receives the sidebar as
  `['primary' => […], 'manage' => […], 'system' => […]]`. A plugin may append
  a top-level item, which is shown at the end of System, and append children
  to an existing core item. Each item must link to one of the plugin's admin
  pages and name the capability that shows it. Anything else is ignored, and
  core items always keep their place, label, and contents:

  ```php
  Hook::addFilter('admin.menu', function (array $menu): array {
      $menu['system'][] = [
          'route' => 'admin.plugin.reading-note.overview',
          'label' => 'Reading Note',
          'can' => 'edit_series',
          'icon' => '<circle cx="12" cy="12" r="9"/>', // optional
      ];

      foreach ($menu['primary'] as &$item) {
          if ($item['route'] === 'admin.series.index') {
              $item['children'][] = ['route' => 'admin.plugin.reading-note.overview', 'label' => 'Reading notes', 'can' => 'edit_series'];
          }
      }

      return $menu;
  });
  ```

  A top-level item may also have `children`, and from KomaEngine 1.5 so may an
  item under a core one: its links pop out beside it, or are listed below it on
  a narrow screen and while one of them is open. They go no deeper than that,
  and someone who may not see such an item does not see its links either.
  `icon` is the inside of a 24×24 stroked SVG, printed unescaped, as core's
  icons are; plugins are trusted code, so never build it from user input.
  Without one, a top-level item shows the Plugins plug.

  Opening a page marks its item current, and the items above it. For a page the
  menu does not list, such as an editor, name the page in the `match` of the
  item it belongs to: `'match' => 'admin.plugin.reading-note.edit'`, or a list
  of them. This works from 1.5, for pages of the same plugin.

  KomaEngine 1.4 and earlier ignore the `children` of an item under a core one.
  A plugin that also runs there adds a top-level item instead when
  `version_compare(config('koma.version'), '1.5.0-dev', '<')`; `-dev` lets a
  release candidate of 1.5.0 count as 1.5.0.

## Settings and capabilities

The context also gives a plugin its own settings and capabilities:

```php
$settings = $context->settings();
$settings->set('daily_limit', 20);
$settings->get('daily_limit', 10);
$settings->setSecret('api_key', $key);  // encrypted with the application key
$settings->secretHint('api_key');       // "••••abcd": show this, never the key

$manage = $context->capability('manage', 'Manage reading notes', ['Administrator', 'Editor']);
// "reading-note.manage", for adminPage(), menu items, and Gate::authorize()
```

- **Settings** are stored in core's settings table as
  `plugin.<slug>.<key>`. The accessor adds that prefix itself, so it cannot
  read or write any other key. Keys are lowercase letters, digits, and
  underscores, optionally joined by dots or hyphens. Disabling the plugin
  keeps its settings. Secrets are encrypted with `APP_KEY`, so a backup
  restored onto a different `APP_KEY` needs them entered again.
  `setSecret($key, null)` clears one. Core's own Settings screen stays as it
  is; give the plugin its own settings page with `adminPage()`.
  `$context->settings()` returns an `App\Engine\Plugins\PluginSettings`.
- **Capabilities** are named `<slug>.<name>` and labelled for the
  capability matrix on **Users & Roles**. The first time the plugin boots
  with a capability declared, after it is enabled or after an update adds
  one, Koma creates it and grants it to the default roles (Administrator
  when none are given; unknown role names are skipped). It does that once
  and records it, so a grant an operator later removes is never given back.
  Administrators pass every check whatever the grants. Changing grants is up
  to the operator; Koma has no role editor yet.
- **Core's own permissions and settings.** Where one of core's permissions fits,
  use it instead of declaring your own: `configure_monetization` is for a page
  about ads or money, and `manage_settings` for what only administrators
  should change. `$user->can('access-admin')` says whether somebody can open the
  admin at all. Read a core setting with `Koma::setting('community_ads_enabled', false)`,
  and link to its tab with `route('admin.settings', ['tab' => 'monetization'])`.
  `Koma::formatDate($date)` prints a date in the site's format and time zone, and
  `config('koma.docs_url')` is where KomaEngine's guides are.

## Database tables

A plugin that keeps more than a few settings creates its own tables with
migrations in its `database/migrations` folder.

`plugins/reading-note/database/migrations/2026_11_02_000000_create_plugin_reading_note_notes_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_reading_note_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained()->cascadeOnDelete();
            $table->text('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_reading_note_notes');
    }
};
```

- **When they run.** Enabling the plugin on the Plugins screen runs its
  pending migrations, and only its own, before switching it on. If one fails,
  the plugin stays disabled and the Plugins screen shows the error. While the
  plugin is enabled, the one `php artisan migrate --force` of a KomaEngine
  update (the `migrate` service in Docker) runs its migrations with core's, so
  a new plugin version that adds a migration is migrated with the update. A
  plugin updated on its own needs that command, or disable and enable it.
  Until then `koma:doctor` and **System → Health** report a pending database
  update, and the Plugins screen shows it on the plugin.
- **Names.** Start every table name with `plugin_` and the slug, hyphens
  turned into underscores (`plugin_reading_note_`). Migration file names share
  one list with core and every other plugin, so put the table name in the file
  name, as above, and use an anonymous class. Koma refuses to enable a plugin
  whose migration has the same name as one in core or another installed
  plugin.
- **MySQL and MariaDB.** Leave tables on the default InnoDB engine. A
  full-site backup takes one consistent snapshot of the database and refuses
  to run while any table uses another engine; the error names the table.
- **One change per migration.** A migration that stops partway keeps what it
  had already changed, on every database Koma supports. Migrations that
  finished before a failing one stay recorded, and the next attempt starts at
  the one that failed, so keep each migration small enough to run again once
  it is fixed.
- **Nothing is dropped.** Disabling a plugin keeps its tables and rows, and
  Koma never runs `down()`. An update is undone by restoring the pre-update
  backup, not by rolling migrations back.
- **Not in `register()` or `boot()`.** Both also run in the `migrate`
  process, before the plugin's migrations, so do not query the plugin's own
  tables there. Query them when a hook, page, or job runs.

Keep plugin data in the database (your tables, or `settings()`) and plugin
files on the `local` disk (`storage/app/private`) or the `media` disk, in a
`plugins/<slug>/` folder. Never write into the plugin's own folder: an update
replaces it, and a backup copies it as code, not data.

Use the `media` disk only through its API (`put`, `get`, `readStream`,
`writeStream`, `exists`, `delete`, `files`), never `path()` or PHP file
functions on a path under `storage/app/media`. From 1.4 the media disk may be
a bucket, which has no local path.

From 1.5 a page's `image_path` may name a copy that carries the site's
[watermark](watermark.md). `$page->originalPath()` names the file without it.
Readers must never get that one, so do not link or serve it.

Before you add or delete a file on the `media` disk, ask whether media may
change. While an operator moves media to new storage it may not, and a file
written then would be left behind:

```php
use App\Media\Migration\MediaWriteFreeze;
use App\Media\Migration\MediaWritesFrozen;

try {
    app(MediaWriteFreeze::class)->assertWritable();
} catch (MediaWritesFrozen $exception) {
    // Show $exception->getMessage(). It says to try again later.
}
```

For an uploaded image, `app(App\Media\ImageProcessor::class)->processLogo($file, $maxWidth, $maxHeight)`
takes a JPEG, PNG, or WebP, makes it fit, leaves out what else the file
carried, and returns its `bytes`, `extension`, `mimeType`, `width`, and
`height`. It throws an `App\Media\ImageProcessingException`, with a message for
the person who chose the file, when it is not such an image or it moves.

To send a file from the `media` disk on a route of your own, wherever that disk
is, return `app(App\Media\MediaDelivery::class)->immutableFile($path, $contentType)`.
Browsers and shared caches may then keep it for a year, so use it only for files
that everybody may see and whose names change with their contents. Add
`->withoutMiddleware('web')` to the route, so that no visitor's cookie is cached
with the file.

## Public pages and webhooks

A plugin declares its own public routes and webhooks through its context.
Koma adds them when the route files load, after every core route. Never call
`Route::` from `register()` or `boot()` yourself.

```php
use Acme\ReadingNote\NoteController;
use Acme\ReadingNote\WebhookController;
use Illuminate\Routing\Router;

$context->routes(function (Router $router): void {
    $router->get('notes', [NoteController::class, 'index'])->name('index');
    $router->post('notes', [NoteController::class, 'store'])->name('store');
});

$context->webhooks(function (Router $router): void {
    $router->post('delivery', WebhookController::class)->name('delivery');
});
```

- **Public routes** are served at `/plugins/<slug>/…` and named
  `plugin.<slug>.<name>` (`route('plugin.reading-note.index')`). They are in
  the web group, as core's pages are: sessions, sign-in, the installed-site
  check, and a CSRF token required on every POST, PUT, PATCH, and DELETE, so
  forms include `@csrf`.
- **Webhooks** are served at `/webhooks/<slug>/…` and named
  `webhook.<slug>.<name>`, for another service to call. They load outside
  the web group, so they carry no session, no cookies, and no CSRF check.
  Each address may make 120 webhook requests a minute across all plugins
  (`koma.plugins.webhook_rate_limit_per_minute`); more get HTTP 429. Route
  parameters are plain strings, with no model binding.
- **Disabled plugins.** A plugin's routes exist only while it is enabled and
  answer 404 once it is disabled, even from a cached route file. Enabling or
  disabling a plugin deletes a cached route file, as saving new permalinks
  does; run `php artisan route:cache` again if you cache routes.
- **Failures.** A route callback that throws disables the plugin, unless it
  [guards access](#plugins-that-guard-access), and shows the error on the
  Plugins screen; core's routes load as usual.
- **Names.** Name every route: the name you give is added to the prefix,
  and routes without one share the bare prefix. `plugins` and `webhooks`
  cannot be the series permalink base.
- **Reader checks.** Public routes skip the checks core's series and reader
  pages make: a private series' 404 and the mature-content gate. A plugin
  page that shows a series or its chapters adds them itself, in that order,
  with a route parameter named `series` bound by slug:

  ```php
  use App\Http\Middleware\EnsureMatureContentAccess;
  use App\Http\Middleware\EnsureSeriesIsVisible;

  $router->get('series/{series:slug}/notes', [NoteController::class, 'series'])
      ->middleware([EnsureSeriesIsVisible::class, EnsureMatureContentAccess::class])
      ->name('series');
  ```

  A page about one chapter also asks
  [`ChapterAccess`](#restricting-chapter-access) before it shows anything
  from the chapter.

Anyone can call a webhook URL, so a webhook must prove that a request came
from the service before acting on it. Most services sign the raw request
body with a secret you share with them. Check the signature against the raw
body, compare with `hash_equals()`, and keep the secret in the plugin's
settings with `setSecret()`:

```php
namespace Acme\ReadingNote;

use App\Support\Koma;
use Illuminate\Http\Request;

class WebhookController
{
    public function __invoke(Request $request)
    {
        $secret = Koma::plugins()->context('reading-note')->settings()->getSecret('webhook_secret');
        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if ($secret === '' || ! hash_equals($expected, (string) $request->header('X-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        // Act on $request->json(), once per event: services retry and may
        // deliver the same event twice, so record each event's ID.

        return response()->noContent();
    }
}
```

Follow the service's own scheme where it differs: many also sign a timestamp
and expect old requests to be refused.

## Reader account sections

Every signed-in reader and staff member has an account page at `/account`
(named `account`), in the theme layout: their profile and password, then one
section after another, then **Sign out**. Core's **Your comments** comes
first; each plugin's sections follow, in the order plugins boot. Add one from
`register()` or `boot()`:

```php
use App\Models\User;

$context->accountSection('notes', 'Reading notes', function (User $reader) {
    $notes = Note::where('user_id', $reader->id)->latest()->limit(5)->get();

    return $notes->isEmpty() ? null : view('reading-note::account-notes', ['notes' => $notes]);
}, route: 'index');
```

- **Arguments.** A name (lowercase words joined by hyphens, unique in the
  plugin), the section's heading, the render callback, and optionally one of
  the plugin's [public routes](#public-pages-and-webhooks) without
  parameters, by its own name (`index`) or in full
  (`plugin.reading-note.index`). The route shows as **View all** while it
  exists; a route that does not exist simply shows no link.
- **The callback** receives only the signed-in `User`. Query only that
  reader's rows: the page shows the result to that reader and no one else.
  Return a `View`, an `Htmlable`, a plain string (escaped), or `null` to leave
  the section out for this reader.
- **Keep it short:** a handful of recent rows and a **View all** link to a
  full page, as Your comments does. Every section runs on every visit to the
  page.
- **A full page** of the plugin's own is an ordinary public route. Protect it
  with `auth` and read the reader from `$request->user()`, never from a
  route parameter:

  ```php
  $context->routes(function (Router $router): void {
      $router->get('notes', [NoteController::class, 'index'])->middleware('auth')->name('index');
  });
  ```

  Render it with `@extends('theme::layout')` so it sits in the reader's
  theme.
- **Disabled plugins.** A section appears only while its plugin is enabled.
- **Failures.** A callback that throws, or returns anything else, is
  reported and shown on the Plugins screen as "Failed during account"; the
  section is left out and the rest of the page still renders.

### Buttons and links

Every built-in theme sets `a { color: inherit; text-decoration: none; }`, so
a plain link in plugin markup reads as text. Use the theme-neutral classes,
which every built-in theme styles in its own accent:

- `koma-button` for a button or a link that acts like one, and
  `koma-button koma-button-quiet` for a secondary one;
- `koma-link` for a link inside text (accent color, underlined).

```blade
<form method="POST" action="{{ route('plugin.reading-note.store') }}">
    @csrf
    <button class="koma-button" type="submit">Save note</button>
    <a class="koma-button koma-button-quiet" href="{{ route('plugin.reading-note.index') }}">Cancel</a>
</form>
<p>See <a class="koma-link" href="{{ route('account') }}">your account</a>.</p>
```

A third-party theme may not style them; add your own fallback only if you
must, and never style core's own markup.

## Commands and scheduled tasks

A plugin can add artisan commands and run them from Koma's scheduler, for
example to repair data every hour. Declare both through the context:

```php
use Acme\ReadingNote\TidyCommand;

$context->commands([TidyCommand::class]);
$context->schedule('tidy', 'hourly');
```

`TidyCommand` is an ordinary Laravel command named for the plugin:

```php
namespace Acme\ReadingNote;

use Illuminate\Console\Command;

class TidyCommand extends Command
{
    protected $signature = 'reading-note:tidy {--days=7 : How far back to look}';

    protected $description = 'Tidy up old reading notes';

    public function handle(): int
    {
        $this->info('Tidied.');

        return self::SUCCESS;
    }
}
```

- **Names.** Every command extends `Illuminate\Console\Command` and is named
  `<slug>:<name>` in lowercase words, with no aliases, so it can never
  replace a core command or another plugin's. A plugin whose slug is one of
  core's command namespaces (`cache`, `koma`, `migrate`, `queue`, and the
  others in `PluginConsole::RESERVED_NAMESPACES`) cannot add commands. A
  declaration that breaks these rules throws, which disables the plugin as a
  failing `register()` does.
- **Enabled only.** Commands exist while the plugin is enabled. Disabled, it
  has no commands, and `php artisan reading-note:tidy` is an unknown command.
- **Schedules.** `schedule()` runs one of the plugin's own commands, declared
  with `commands()` first; the slug may be left out. The frequency is one of
  `everyMinute`, `everyFiveMinutes`, `everyTenMinutes`,
  `everyFifteenMinutes`, `everyThirtyMinutes`, `hourly`, `daily`, or
  `weekly`. The task runs in the background with its default options, so a
  slow task never delays core's own, and never overlaps itself: a run that
  never finished blocks the next for up to an hour. The scheduler discards
  command output, so log what an operator needs to see. Scheduled tasks need
  the scheduler running, as core's do; `php artisan schedule:list` shows
  them.
- **Failures.** A command that throws while it is built when Artisan starts
  is reported and shown on the Plugins screen ("Failed during commands"),
  and every other command still works. A command that throws while it runs
  fails on its own, like any artisan command.
- **Example.** The bundled Hello Koma plugin adds `hello-koma:greet`, which
  prints a hello and writes it to the log, and runs it once a day.

## Restricting chapter access

One service, `App\Publishing\ChapterAccess`, decides whether a viewer may open
a chapter in the reader, load any of its page images, or post, edit, delete, or
report a comment on it. A plugin can make that decision stricter through the
`chapter.access` filter. It can never make it looser.

```php
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;

Hook::addFilter('chapter.access', function (
    ChapterAccessDecision $decision,
    Chapter $chapter,
    ?User $viewer,
    string $context,
): ChapterAccessDecision {
    // isMembersOnly() stands for your plugin's own lookup.
    if ($viewer === null && $this->isMembersOnly($chapter)) {
        return $decision->deny('sign_in_required');
    }

    return $decision;
});
```

- **Order.** Series visibility and the mature-content gate run first, as
  route middleware. Then core denies a chapter that is not published. Only
  when core allows does Koma call `chapter.access` callbacks, one at a time in
  priority order. A callback is never asked about a chapter core already
  hides.
- **Return value.** Return the decision you received, or
  `$decision->deny('reason_code')`, optionally with a message for the locked
  page (below). A reason code is 1–64 lowercase letters, digits, or
  underscores, starting with a letter. The first denial stops the chain, so a
  later callback cannot reopen or reword it. Koma records which plugin denied
  (`$decision->deniedBy()`).
- **`$context`** is `reader` (opening the chapter), `media` (loading one page
  image), or `comment` (posting, editing, deleting, or reporting a comment).
  The callback runs once per page image, so keep it fast, and cache any
  lookups per request.
- **`$viewer`** is the signed-in user or `null`. The decision is made per
  request and per viewer; nothing is shared between viewers.
- **What a reader sees.** When a plugin denies, the reader shows the theme's
  locked page with HTTP 403 and `X-Robots-Tag: noindex`: the series and
  chapter titles, a message ([yours, or core's](#what-the-locked-page-says)),
  links to the neighbouring chapters, and your panel (below), but no page
  URLs. No view is counted: `reader.view` and `analytics.event` do not fire.
  Every page image of the chapter returns 404 with no image data. Comment
  requests return 404. A chapter core hides keeps its usual 404.
- **Editors.** Unpublished pages stay visible through the media route to
  anyone who can edit series, so the admin page manager can preview drafts.
  Those requests also reach your callback with `$context` `media`, once for the
  chapter preview and once per image. If your plugin denies editors, they lose
  those previews, so let them through.
- **A draft's uploader.** Whoever uploaded a chapter sees its pages in the admin
  while it is an unpublished, unscheduled draft and they may still upload
  chapters. Your callback is not asked, so a price or a members-only rule set
  before publication does not hide a chapter from the person working on it.
  Once it is scheduled or published, they are a viewer like any other. A guard
  that failed to start closes these pages too.
- **Failures.** A callback that throws, or returns anything other than a
  `ChapterAccessDecision`, denies. The chapter stays locked rather than
  opening. Koma reports the exception and shows it on the Plugins screen as
  "Failed during chapter access", and the plugin stays enabled.
- **Outside this decision.** Archive export, full-site backups, and the
  command line are staff and operator tools, and they include every page.
  The bulk upload API returns page URLs, and loading those images goes
  through the decision above.

### What the locked page says

Word the locked page for your own denials by passing a message to `deny()`:

```php
return $decision->deny('sign_in_required', 'Members read this chapter free. Sign in to read it.');
```

- **The message** is plain text of 1–300 characters, trimmed. The locked page
  shows it in place of core's line, and themes escape it. Only the plugin
  that denied words the page, since the first denial stops the chain. A
  message that is empty or longer than 300 characters throws, so the chapter
  stays locked as a [failure](#restricting-chapter-access).
- **Without a message,** a signed-out reader denied with `sign_in_required`
  (`ChapterAccessDecision::SIGN_IN_REQUIRED`) sees "Sign in to read this
  chapter.", and every other reason shows "This chapter is not available to
  you."
- **The reason still decides the Sign in link.** With `sign_in_required`, a
  signed-out reader gets a **Sign in** link that returns to the chapter,
  whatever the message says.
- **`plugin_error`** always shows core's "This chapter cannot be opened right
  now. Please try again later."
- Only the reader's locked page shows the message. Page images and comment
  requests return 404 as before. Put anything more than a sentence, such as
  a price and a button, in the [panel](#the-locked-panel-and-chapter-badges).

### Plugins that guard access

A plugin that fails while it starts is disabled: its `register()` or
`boot()` throws, one of its route callbacks throws, or the site stops
meeting its `requires`. For a plugin that restricts chapters, that would
open every chapter it locks. Declare that your plugin guards access in
`plugin.json`, with JSON `true`:

```json
"guards_access": true
```

- **While it fails to start,** Koma keeps the plugin enabled and denies every
  chapter core allows with `plugin_error`, before any `chapter.access`
  callback runs. Readers get the locked page with "This chapter cannot be
  opened right now. Please try again later.", every page image returns 404,
  and comment requests return 404. Core's own 404s are unchanged. The
  Plugins screen marks the plugin "Guards access" and shows "Failed during
  register: every chapter is closed" (or the stage that failed) with the
  error. Each start that throws is reported, so the log gains an entry on
  every request until the plugin is fixed or disabled. Whatever the plugin
  added before it threw, such as routes declared earlier in `register()`,
  stays in place.
- **After a fix,** the next request that starts the plugin cleanly serves
  chapters by its rules again, with nothing to do on the Plugins screen. The
  failure stays listed there until staff clear it.
- **Disabling it** on the Plugins screen opens the chapters it restricted to
  everyone, as for any disabled plugin. Removing its folder does not: Koma
  records that an enabled plugin guards access, so a process that cannot
  find its manifest keeps it enabled and closes every chapter too. The
  Plugins screen then lists it under "Not loaded", with a Disable button.
- **Each process decides for itself.** A failure in a queue worker or an
  artisan command closes nothing in web requests that start the plugin
  cleanly.

The cost is a reading outage across the whole site, not only the plugin's
chapters: Koma cannot tell which chapters a plugin that failed to start
would have locked.

### The locked panel and chapter badges

The locked page calls `reader.locked_panel` once. Return an `Htmlable` for
trusted markup, such as a price and a button. A plain string is escaped and
shown as text. Return the empty value you received to show nothing:

```php
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

Hook::addFilter('reader.locked_panel', function (Htmlable $content, ChapterAccessDecision $decision): Htmlable {
    if ($decision->deniedBy() !== 'members-only') {
        return $content;
    }

    return new HtmlString('<p>Members read every chapter free.</p>');
});
```

Chapter lists in every built-in theme call `chapter.badges` once per list
with all its chapters, so look them up in one query. Return plain-text labels
keyed by chapter ID; themes escape them, show at most three per chapter, and
ignore chapters that are not in the list:

```php
use Illuminate\Support\Collection;

Hook::addFilter('chapter.badges', function (array $badges, Collection $chapters, ?User $viewer): array {
    foreach ($this->membersOnlyIds($chapters) as $id) {
        $badges[$id][] = 'Members';
    }

    return $badges;
});
```

A panel or badge callback that throws is reported, and the page renders
without it. The chapter stays locked or open exactly as `chapter.access`
decided.

## Community monetization slots

When an administrator turns on **Enable Community advertising** under Settings →
Monetization, the built-in themes ask plugins to fill these spots:

| Slot | Where it is |
|---|---|
| `header`, `footer` | Below the header and in the footer of every page with the site's layout. The reader has neither. |
| `home` | The home page: after the latest updates, or below the featured series in Tankōbon |
| `browse` | Below the results and above the page links. A search that finds nothing has none. |
| `series` | A series page, between the chapters and the discussion |
| `reader-before` | Above the first page of a chapter, in vertical reading only |
| `reader-between` | Between two pages, in vertical reading only. The filter is called after every page but the last. |
| `reader-after` | Below the chapter and above its discussion, in every reading mode |

The preview of a chapter has no ads, and neither does a chapter without pages. A
locked chapter's page has only the header and footer.

The core calls this filter once for each spot:

```php
use App\Support\Facades\Hook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

Hook::addFilter('monetization.slot', function (Htmlable $content, string $slot, array $context): Htmlable {
    if ($slot !== 'footer' || $context['route_name'] !== 'home') {
        return $content;
    }

    return new HtmlString('<p>Community sponsor</p>');
});
```

The filter receives what other plugins have put in the spot so far, which is an
empty `HtmlString` for the first one, the slot name, and a context that says nothing
about the visitor:

| Key | Value |
|---|---|
| `route_name` | The route's name, or null |
| `page` | `home`, `browse`, `series`, `reader`, `locked`, or `other`. Every page without a value of its own is `other`, a plugin's pages included. |
| `mature` | Whether the page may show mature work. On a series, its chapters, and their locked pages it is the series' own rating. On the home and browse pages it is true when the site has a published mature series and the visitor may see it in the lists. On every other page it is true when the site has any mature series at all, because such a page can name one: the account page lists every series its reader has commented on. |
| `series_id` | On a series page, in the reader, and on a locked page |
| `chapter_id` | In the reader's own spots |
| `after_page` | In the reader's own spots: how many pages come before this one. `0` for `reader-before`, `1` after the first page, and `page_count` for `reader-after`. |
| `page_count` | In the reader's own spots: how many pages the chapter has |

An ad after every third page, for example:

```php
Hook::addFilter('monetization.slot', function (Htmlable $content, string $slot, array $context): Htmlable {
    if ($slot !== 'reader-between' || $context['after_page'] % 3 !== 0) {
        return $content;
    }

    return new HtmlString('<p>Community sponsor</p>');
});
```

A long chapter calls the filter hundreds of times, so look up what you need once
and keep it.

Core emits an `Htmlable` return as trusted markup and renders it once; ordinary
strings are escaped and displayed as text. What you return replaces `$content`, so
put it in your own markup to keep another plugin's ad beside yours. Return
`$content` itself, or nothing, to leave the spot as it is. Empty content leaves no
markup. While advertising is off, the filter is not called.

If your callback throws, or the view it returns does, the error is logged, you add
nothing to that spot, and the page and other plugins' ads are unaffected. In the
reader you are then not asked again for the rest of that chapter's `reader-between`
spots. A view of yours may use `@push`, but its sections are its own: it cannot
change the page's. Core cannot undo everything, though. End every database
transaction and output buffer that you start, never one that you did not, and set a
short time limit on anything you fetch.

`reader-before` and `reader-between` wait in a `<template>` element, and the reader
script puts them on the page the first time vertical reading is used. Until then
their images do not load and their scripts do not run, so somebody who reads page by
page never loads an ad they cannot see. A script placed this way runs after the page
has loaded: `document.write()` does nothing there, and an external script runs as if
it were marked `async`. Use ad code made for that, which most networks call
asynchronous.

Between the header and footer, anything wider than its spot is cut off so that the
page does not scroll sideways on a phone. Prefer ad code that adapts to its width.

### Readers without ads

Any plugin can declare a reader ad-free, for example a subscriber:

```php
use App\Models\User;

Hook::addFilter('monetization.ad_free', function (bool $adFree, ?User $viewer): bool {
    return $viewer !== null && my_plugin_is_subscriber($viewer);
});
```

One `true` from any plugin is enough, and no other plugin can take it back:
`$adFree` is always `false` when you are asked. The filter is called at most once per
page view, before the first spot is filled. On `true`, no spot is filled and
`monetization.slot` is not called. If a callback throws, the error is logged and the
reader sees no ads on that page. `$viewer` is null for a visitor who is not signed
in.

Core stores no ad HTML, provider identifiers, credentials, or analytics data.
Plugins must deliberately own any remote scripts, iframes, pixels, cookies,
privacy obligations, and third-party terms they introduce.

## Community analytics events

Core publishes an `analytics.event` action after an authorized public
series-detail or reader view. It does not store, send, queue, or display
analytics data:

```php
use App\Engine\Analytics\CommunityAnalyticsEvent;
use App\Support\Facades\Hook;

Hook::addAction('analytics.event', function (CommunityAnalyticsEvent $event): void {
    if ($event->name === 'reader.view') {
        // A plugin may deliberately collect this event.
    }
});
```

The immutable event contains only `name` (`series.view` or `reader.view`), a
UTC `occurredAt` timestamp, `seriesId`, optional `chapterId`, and an
`authenticated` boolean. It never contains an IP address, user agent, URL,
query parameters, user ID, email address, or chapter-page data. Plugins own
any collection, retention, consent, and provider delivery they add.

## Installing and keeping a plugin

Plugins live in one of two places:

- **Bundled**, in `plugins/` in the application. These come with the release
  or your own image and change only when the application does.
- **Installed**, in `storage/app/extensions/plugins/<slug>/`. Plugins
  installed into the site rather than into the application go here. The
  folder is part of `storage/`, so it is on the `koma-storage` volume in Docker
  (shared by the app, worker, and scheduler, and kept across rebuilds) and
  comes along with `storage/` when you update a flat-file site.

A bundled plugin always wins: an installed plugin with the same slug does not
load, and the Plugins screen lists it under **Not loaded** as "Shadowed by the
bundled copy". Each plugin on the screen says whether it is bundled or
installed.

A bundled plugin is a directory under `plugins/`:

- **Docker Compose from a source checkout:** the image copies `plugins/` when
  it is built. Put the plugin in the checkout's `plugins/` directory and run
  `docker compose --env-file ../koma.docker.env up -d --build --wait`.
- **The published container image:** build a small image of your own on top of
  it, for example:

  ```dockerfile
  FROM ghcr.io/komaengine/komaengine:1.5.0
  COPY reading-note /var/www/html/plugins/reading-note
  ```

- **Shared hosting:** upload the directory into `plugins/` in the application
  directory, and copy it into each new release when you
  [update](install/shared-hosting.md#update-and-rollback).

A full-site backup contains the whole database, so every plugin's tables and
settings, and the files of every enabled plugin and every installed plugin
(enabled or not) under `release/extensions/plugins/<slug>`. A restore puts each
plugin the restoring release does not bundle into
`storage/app/extensions/plugins/<slug>` as well, so installed plugins come
back on their own. A restore never runs migrations, so the restored site needs
the same version of each bundled plugin: copy any plugin you added to
`plugins/` yourself from the backup's `release/extensions/plugins/<slug>`
into the matching release's `plugins/` (or your plugin image) before the site
starts, or leave it in the installed folder the restore made. A plugin
missing from both is disabled the first time the site boots, and its tables
are left as they are; one recorded as
[guarding access](#plugins-that-guard-access) stays enabled and closes every
chapter instead. See [Backup and recovery](install/recovery.md).

### Packages, installs, updates, and deletes

A plugin or theme reaches the installed folder as a **package**: a ZIP with
exactly one top-level folder named after the slug, holding `plugin.json` or
`theme.json` (not both). Names inside use only letters, digits, and
`. _ @ + ~ -`, with no `..`, absolute paths, links, or encrypted entries, and
the package must stay within 2,000 entries, 50 MB unpacked, and 20 MB per
file. KomaEngine unpacks every package into a new folder under
`storage/app/extension-staging/`, checks the manifest with the rules above,
checks that the package is the type you asked for, is compatible, and does not
use a bundled slug, and only then moves it into place. A package from the
KomaEngine directory must also match the SHA-256 in the signed directory
index; an uploaded ZIP is marked verified only when it is byte for byte a
directory package.

In the admin, **Plugins** has four tabs:

- **Installed** lists every plugin with where it came from (Bundled, From the
  directory, Uploaded — verified, or Uploaded — not verified), Enable and
  Disable, **Update to x.y.z** when the directory has a newer version, Delete
  for a disabled installed plugin, **Run database update** when an enabled
  plugin has migrations that have not run, and the recent installs, updates,
  and deletes. Opening it never contacts komaengine.com; **Check for updates**
  does, once.
- **Add new** asks komaengine.com for the signed directory list when you open
  it (at most once an hour) and sends nothing about the site. It lists only
  the plugins this site's KomaEngine and PHP versions can run. Search it,
  install a plugin, then enable it from the same card.
- **Upload** installs a plugin ZIP from your computer, after the warning that
  plugins run code with full access to your site, and says whether the file is
  a verified directory package.
- **Hooks** lists the hook catalog.

With `KOMA_EXTENSION_INSTALLS=false`, Add new, Upload, Update, and Delete are
hidden and the Installed tab says why.

From the command line (run as the application user, for example with
`gosu www-data` in Docker):

```bash
php artisan koma:extension:install plugin premium-chapters      # from the directory
php artisan koma:extension:install plugin --file=/path/to/package.zip
php artisan koma:extension:list --updates
php artisan koma:extension:update plugin premium-chapters
php artisan koma:extension:delete plugin premium-chapters
```

Installing never enables a plugin or activates a theme. Updating keeps the
replaced copy in `storage/app/extension-staging/previous/` until the next
update of that extension succeeds, puts it back if the swap fails, and asks
queue workers to restart; the new code first runs in the next process, and a
plugin's new migrations run when you enable it or run
`php artisan migrate --force` (the Plugins screen shows "Database update
pending" until then). Deleting removes only the files: a plugin must be
disabled first and a theme must not be active, bundled extensions cannot be
deleted, and database tables, settings, and capabilities stay, as they do when
a plugin is disabled. `KOMA_EXTENSION_INSTALLS=false` turns installing,
updating, and deleting off; enabling and activating still work. One operation
runs at a time, and the last 50 are kept in the site's settings.

Enabling or disabling a plugin asks running queue workers to exit after their
current job, so the next worker loads the new plugin list. The Docker Compose
worker, the Ubuntu systemd service, and the cron recipe all start a new worker
on their own. A worker started by hand in a terminal has to be started again.

## Community and managed-hosting boundary

These hooks are Community Edition extension contracts, not an entitlement or
provider service. Community itself has no license check, payment service,
advertisement provider, analytics store, or managed-service dependency. An
operator-installed plugin remains responsible for every remote integration it
adds. [Koma Ads](koma-ads.md), a free first-party plugin in the directory, fills the
[ad spots](#community-monetization-slots) with code its operator pastes.

There is no paid edition and there are no paid add-on modules. Koma Cloud,
planned managed hosting, is not available yet and is never required by
Community. Premium Chapters, a free first-party plugin in the directory, is
one such operator-installed plugin: it sells chapters through the operator's
own Stripe account, and that integration is the operator's. See
[Premium Chapters](premium-chapters.md).
