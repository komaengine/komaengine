# Changelog

Notable changes to KomaEngine Community Edition. The version comes from the
root `VERSION` file, and every build also records its exact source commit.

## 1.3.2

Fixes the **Updates** page during a one-click update, reported after a site
was updated to 1.3.1: the page shows a progress bar instead of a list of
steps, rides out the moments when the site does not answer while it switches
versions, and loads again by itself on the new version when the update ends.
There is no new migration and no new setting.

### Fixed

- While an update runs, **Updates** shows a progress bar that follows the
  updater's steps, in a darker red while it rolls back, in place of **Show
  steps**. "Last step" stays, and a finished update's notice and **Update
  history** keep their steps.
- A check that goes unanswered during an update, for example while the web
  server briefly has no site folder during the switch, no longer opens an
  error window with a 404 over the page. The page says the site did not
  answer and keeps checking; after about 30 seconds of failed checks it loads
  again.
- When an update to a new version ends, the page loads again by itself, so it
  shows the version the site now runs instead of the one it was opened on. A
  rollback leaves the page as it is.

### Upgrade notes

- An update from 1.3.1 is followed by 1.3.1's page, which can still show the
  error window if a check fails while the site switches versions. The update
  carries on regardless, and reloading the page shows where it stands. The
  page does load the new version by itself when the update ends. Updates
  from 1.3.2 on get all of the fixes above.

## 1.3.1

1.3.1 is the first published 1.3 release. It carries every change prepared
for 1.2.0, which was never published, and for 1.3.0, which was tagged but
not released, so these notes cover everything new since 1.1.1. A
site can now update itself from **Updates** with one click and roll back on
its own if the update fails, and administrators can install plugins and
themes from the signed KomaEngine directory or from a ZIP file. Both trust
only documents signed with KomaEngine's offline Ed25519 release key. Plugins
gain extension seams (chapter access, admin pages, settings, tables, public
routes, commands, and account sections), shown by a bundled **Members-only
chapters** plugin, and **Premium Chapters** is a free plugin in the
directory. Readers get an account page and password reset by email.
KomaEngine still contacts komaengine.com only after an administrator turns
update checks on or acts on **Updates**, **Plugins**, or **Themes**, and
sends nothing about the site. There is no new core migration. Security
updates cover Laravel, Symfony, Guzzle, Livewire, Carbon, and other
dependencies, and the image's PHP, MariaDB, and Adminer.

### Added

- KomaEngine checks documents signed with its offline Ed25519 release key
  before using them: the update manifest and the plugin and theme directory.
  See [In-app signatures](docs/SUPPLY_CHAIN.md#in-app-signatures).
- Health and `php artisan koma:doctor --mode=operational` warn when PHP's
  sodium extension is missing ("One-click updates and the directory need the
  PHP sodium extension."). The site stays ready.
- `KOMA_TRUST_TEST_KEYS` trusts extra signing keys for tests and rehearsals.
  It is ignored when `APP_ENV` is `production`; while it is honored, Health's
  Release box says **Test signing keys are trusted**.
- `KOMA_TEST_UPDATE_FEED` points the update feed, the signed manifest, and
  release downloads at a test address for rehearsing one-click updates on a
  test host. Like `KOMA_TRUST_TEST_KEYS` it is ignored when `APP_ENV` is
  `production`, and while it is honored Updates and Health say so.
- `scripts/release/koma-sign.sh` makes signing keys and signatures in a
  container with no network, for maintainers.
- Plugins and themes can be installed into the site's storage, in
  `storage/app/extensions/plugins/` and `storage/app/extensions/themes/`, as
  well as bundled in `plugins/` and `themes/`. Installed extensions persist on
  the Docker storage volume and across flat-file updates, are included in
  full-site backups whether enabled or not, and are restored to the installed
  folder. A bundled extension always wins; an installed one with the same slug
  is listed as "Shadowed by the bundled copy". The Plugins and Themes screens
  label each extension Bundled or Installed. The operational doctor warns when
  the installed folders cannot be created or written (unless
  `KOMA_EXTENSION_INSTALLS=false`) or sit inside `public/`.
- **Plugins** in the admin now has **Installed**, **Add new**, **Upload**, and
  **Hooks**. Add new lists the plugins in the signed KomaEngine directory (it
  contacts komaengine.com only when you open it, and sends nothing about the
  site), installs them, and enables them from the card. Upload installs a ZIP
  and says whether it is a verified directory package. Installed shows where
  each plugin came from, offers updates after **Check for updates**, deletes
  disabled installed plugins (their data is kept), runs a plugin's pending
  database updates, and lists recent installs, updates, and deletes. With
  `KOMA_EXTENSION_INSTALLS=false` only enabling and disabling remain.
- **Themes** in the admin now has **Installed**, **Add new**, and **Upload**.
  Add new shows directory themes with preview images that your server fetches
  and checks (matching SHA-256, PNG, JPEG, or WebP only, at most 512 KB), so
  the administrator's browser never loads anything from komaengine.com;
  install, then activate from the card. Installed adds **Live preview** (the
  site shows an installed theme to you alone until you end the preview),
  updates after Check for updates, Delete for an inactive installed theme, and
  recent operations.
- `php artisan koma:extension:install`, `update`, `delete`, and `list` install
  plugins and themes from the signed KomaEngine directory or from a ZIP file,
  update them from the directory, and delete them, all through the same checks:
  the directory package must match its signed SHA-256, every package is
  unpacked safely in staging and must hold one folder named after its slug with
  a valid manifest of the right type, and a bundled slug is refused. An update
  keeps the previous copy and restores it if the swap fails. Installing never
  enables or activates anything, and deleting keeps the extension's data.
  `KOMA_EXTENSION_INSTALLS=false` turns this off. See
  [Packages, installs, updates, and deletes](docs/plugin-development.md#packages-installs-updates-and-deletes).
- For maintainers: `scripts/release/package-extension.sh` builds a directory
  package from an exact commit with byte-identical output, and
  `write-update-manifest.sh` and `write-directory-index.sh` write the
  documents to sign. See
  [Publishing an update or a directory package](docs/SUPPLY_CHAIN.md#publishing-an-update-or-a-directory-package).
- Packages and release ZIPs are downloaded only over HTTPS from
  komaengine.com, without following redirects or sending anything about the
  site, and unpacked by an extractor that refuses unsafe names, links,
  encrypted entries, and archives over their size limits.
- **Updates** answers "Can this site update itself?" with a checklist, each
  item with what was found and how to fix it: an official release ZIP with
  unchanged package files (checked against `KOMA-FILES.sha256`; cPanel's PHP
  handler block in `public/.htaccess` does not count), the website and cron
  running PHP as the same user, both able to write the application folder and
  the folder that holds it, `storage/` on the same disk, OPcache off or
  checking files for changes, the sodium and zip extensions, a scheduler that
  ran in the last 5 minutes, a SQLite, MySQL, or MariaDB database, enough
  free disk, and no archive import running.
  Cron reports its side every 15 minutes, so a new site shows "Cron has not
  run" until it does. Docker sites see the image update commands, and sites
  in the Ubuntu guide's `current` layout see the manual guide.
  `php artisan koma:update:status` (`--json`) prints the same checklist.
  The page shows only the conditions that fail, with their fixes, and
  **Health** shows them too.
- The daily update check, and a new **Check now** button on **Updates**, also
  fetch the signed `https://komaengine.com/releases/update.json` and show the
  newest verified release, the oldest version it updates from, and the PHP it
  needs. **Check now** works with daily checks off; `KOMA_UPDATE_CHECK=false`
  still stops every request. While test signing keys are trusted, **Updates**
  says so too.
- Before an update switches versions, the updater copies the whole database,
  and a rollback restores the copy and checks every table's row count and
  checksum. SQLite is copied with `VACUUM INTO`; MySQL and MariaDB use
  `mysqldump` when cron's PHP can run it and a built-in copier through PDO
  when it cannot. The copy is not a backup.
- The updater's first step: once an update is requested, the scheduler's
  new `koma:update:run` (every minute, one step per run) checks eligibility
  and the signed manifest again, downloads the release ZIP with its signed
  SHA-256, unpacks it beside the site as `<folder>.next-<version>`, verifies
  every file against its `KOMA-FILES.sha256`, version, and build metadata,
  and lists the site's own files to carry across (`.env`, extensions you
  added, `public/robots.txt`, `.user.ini`, cPanel's PHP handler lines). The
  live site is not touched. `koma:update:run --cancel` deletes a staged
  update, and `koma:update:status` shows its steps.
- The updater's switch and rollback: under maintenance it copies the
  database, carries the site's own files and cPanel's PHP handler lines into
  the staged version, moves `storage/` and an in-tree SQLite database into
  it, and swaps the folders, keeping the old one as
  `<folder>.previous-<version>`; the new version then clears caches, links
  storage, migrates, protects media, and must pass the operational doctor
  before maintenance ends. A failure before the swap is undone; a failure
  after it rolls back by itself, restoring the database copy if migrations
  started, and keeps the new version as `<folder>.failed-<version>`. Every
  step is journaled first, and
  [Finish or undo an update by hand](docs/install/recovery.md#finish-or-undo-an-update-by-hand)
  covers an update that stops part-way. A new Mail setting notifies the
  administration email when an update finishes or rolls back.
- The updater recovers from a crash: a run that finds a step stopped
  part-way (its process died, or held the update lock for over 30 minutes)
  carries on from the journal, and a step that stops two runs is not tried a
  third time: the switch is undone or the update rolled back instead. A new
  version that cannot start at all is rolled back by `artisan` itself on the
  third try (`bootstrap/update-guard.php`, which otherwise checks that one
  file is absent). An ended update's record is kept as
  `storage/app/updates/last.json`. Previous and failed versions and database
  copies are deleted after 14 days, or once a later update succeeds if that
  is later; the newest previous version is kept.
- One-click updates on **Updates**. The page reads as a short status: the
  current version, when it was last checked, whether a newer release is
  available, and what stops the site from installing it. When every
  condition holds and Check now has found a newer verified release, an
  administrator clicks **Update to** that version: a confirmation names both versions, says the site is
  in maintenance for a few minutes, and that the copy the update keeps is not
  a backup. The page then follows the update step by step in plain words,
  through maintenance (the administrator's browser gets the bypass cookie),
  can cancel it until the switch, and ends with the result and how long the
  previous version is kept, shown at the top until dismissed. **Update
  history** lists the last ten, each with its steps. Newer directory versions
  of installed plugins and themes are listed too, linking to their pages, and
  Check now also fetches the directory when any are installed. The
  dashboard's update notice offers Update now when the site can install the
  release. Docker installs see the commands to pull or rebuild the image.
  `KOMA_SELF_UPDATE=false` turns one-click updates off. One-click updates
  start with 1.3: updating from 1.1.x to 1.3.1 is manual.
- **Premium Chapters** joins Community as a free, MIT, first-party plugin in
  the directory: one-time chapter unlocks, one site-wide subscription, and
  early access, paid through the operator's own Stripe account (KomaEngine
  takes no cut and never sees the payments). It is not in the release ZIP or
  the image; install it from **Plugins → Add new**. A site that ran an earlier
  copy from `plugins/premium-chapters` removes that folder, then installs and
  enables it; its prices, unlocks, subscriptions, and settings stay. Its
  Stripe library's telemetry is off. See `docs/premium-chapters.md`.
- Automatic patch updates, off by default. Turned on under **Updates**
  (offered while update checks are on and the site can update itself), they
  install a newer patch release of the installed version (1.3.1 → 1.3.2,
  never 1.4.0 or 2.0.0) at 03:00 in the site's time zone, through the same
  checks and rollback as an update started on the page, from the manifest the daily check
  verified: no extra request. Each version is tried once; one that does not
  finish waits for an administrator. Each outcome is shown on the dashboard until
  dismissed and mailed to the administration email when it is set, whatever
  the Mail setting for updates. Turning update checks off, or
  `KOMA_SELF_UPDATE=false`, stops them.
- Plugins can restrict who reads a chapter through the new `chapter.access`
  filter. One service now decides access for the reader, every page image,
  and chapter comments. A plugin can only deny, never open a chapter that
  core hides. Every page image of a denied chapter returns 404. A callback
  that throws denies access and is shown on the Plugins screen without
  disabling the plugin. With no plugin using the filter, nothing changes. See
  [Restricting chapter access](docs/plugin-development.md#restricting-chapter-access).
- A plugin that restricts chapters can declare `"guards_access": true` in its
  `plugin.json`. If it then fails to start, Koma keeps it enabled instead of
  disabling it, and every chapter shows "This chapter cannot be opened right
  now." with its page images returning 404, until the plugin starts again or
  staff disable it, which opens its chapters. The Plugins screen marks such a
  plugin "Guards access" and says when it is closing every chapter. A plugin
  without the declaration is still disabled when it fails to start. The
  bundled Members-only plugin declares it. See
  [Plugins that guard access](docs/plugin-development.md#plugins-that-guard-access).
- All four built-in themes show a locked page for a chapter a plugin denies:
  the series and chapter titles, a message, the neighbouring chapters, and a
  panel the plugin supplies through `reader.locked_panel`, but no pages. It
  is served with HTTP 403 and `X-Robots-Tag: noindex`. When the plugin asks
  readers to sign in, the page links to sign-in and returns to the chapter
  afterwards. Themes without their own `chapter-locked.blade.php` use a
  built-in fallback; see the
  [theme guide](docs/theme-development.md#locked-chapters-and-chapter-badges).
- A plugin that denies a chapter can word the locked page itself:
  `$decision->deny('reason_code', 'message')` shows that plain text, up to
  300 characters, in place of core's line. A `sign_in_required` denial still
  gets the **Sign in** link, and a plugin error always keeps core's message.
  The bundled Members-only plugin shows its staff-edited message this way,
  and its panel links signed-out readers to create an account while
  registration is open. See
  [What the locked page says](docs/plugin-development.md#what-the-locked-page-says).
- Chapter lists in all four built-in themes show plain-text badges, such as
  "Members", that plugins add through the new `chapter.badges` filter.
- Plugins can add admin pages and sidebar items. A page is a Livewire
  component at `/admin/plugins/<slug>/…` behind a capability the plugin
  names, and Livewire checks that capability again on every update. Menu
  items go at the end of System or under an existing core section through
  the new `admin.menu` filter, and core items cannot be removed or changed.
  A plugin's views are available as `<slug>::name`. See
  [Admin pages and menu items](docs/plugin-development.md#admin-pages-and-menu-items).
- Plugins can keep their own settings, including secrets encrypted with the
  application key, under `plugin.<slug>.…`, and can declare capabilities
  named `<slug>.<name>`. A declared capability is granted to its default
  roles once, the first time the plugin boots with it, and a grant an
  operator removes stays removed. See
  [Settings and capabilities](docs/plugin-development.md#settings-and-capabilities).
- Plugins can create their own tables with migrations in
  `database/migrations`. Enabling a plugin on the Plugins screen runs its
  pending migrations first, and a plugin whose migration fails stays disabled
  with the error shown. An update's single `php artisan migrate --force` (the
  `migrate` service in Docker) also runs enabled plugins' migrations, and
  `koma:doctor`, **System → Health**, and the Plugins screen report one still
  pending. Disabling a plugin keeps its tables. Full-site backups already
  contained the whole database and enabled plugins' files; the guides now say
  how to put a plugin back after a restore. See
  [Database tables](docs/plugin-development.md#database-tables).
- Plugins can declare public routes at `/plugins/<slug>/…`, in the web group
  with sessions and CSRF checks like core's pages, and webhooks at
  `/webhooks/<slug>/…`, outside it: no session, no CSRF check, and 120
  requests a minute per address. A disabled plugin's routes answer 404, and
  enabling or disabling a plugin deletes a cached route file. Every other
  route keeps its CSRF check. See
  [Public pages and webhooks](docs/plugin-development.md#public-pages-and-webhooks).
- Plugins can add artisan commands named `<slug>:<name>` and run them from
  Koma's scheduler, hourly or daily for example. Commands exist only while
  the plugin is enabled and can never replace a core command. Scheduled
  tasks run in the background and never overlap themselves, so core's own
  tasks keep their timing. A command that cannot be built is shown on the
  Plugins screen without stopping any other command. The bundled Hello Koma
  example adds `hello-koma:greet` and runs it once a day. See
  [Commands and scheduled tasks](docs/plugin-development.md#commands-and-scheduled-tasks).
- A bundled **Members-only chapters** plugin, disabled until an operator
  enables it under **Admin → Plugins**. Staff with the new "Manage
  members-only chapters" capability (Administrators and Editors by default)
  mark chapters under **Series & Chapters → Members-only**. Signed-out
  readers then get the locked page with a sign-in link and an editable
  message instead of the pages, page images return 404, and chapter lists
  show a "Members" badge. Signed-in readers read as before. The plugin guide
  now walks through how it is built; see
  [Walkthrough: Members-only chapters](docs/plugin-development.md#walkthrough-members-only-chapters).
- **Admin → Plugins → Hooks** lists every hook core fires, including six it
  left out (`comment.created`, `user.registered`, `archive.import.finished`,
  and the three archive import filters), and says which enabled plugins, or
  KomaEngine itself, use each one on this site.
- Signed-in readers and staff have an account page at `/account`, linked as
  **Account** in the header of all four built-in themes and as **Your
  account** in the admin account menu. Readers can change their name and
  email (a new email needs the current password) and their password, which
  signs them out on their other devices. The page lists their ten newest
  comments, with every comment at **View all**, then **Sign out** and a line
  saying to contact the site to close the account. A comment on a series the
  reader can no longer see shows no title or link. Changes are limited to six
  a minute per reader (`koma.account.update_rate_limit_per_minute`). Themes
  without their own `account.blade.php` and `account-comments.blade.php` use
  a built-in fallback; see the
  [theme guide](docs/theme-development.md#the-account-page).
- Readers and staff can reset a forgotten password by email, while mail
  goes through SMTP or sendmail with a From address set: the sign-in page
  then shows **Forgot your password?**. The request page answers the same
  for every address, is limited to five requests a minute per IP address
  and five an hour per email address on top of one link a minute per
  account, and says when the email could not be sent. The link lasts 60
  minutes, is built from `APP_URL`, and works once; after a reset the
  reader signs in again and every other device is signed out. In log mode
  the link is hidden and the reset pages answer 404. A changed account email
  also sends a notice to the old address. See the
  [install guide](docs/install/README.md#mail).
- Plugins can add sections to the account page with
  `$context->accountSection()`, below core's own comments section; a section
  that fails is left out and shown on the Plugins screen. See
  [Reader account sections](docs/plugin-development.md#reader-account-sections).
- Two theme-neutral classes, `koma-button` (with `koma-button-quiet`) and
  `koma-link`, are styled by every built-in theme in its own accent, so plugin
  buttons and links look right without theme-specific classes. The
  Members-only panel's account link uses `koma-link`. See
  [Buttons and links](docs/plugin-development.md#buttons-and-links).

### Changed

- **Updates** no longer says that KomaEngine never updates itself (1.1.0):
  it installs an update only when an administrator starts it there, or, if
  automatic patch updates are on, a patch release on its own. Under **What
  checking sends** it lists every request to komaengine.com (update checks,
  Check now, starting an update, and Add new), each of which still sends
  nothing about the site.
- Plugin and theme manifests are checked before anything loads. A slug must be
  1 to 64 lower-case letters, digits, and hyphens, starting with a letter or
  digit; a plugin's `entry` must be a file inside its own folder; two folders
  with the same slug both stay out; and a theme `accent` must be `#rrggbb` or
  `oklch(L C H)`, or the default is used. **A third-party plugin or theme with
  an invalid slug, or a plugin whose entry file lies outside its folder, no
  longer loads**; the Plugins and Themes screens list such folders under
  **Not loaded** with the reason. The built-in plugins and themes are
  unaffected.
- `php artisan koma:archive-temp:clean` also removes stale workspaces from
  `storage/app/extension-staging/`, where extension installs stage their
  files.
- Health now lists the doctor's warnings under Readiness and counts each as
  an item that needs attention, so a reserved series permalink base shows
  there too, not only in `koma:doctor`.
- The capability matrix on **Users & Roles** lists every capability: the five
  it left out (manage genres and tags, view analytics, manage settings,
  manage themes, manage plugins) and each enabled plugin's, marked with the
  plugin's name.
- A MySQL or MariaDB backup refused because a table is not InnoDB now names
  each such table and its engine.
- `plugins` and `webhooks` can no longer be chosen as the series permalink
  base, as they now hold plugin routes.
- `account`, `forgot-password`, and `reset-password` can no longer be chosen
  as the series permalink base. `koma:doctor` warns, without failing, when a
  site already uses one of them.
- Every signed-in web request now checks that the account's password has
  not changed since that session began (Laravel's `AuthenticateSession`), so
  a password change signs the account out everywhere else. Sessions from
  before the upgrade stay signed in.
- The plugin guide now says that plugin public routes skip the private-series
  and mature-content checks core's series and reader pages make, and how a
  plugin adds them; see
  [Public pages and webhooks](docs/plugin-development.md#public-pages-and-webhooks).
- KomaEngine has no Pro edition or paid add-on modules. The installer's S3
  and R2 choices and the storage note under **Settings** now say object
  storage is not supported yet, instead of calling it a planned Pro feature,
  and the README and the plugin guide no longer describe Pro plans. Koma
  Cloud, managed hosting, is still planned and not available.

### Security

- `laravel/framework` is updated from 12.69.0 to 12.77.0 for nine
  advisories published after 1.1.1, and the release check's dependency
  audit refuses the earlier versions:
  - CVE-2026-128083 (GHSA-63hm-g96r-2m2q, low, November 13, 2026): task
    output injection in Laravel's `Concurrency` process driver, fixed in
    12.71.0. KomaEngine and its bundled plugins do not use `Concurrency`,
    but a plugin could;
  - CVE-2026-142612 (GHSA-8h64-cpq2-9h2g, high, December 3, 2026): a denial
    of service through a crafted JSON request body, fixed in 12.74.0;
  - CVE-2026-142611 (GHSA-cq3g-fj94-c8p3, medium, December 3, 2026): a
    validation bypass with an empty array key, fixed in 12.73.0;
  - six medium advisories of December 9, 2026: generated URLs and password
    reset links that a trusted proxy's `X-Forwarded-Prefix` can point at
    another host (GHSA-mgcq-m6gm-6rf9, GHSA-584h-q53v-xhgf) or use to inject
    HTML into Vite asset tags (GHSA-ghf7-h74p-xxrm), operator injection in the
    two-argument `whereRelation()`, `wherePivot()`, and `whereNot()`
    (GHSA-4829-mfp9-g3rr, fixed in 12.77.0), memory exhaustion when validation
    messages format wildcard array keys (GHSA-95r9-r7qm-3h5q), and an
    open-redirect bypass in `RedirectResponse::enforceSameOrigin()` through a
    backslash URL (GHSA-fm9p-5jp3-v552). The others are fixed in 12.76.0.

  Only `laravel/framework` moves for these, and `composer.json` is
  unchanged.
- Symfony components are updated for advisories published on November 25,
  2026, and the release check's dependency audit refuses the earlier
  versions:
  - `symfony/http-kernel` 7.4.23 to 7.4.24: CVE-2026-133743 (forwarded
    headers on inline fragments can change the URLs `asset()` and
    `absolute_url()` generate; an incomplete fix for CVE-2026-123339);
  - `symfony/mailer` 7.4.14 to 7.4.24: CVE-2026-133751 (a man in the middle
    can bypass `require_tls`) and CVE-2026-133755 (replies injected right
    after STARTTLS are trusted);
  - `symfony/routing` 7.4.23 to 7.4.24: CVE-2026-133746 and CVE-2026-133754
    (the URL generator can still produce URLs to another host, including
    through host placeholder values).

  `symfony/http-foundation` and `symfony/mime` move to 7.4.24 because the
  fixed versions require them. No other package changes, and `composer.json`
  is unchanged.
- `guzzlehttp/guzzle` is updated from 7.15.3 to 7.18.0 for five advisories
  the dependency audit began reporting on December 10, 2026: a malformed
  proxy URL that silently bypasses the proxy (GHSA-q8h8-pjjq-cq2h, medium),
  a malformed bracketed host that bypasses host checks
  (GHSA-hpvq-6rrx-pc47, medium), proxy credentials sent to tunneled origins
  (GHSA-fhrc-5gm6-wm85, low), URI fragments sent in request targets
  (GHSA-gqx6-m769-3x35, low), and response header lines read as separate
  headers (GHSA-q8xj-qg45-4pvq, low). `guzzlehttp/promises` 2.6.2 and
  `guzzlehttp/psr7` 2.13.7 move with it.
- `nesbot/carbon` is updated from 3.10.2 to 3.15.2 for two medium
  advisories published on December 10, 2026: `isoFormat()` and
  `translatedFormat()` take quadratic time in the length of the format
  string (CVE-2026-141398, GHSA-2v85-79j8-g549), and
  `CarbonInterval::fromString()` in the number of parts (CVE-2026-140253,
  GHSA-5m4p-gmwq-gpww). Carbon's new dependency `symfony/polyfill-time`
  1.42.0 comes with it.

  These three updates, Laravel's six December 9 advisories, and Guzzle's
  stopped the 1.3.0 release, whose dependency audit refused the earlier
  versions before anything was built. No other package changes, and
  `composer.json` is unchanged.
- Five more production packages, with four dependencies they require, are
  updated for advisories their maintainers published from November 17 to
  25, 2026, which the release check's dependency audit lists late or not
  yet:
  - `egulias/email-validator` 4.0.4 to 4.0.5 (GHSA-9h5m-6mj8-8r36, high):
    email validation accepted bytes after a domain literal, including a
    line break that could reach SMTP commands; with `doctrine/lexer` 3.0.3
    and `symfony/polyfill-intl-idn` 1.43.0, which it requires;
  - `laravel/serializable-closure` 2.0.4 to 2.2.0 (GHSA-m597-c24f-qfh7,
    high): an insecure deserialization path when `APP_KEY` is empty or
    leaked;
  - `livewire/livewire` 4.4.8 to 4.4.12 (GHSA-vw9g-2c4c-g767, medium):
    changing the Host header could bypass Livewire's persistent middleware;
  - `vlucas/phpdotenv` 5.6.2 to 5.8.1 (GHSA-9wq6-fmxc-f5rf, medium;
    GHSA-cj75-hrg2-rf88, GHSA-3jfq-76j9-qmgg, GHSA-v37r-475v-c294, low):
    crafted `.env` values could crash PHP or use excessive CPU time; with
    `graham-campbell/result-type` 1.2.0 and `phpoption/phpoption` 1.10.0,
    which it requires;
  - `league/commonmark` 2.10.2 to 2.10.11 (GHSA-jj45-w5cj-2hc8,
    GHSA-8q9g-2c37-97xp, medium; GHSA-h4px-59g8-q37c, low): inefficient
    regular expressions and attribute parsing allowed denial of service.

  `composer.json` is unchanged.
- The container image runs PHP 8.4.28 (8.4.27 before), released November 19,
  2026 with fixes that include PHP-FPM request smuggling through an unread
  request body (GHSA-qc49-hpvq-g2w6) and two flaws that can lead to remote
  code execution: partially overwritten session files (GHSA-fm2m-fjf5-v3cp)
  and a use-after-free in the timezone cache (GHSA-gr4f-wgx5-jpfv). The
  flat-file ZIP runs on the host's own PHP; update it to 8.3.37, 8.4.28, or
  8.5.13 or later. The PHP compatibility tests move to those versions.
- The Docker Compose database is MariaDB 11.8.10 (11.8.9 before), a
  security release, and the optional Adminer database tool (the `tools`
  profile) is 6.3.1 (6.1.0 before), which fixes SQL and HTML injection
  flaws. Existing databases need no upgrade step within 11.8.
- The image is built with Node 22.24.0 and Composer 2.11.3, both security
  releases. Composer 2.11.3 fixes GHSA-374h-4mh9-7rpm, code execution when
  Composer runs in a directory an attacker prepared. Neither tool is in the
  ZIP or the image.
- In the Docker image, Apache no longer adds its own expiry to images that
  KomaEngine serves. Before, manga pages, covers, and thumbnails under
  `/media` carried PHP's `Cache-Control: private, no-store` and also a second
  `Cache-Control: max-age=604800` with an `Expires` date a week ahead.
  Conforming caches obey `no-store`, but conflicting headers leave the result
  to each cache. The site logo and icon got the same week-long expiry beside
  their year-long `immutable` header. Static image files keep the week-long
  expiry.
- The site logo and icon are served only from inside the media folder, as
  pages and covers already were: a branding file that is a symbolic link to a
  file elsewhere now returns 404 instead of that file. A page whose stored
  path climbs out of the media folder returns 404 instead of a server error.

### Fixed

- The [Ubuntu server guide](docs/install/ubuntu-vps.md) no longer installs
  Apache next to Nginx. Its package list named Ubuntu's `php` package, which
  pulls in `libapache2-mod-php8.3` and Apache. Apache then failed to start
  because Nginx held port 80, but stayed enabled, so the two raced for the
  port at every boot. The list now names only `php-cli` and `php-fpm`, step 2
  checks that Apache is not installed, and the guide and
  [troubleshooting](docs/install/troubleshooting.md) say how to remove it
  from a server set up with the earlier list. Found while verifying 1.1.1.

### Upgrade notes

For operators:

- Update from 1.1.x by hand, as before:
  [Update and rollback](docs/install/shared-hosting.md#update-and-rollback)
  for the release ZIP, or a new image for Docker
  ([Safe update outline](docs/install/docker.md#safe-update-outline)).
  One-click updates start once a site runs 1.3.1.
- There is no new core migration: the update's one `php artisan migrate
  --force` (the `migrate` service in Docker) has nothing to run for core.
  The Members-only plugin is in the package and stays off after the upgrade.
  Enabling it under **Admin → Plugins** creates its one table,
  `plugin_members_only_chapters`; disabling it opens its chapters again and
  keeps the table.
- One-click updates need PHP's `sodium` and `zip` extensions, the website
  and cron running PHP as the same user, and the other conditions
  **Updates** lists; Docker sites keep updating by image.
  `KOMA_SELF_UPDATE=false` turns one-click and automatic updates off.
  Installing from the directory also needs `sodium`.
- Update checks stay off until an administrator turns them on. Once on, the
  daily check also fetches the signed `update.json` and its signature;
  **Check now** works even while daily checks are off.
  `KOMA_UPDATE_CHECK=false` still stops every request.
- Installing, updating, and deleting plugins and themes from the admin is
  on; `KOMA_EXTENSION_INSTALLS=false` leaves only enabling and disabling.
  Installed extensions live in `storage/app/extensions/`.
- A third-party plugin or theme with an invalid slug, or a plugin whose entry
  file lies outside its folder, no longer loads. After the upgrade, look for
  it under **Not loaded** on the Plugins and Themes screens.
- A site whose series permalink base is `account`, `forgot-password`,
  `reset-password`, `plugins`, or `webhooks` now shares that path with core
  pages, so some series URLs may not open, and `koma:doctor` warns. Choose
  another base under **Settings → Permalinks**.
- Password reset appears only once mail goes through SMTP or sendmail with a
  From address set. The link in the email is built from `APP_URL`, so it must
  be the site's public address.
- Nobody is signed out by the upgrade. From then on, changing a password
  signs that account out on its other devices.
- A Docker env file copied from the 1.1.1 `.env.docker.example` sets
  `KOMA_RELEASE_VERSION=1.1.1`, and the image build stops because it no
  longer matches `VERSION`. Set it to `1.3.1` or delete the line. A
  `KOMA_APP_IMAGE` that names `1.1.1` keeps running 1.1.1 until it names
  `1.3.1`, and a plugin or theme image built `FROM` the 1.1.1 image needs
  rebuilding from `1.3.1`.

For plugin authors:

- A plugin that uses any of the new seams should set `"requires": { "koma":
  "1.3.0" }` in `plugin.json`, as the bundled Members-only plugin does, so
  that 1.1.x does not load it. The new names follow one pattern: hooks
  `chapter.access`, `reader.locked_panel`, `chapter.badges`, and
  `admin.menu`; settings `plugin.<slug>.…`; capabilities `<slug>.<name>`;
  tables `plugin_<slug>_…`; commands `<slug>:<name>`; and routes under
  `/plugins/<slug>/`, `/admin/plugins/<slug>/`, and `/webhooks/<slug>/`.
- Restrict chapters only through `chapter.access`. It is the one decision
  for the reader, every page image, and comments, it runs after core's own
  checks, and it can only deny. A check in a `reader.view` action would miss
  the page images, and `reader.view` now fires only once access allows the
  chapter. A plugin that restricts chapters should also declare
  `"guards_access": true`.
- Plugin tables are in every full-site backup, which has always dumped the
  whole database; enabled plugins' files are under
  `release/extensions/plugins/<slug>`. A restore runs no migration, so put
  the same plugin version back from there before the restored site starts;
  otherwise the plugin is disabled at first boot and its tables are kept. On
  MySQL and MariaDB keep plugin tables on InnoDB, or the backup refuses to
  run and names the table. Put the table name in each migration's file name:
  Koma refuses to enable a plugin whose migration name matches one in core
  or another plugin.
- Check a plugin's slug and `entry` against the manifest rules under
  **Changed**: one that breaks them no longer loads. To list a plugin or
  theme in the directory, see
  [Packages, installs, updates, and deletes](docs/plugin-development.md#packages-installs-updates-and-deletes).

## 1.3.0 — tagged, not released

Tagged on December 10, 2026, but not published: the release workflow stopped
before building anything when newly published advisories for `nesbot/carbon`
failed its dependency audit. Use `1.3.1`, which contains everything 1.3.0
would have, with the dependency updates listed under its Security notes.

## 1.1.1

Fixes for the two issues found while verifying 1.1.0 from outside: **Health**
now recognizes the official release ZIP and image, and the guides, the
download page, and the release notes name the ZIP to install, while a folder
without `vendor/` explains itself instead of failing with a PHP error. It also
updates the Symfony components and the Composer used to build the release for
security advisories published since 1.1.0. There is no new migration and no
new setting.

### Security

- Symfony components that every page and email pass through are updated for
  advisories published after 1.1.0, and the release check's dependency audit
  refuses the earlier versions:
  - `symfony/http-foundation` 7.4.21 to 7.4.23: CVE-2026-118514 (HEAD
    requests bypass method-restricted access rules), GHSA-3h27-hjv7-fqjx
    (path rules enforced in front of PHP can be bypassed through the script
    name), GHSA-xg2q-4rrq-657q (the `private_ranges` trusted-proxy shortcut
    trusts some IPv6 transition addresses), and GHSA-5mx8-mwrp-5693
    (generated URLs can point to a host the client chose);
  - `symfony/http-kernel` 7.3.2 to 7.4.23: GHSA-wg5q-m2ww-f3c9 (forwarded
    headers on inline fragments); the 7.3 line receives no fix;
  - `symfony/mime` 7.4.13 to 7.4.22: CVE-2026-45070 (email header injection
    through characters not allowed in MIME parameter names);
  - `symfony/routing` 7.4.13 to 7.4.23: CVE-2026-118516 (host placeholders
    can match the start of the path in compiled URL matchers).

  The development-only `symfony/yaml` moves to 7.4.23 as well. No other
  package changes, and `composer.json` is unchanged.
- The release ZIP and the container image install their PHP dependencies
  with Composer 2.11.2 instead of 2.9.8, whose line no longer receives fixes.
  Advisories published since 1.1.0, including GHSA-w6hj-6587-3jh5 and
  GHSA-jhfp-4ppm-crmm on November 10, 2026, are fixed only in 2.11.2.
  Composer runs only while building; neither the ZIP nor the image contains
  it.

### Fixed

- **Health** reports the release from the package's own
  `KOMA-BUILD-METADATA.txt`, so a site installed from the release ZIP shows
  its commit, its build ID, and **Official build: Yes** instead of
  `unavailable`, `development`, and **No**
  ([#6](https://github.com/komaengine/komaengine/issues/6)). Only a clean
  exact-commit build of the running version counts as official; otherwise
  the page says why. Without the file, the `KOMA_RELEASE_*` environment
  decides as before. The page also notes that it cannot check signatures and
  links to "Verify a release".
- A folder unpacked from GitHub's **Source code** download, or a Git
  checkout, no longer stops with PHP's fatal error about
  `vendor/autoload.php`: `php artisan` and the site's pages say that the
  release ZIP, `komaengine-YYYYMMDD-HHMMSS.zip`, is the file to install,
  and pages answer with status 503
  ([#7](https://github.com/komaengine/komaengine/issues/7)). The install
  guides, the install starting page, the README, troubleshooting, the
  download page, and the release notes now name that ZIP and say the
  **Source code** archives cannot be installed.

### Upgrade notes

- A Docker env file copied from the 1.1.0 `.env.docker.example` sets
  `KOMA_RELEASE_VERSION=1.1.0`, and the image build stops because it no
  longer matches `VERSION`. Set it to `1.1.1` or delete the line. A
  `KOMA_APP_IMAGE` that names `1.1.0` keeps running 1.1.0 until it names
  `1.1.1`.

## 1.1.0

Fixes for the four issues reported against `1.0.1` and for archive imports,
plus bulk actions, one-command setup, a single cron job for flat-file sites,
a custom logo, a system health page, and an optional update notice.

### Security

- Livewire 4.4.8 fixes advisory GHSA-mhf7-xp6r-6qrc, an authorization bypass
  involving the `#[Authorize]` and `#[Json]` attributes. KomaEngine's own
  components use neither; plugin components could.
- The container image runs PHP 8.4.27 (8.4.26 before), a PHP security
  release, and is built with Node 22.23.4 and Composer 2.9.8, both security
  releases. The flat-file ZIP runs on the host's own PHP.
- Build tools are updated for new advisories: Vite 6.4.5 and
  `follow-redirects` 1.16.2, which axios uses only under Node. Neither ships
  in the package or the image.

### Fixed

- Imported gallery-style archives, including those read by plugin adapters,
  now follow the site's **Default visibility** and **Default status on
  upload** settings instead of always arriving private with draft chapters.
- Enabling or disabling a plugin now tells running queue workers to restart,
  so archive imports use the new plugin list straight away. Before, a worker
  started earlier kept the old list, and gallery archives for a newly enabled
  plugin failed with "unsupported keys".
- In the narrow admin layout (menu opened with the ☰ button), hovering a
  section with a mouse pops its sub-menu out beside the menu, as the wide
  sidebar does. On touch screens the first tap expands the section in place,
  and an arrow button does the same for keyboard users.
- Before the web installer has run, `koma:doctor --mode=bootstrap` reports
  `migrations PENDING` and succeeds on a reachable, empty database instead of
  failing ([#1](https://github.com/komaengine/komaengine/issues/1)). The JSON
  output adds `"pending": ["migrations"]`. A partially migrated database
  still fails.
- The administrator stays signed in when the web installer finishes on a
  flat-file install ([#2](https://github.com/komaengine/komaengine/issues/2)).
  The session cookie is now `komaengine_session` and the cache prefix
  `komaengine_cache_`, no longer derived from the site title; `SESSION_COOKIE`
  and `CACHE_PREFIX` still override them.
- Deleting a chapter from the series editor now checks the **edit series**
  permission, deletes the chapter, its pages, and its comments together, and
  removes the page files only after that succeeds. Before, files were removed
  first and the chapter's comments were left behind. Publishing, scheduling,
  and cancelling a schedule from the editor also check the permission.
- Chapter messages in the series editor, and series messages in the series
  list, now appear on the page. Before, they showed on the next page opened.
- Text that was too faint now meets the WCAG AA contrast minimum: the theme
  label in Kasai's top strip and its ranking numbers, the rank numbers on
  Sumi's popular cards, and the link in Tankōbon's mature-titles notice.
- A very long series title in Aozora's latest updates wraps instead of
  running off the side of the home page. On phones, Kasai's faded spotlight
  cover no longer overlaps the section below it.
- The sign-in and registration fields are linked to their labels, so screen
  readers announce what each field is for.
- Release provenance names the public source repository,
  `https://github.com/komaengine/komaengine`, and the build type
  `https://komaengine.com/build-types/community-release/v1`
  ([#4](https://github.com/komaengine/komaengine/issues/4)). 1.0.x provenance
  listed an internal repository URI beside the correct commit; its commit,
  hashes, and signatures are unaffected. The supply-chain verifier now checks
  the source repository as well as the commit. The unused scaffold view
  `welcome.blade.php`, which also named that repository, is removed.

### Added

- The archive import form has a **Publishing** choice, stored with each import
  and kept on retry: **Automatic** (Koma Archives keep their own visibility
  and chapter states; gallery-style archives use the site defaults), **Use
  site defaults**, or **Private drafts**.
- `php artisan koma:setup` prepares a flat-file install in one step and is
  safe to rerun: it sets `.env` to mode `0600` (creating it from
  `.env.example` if missing), generates `APP_KEY` only when there is no valid
  key, links `public/storage` with a relative link, prepares protected media
  storage, runs the bootstrap readiness checks, and names the next command.
  `--json` gives machine-readable output.
- The series editor's chapter list has a checkbox per chapter, **Select
  all**, and **Publish**, **Unpublish**, and **Delete** for the selection.
  Publish publishes drafts and scheduled chapters now; Unpublish returns
  chapters to draft and cancels any schedule.
- The series list has a checkbox per series, select-all for the current page,
  and **Make public**, **Make private**, and **Delete** for the selection.
  Making a series public does not publish its chapters; the message says how
  many stay hidden until they have a published chapter. Changing a filter or
  page clears the selection.
- **Settings → Branding** lets administrators upload their own logo (PNG,
  JPEG, or WebP, scaled to fit 512 × 256 pixels, transparency kept) and choose
  **Logo and site title** or **Logo only**. Every built-in theme shows it in
  place of its own mark in the header and footer, as do the admin bar and the
  sign-in page. An optional site icon replaces the browser-tab icon. Both are
  stored with the rest of the media, so site backups include them. Themes can
  use `Koma::logo()` and `<x-site-icon />`; see the theme development guide.
- A flat-file site needs one cron job, `php artisan schedule:run` every
  minute. With `KOMA_QUEUE_VIA_SCHEDULER=true`, which the flat-file `.env`
  template now sets, the scheduler also starts a queue worker in the
  background that processes archive imports and exits when the queue is
  empty; a lock keeps a second one from starting while an import runs. Docker
  Compose and the Ubuntu systemd services keep their own worker and leave it
  off.
- **Health** in the admin menu (administrators only) runs the `koma:doctor`
  checks with a plain-language fix for each failure, and shows when the
  scheduler last ran and the queue worker last finished a job (with a warning
  after five minutes without a scheduler run, or with a job left waiting),
  waiting and failed jobs, PHP's memory, upload, and execution-time limits
  against the recommended values, free disk space, the release, and the cron
  command for the site, ready to copy. The page only reads; it changes nothing.
  The scheduler and queue workers record their last activity for it.
- An optional update notice. It is off until an administrator turns it on
  under **Updates** or ticks the new installer checkbox. When on, the
  scheduler fetches one public file, `https://komaengine.com/releases/latest.json`,
  at most once a day, with no query string, cookies, or site details, and
  compares versions locally; administrators then see newer stable releases on
  the dashboard and the Updates page, linked to the release notes and the
  update guide. A failed fetch is silent, and the page says when the last one
  worked. `KOMA_UPDATE_CHECK=false` keeps checks off whatever the setting.
  KomaEngine never updates itself.
- Docker Compose can run a published image instead of building the checkout
  ([#3](https://github.com/komaengine/komaengine/issues/3)): set
  `KOMA_APP_IMAGE=ghcr.io/komaengine/komaengine:<version>` in the Docker env
  file, then `docker compose pull` and `up -d --no-build --wait`. Unset, Compose
  builds `komaengine:local` exactly as before.

### Changed

- The container image no longer carries the compilers, header packages, and
  kernel headers (`linux-libc-dev`) used only to build PHP's extensions; it is
  about 130 MB smaller and drops their scanner findings. Both release builds
  now fail if Composer installs any package from a Git checkout instead of
  its published dist archive.
- The container image installs Debian's published updates when it is built,
  so a Debian security fix no longer waits for the upstream PHP image to be
  rebuilt.
- The PHP compatibility test images move to 8.3.36, 8.4.27, and 8.5.12.

### Upgrade notes

- On a flat-file site whose site title is not "KomaEngine", the session cookie
  changes name, so everyone is signed out once after upgrading. A site that
  uses a database, Redis, or Memcached cache store also starts with an empty
  cache; the default file store is unaffected. Docker installs keep the same
  names.
- An existing flat-file `.env` has no `KOMA_QUEUE_VIA_SCHEDULER` line, so the
  option stays off and both existing cron jobs keep working. To move to one
  job, add `KOMA_QUEUE_VIA_SCHEDULER=true` and delete the `queue:work` job; see
  the shared-hosting guide's Queue and scheduler section.
- Update checks stay off on an upgraded site until an administrator turns
  them on under **Updates**. `KOMA_UPDATE_CHECK=false` in `.env` keeps them
  off regardless.
- One new migration adds the archive import's **Publishing** choice; the
  documented update steps run it. An import started before the upgrade and
  retried afterwards uses **Automatic**.
- A Docker env file copied from an earlier `.env.docker.example` sets
  `KOMA_RELEASE_VERSION=1.0.1`, and the image build stops because it no
  longer matches `VERSION`. Set it to `1.1.0` or delete the line.

### Documentation

- Step-by-step installation guides for Plesk, cPanel, and Ubuntu servers, and
  a starting page that helps choose one and lists what each install needs.
- The shared-hosting guide is now the flat-file reference for other hosts,
  with a table of `.env` settings and the cron job for the scheduler and
  queue worker.
- Troubleshooting lists common hosting errors and how to fix them.

## 1.0.1

The first published release of Community Edition: `1.0.0` with dependency
security updates.

### Security

- `symfony/http-foundation` 7.4.21 fixes CVE-2026-108082, a regular-expression
  denial of service through the `Cache-Control` request header.
- `axios` 1.20.0, which is bundled into the application's scripts, fixes the
  advisories published for earlier versions since `1.0.0` was prepared.
- Development and build tools are updated for new advisories:
  `symfony/yaml` 7.4.21, `concurrently` 9.2.5, `shell-quote` 1.12.0, and
  `source-map-js` 1.2.2. None of them ships in the package or the image.

### Changed

- The release workflow audits the locked production dependencies before it
  builds, pushes, or signs anything, so a newly published advisory stops a
  release before it starts.

## 1.0.0 — tagged, not released

Tagged on October 15, 2026, but not published: the release workflow stopped
when a newly published advisory for `symfony/http-foundation` failed its
dependency audit. Its container image was built and signed but never made
public. Use `1.0.1`, which contains everything below.

It is the code accepted as `1.0.0-rc.2`, plus the changes below.

### Changed

- Under Docker Compose the installer no longer offers SQLite, which the Compose
  stack does not support, and says that the database password is the
  `KOMA_DB_PASSWORD` value in the Docker env file. Elsewhere, an SQLite
  location the web server cannot write to is explained before you submit.
- A failed database test now names the problem: rejected credentials, an
  unreachable host, or a missing or inaccessible database.

### Fixed

- A database connection that failed during installation was reported as a
  failure of the installer's cleanup step instead of the real error.
- The release source manifest required planning files that only exist in the
  maintainers' private repository.

### Added

- A contributing guide, a code of conduct, issue and pull request templates,
  and a security policy for private reporting through GitHub.
- `scripts/test-in-docker.sh`, which runs the PHP suite or Pint in a
  disposable container without PHP on the host.

## 1.0.0-rc.2 — release candidate, not published

Replaces `1.0.0-rc.1`. Application code is unchanged; the container image is
rebuilt on a patched base. It was accepted as a candidate on October 13,
2026, and a test run of the signing workflow passed on its commit for both
architectures. It is not published as a release, and it is not `1.0.0`.

### Security

- The container image now builds on PHP 8.4.26, whose base image ships fixed
  Debian packages for seven Perl CVEs, three of them critical, and one high
  `libpcre2` CVE. The `1.0.0-rc.1` image carried the unfixed packages. The
  flat-file ZIP contains no system packages and was never affected.

### Changed

- The PHP compatibility test images move to 8.3.35, 8.4.26, and 8.5.11.
- A local release check now applies the same image vulnerability gate as the
  signing workflow, so a stale base image is caught before a candidate is
  frozen instead of after it is accepted.

### Known limits

- Everything listed under `1.0.0-rc.1` still applies.
- The vulnerability gate fails only on critical and high findings that have a
  fix available, and scans only the application image. The database and
  Adminer images used by Docker Compose are pinned but not scanned.
- Pinned images do not receive distribution security updates. A candidate
  that passes the gate today will fail it once its packages are fixed
  upstream, until the pins are moved again.

## 1.0.0-rc.1 — superseded, never published

The first release candidate of Community Edition, accepted on October 13,
2026. It was replaced by `1.0.0-rc.2` after a vulnerability scan
found fixable critical and high findings in its container image, and it was
never signed or published. There is no earlier published release, so upgrade
evidence is limited to pre-release predecessor compatibility.

### What Community Edition includes

- A public catalog and reader with four built-in themes, right-to-left,
  left-to-right, and vertical reading, and comments with moderation.
- A Livewire admin for series, chapters, pages, taxonomy, users, settings, and
  API tokens.
- Bulk chapter publishing in the browser and through a token-authenticated
  API, and scheduled releases.
- Local image processing, with manga media held in protected storage and
  served through authorization-aware routes.
- Portable series archives: Koma Archive v2 by default, v1 still importable,
  with queued, retryable imports and explicit conflict policies.
- Plugin and theme extension points, including gallery archive adapters.
- A web installer guarded by a server-generated setup token, and an
  operational doctor.
- Full-site backup, independent verification, and guarded restore for SQLite,
  MySQL, and MariaDB.
- Docker Compose and flat-file ZIP packaging for PHP 8.3, 8.4, and 8.5.
- Release tooling: exact-commit packages, pinned images, SBOM, provenance, and
  tamper checks.

### Added since the previous recorded state

- Optional multi-file archive intake that a plugin can enable. It is off by
  default and Community ships no plugin that turns it on.
- Limits on how many genres, tags, chapters, and media files one archive
  manifest may describe, applied to import and export alike.
- `koma:archive-temp:clean`, a preview-first command for staging directories
  left by a killed import or export.
- Bounded logs: rotated container output in Docker Compose and daily,
  14-day file logs in the flat-file template.
- An operator [recovery policy](docs/OPERATIONS_RECOVERY_POLICY.md).

### Fixed

- The backup command refused to run on the documented Ubuntu layout, where
  release storage is a link to shared storage.
- An import interrupted after its content committed could be imported a second
  time; a rerun now adopts the committed result.
- A retry whose queue dispatch failed left the import queued with no job.
- A restore that failed after loading the database did not say the database
  was now populated, and staging left by a killed restore was not detected.
- A restored site had a dangling `public/storage` link, which the doctor
  reported as healthy.
- The Ubuntu install and update steps referred to a `robots.txt` no package
  contains and to a link command the web user cannot run.

### Security

- Hardened the staging cleaner against a workspace swapped for a link, kept
  media when a failure occurs at commit, stopped a queue timeout from adopting
  an uncommitted import, and corrected a restore error path. An independent
  review of all code changed since the pre-release security audit found no
  critical or high issue.

### Known limits

- KomaEngine creates, verifies, and restores backups on command. It does not
  schedule them, copy them off the server, or retire old ones.
- The one real cross-machine recovery drill used a 461 KB site with no manga
  media, so there is no production-scale recovery timing.
- A process killed mid-import or mid-upload can leave unreferenced media or
  uploaded files on disk.
- The built-in themes load fonts from Google Fonts.
- Media storage is local only.
