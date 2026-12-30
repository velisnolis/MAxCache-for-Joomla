# MAxCache for Joomla

MAxCache for Joomla is a Joomla extension package that reuses the native `System - Cache`
administrator UX, but writes deterministic static HTML artifacts so Apache or CloudLinux
MAx Cache can serve them directly.

## Package Contents

The current package installs:

- `plg_system_maxcache`
- `plg_console_maxcache`
- `plg_ajax_maxcachefragment`
- `mod_maxcache_fragment`

This repository is structured as a Joomla package repo, ready for GitHub releases and
Joomla auto-updates.

## Current Scope

- Joomla-native cache plugin style configuration UI, compatible with Joomla 5 and 6
- guest HTML request eligibility checks, rechecked against the final response
- exclusions by menu item, URL pattern, pagecache listener, cookies, and query params,
  including the exclusions saved in Joomla's `System - Cache`
- deterministic static cache paths, with language and optional mobile variants
- optional gzip artifacts
- purge after any change that visitors can see: articles, categories, modules, menus,
  templates, settings and what YOOtheme Pro saves, and when a start or end date comes;
  also from the administrator, the console, a schedule, or another extension
- generated Apache / `mod_maxcache` snippet with preview, status detection and an
  explicit `Apply snippet` action with backup, also through Akeeba Admin Tools
- dynamic module fragments and on-demand CSRF tokens for cached pages
- optionally, the pages a purge removes are stored again in the background
- console commands for status, diagnosis, purge and warm-up

Known limits:

- Pages with a Joomla form token are not stored unless
  [Cache Pages with Forms](#pages-with-forms) is on.
- Requests with a query string are never stored; see
  [Runtime Safeguards](#runtime-safeguards).
- In Apache mode, addresses with an encoded `%`, `?`, `#` or `/` in them are not stored:
  Apache answers with an error when a rule points to such a file.
- `/index.php` itself is always rendered by Joomla. On a site without URL rewriting it
  is the address of the home page; `/` is stored as usual.
- Every change purges the whole cache, because a list, a module or a page builder can
  show it in any page.
- Extensions that write in the database without the models of Joomla do not purge.
  They can [ask for it](#purging-from-another-extension).
- When a start or end date comes, the pages change with the next request that reaches
  Joomla, not at that second: stored pages are served without PHP.
- After a purge, the first visitor of each page pays for the full Joomla render, unless
  the site [stores its pages again](#warm-up) by itself.

Release notes are in [CHANGELOG.md](CHANGELOG.md).

## Repository Layout

- `pkg_maxcache/`: Joomla package source
- `pkg_maxcache/packages/plg_system_maxcache/`: system plugin source
- `pkg_maxcache/packages/plg_console_maxcache/`: console commands
- `pkg_maxcache/packages/plg_ajax_maxcachefragment/` and `mod_maxcache_fragment/`:
  dynamic fragments and token refresh
- `updates/pkg_maxcache.xml`: Joomla update feed
- `docker/build-package.sh`: package build script
- `scripts/maxcache-route-report.sh`: route diagnostics
- `tests/`: local tests; `tests/live/` checks a package on a real test site and
  `tests/integration/` needs an isolated Joomla 6
- `docs/architecture.md`: architecture notes
- `CHANGELOG.md`: release notes

## Building the Installable Package

Build the package with:

```bash
./docker/build-package.sh
```

Output:

- `.docker-build/pkg_maxcache-<version>.zip`
- `.docker-build/pkg_maxcache-lab.zip`
- `updates/pkg_maxcache.xml`

The build rewrites the update feed with the checksum of the ZIP it has just produced.
Pass `--no-feed` to build without touching `updates/`, for example to test a
candidate; CI does the same.

## Local Tests

Run the dependency-free local checks with:

```bash
php tests/run.php
tests/route-report.sh
```

`tests/run.php` includes the runtime event regressions in `tests/runtime.php`.
`tests/purge.php` covers purges and `tests/removal.php` disabling and uninstalling.
They use Joomla API doubles and an isolated temporary filesystem, not a live
Joomla installation. They verify denied/authorized admin actions, transmitted
safety headers, plain/gzip artifacts, and query requests preserving canonical HTML.
When Node is available it also runs `tests/csrf-refresh.test.js`, which tests the
browser token refresh script against doubles for `core.js` and `fetch`.

GitHub Actions runs the same checks on every pull request and push to `main`, on
PHP 8.1 to 8.5, together with a syntax check and a package build
(`.github/workflows/ci.yml`). The Joomla 6 integration run in `tests/integration/`
is not part of CI: it needs an isolated Joomla installation.

Before publishing a release, run `tests/live/run.sh`: it installs the built package on a
test site served by `mod_maxcache`, checks what visitors and editors get, and restores the
site. It needs a hosting account for tests; see `tests/live/README.md`.

## Runtime Safeguards

Administrative web actions require a logged-in identity with backend access.
Purging also requires `core.manage` on `com_cache`; applying server rules or
changing Cache Cleaner integration requires global `core.admin`. A valid CSRF
token remains mandatory and never substitutes for authorization. The admin purge
button is hidden from users without purge permission.

Before sending the response, MAxCache rejects explicit `Cache-Control: private`
or `no-store`, Joomla form tokens, and a response that is no longer a guest HTML
200. Rejected responses send `private, no-store` and remove matching plain/gzip
artifacts, including an old gzip companion when gzip writing is disabled.
Public HTML remains cacheable independently of Joomla's generic browser-cache
headers, which Joomla adds later inside `respond()`.

Query-string caching is temporarily disabled, including previously allowlisted
parameters: the writer does not yet implement query-specific cache keys. The
saved `allowed_query_params` field is retained for compatibility but has no effect;
generated snippets no longer emit `MaxCacheQSAllowedParams` for that field. This preserves the
canonical URL's HTML instead of replacing it with search or pagination results.

`tracking_query_params` is an optional, empty-by-default list of parameters that
never change server-rendered HTML, such as `utm_source`, `gclid` or `fbclid`. When a
request's query contains only these names, the server rules serve the canonical
cached page; PHP still never writes from such a request. In Apache mode, any other
key falls through to Joomla. In `mod_maxcache` mode the snippet lists the names in
both `MaxCacheQSAllowedParams` and `MaxCacheQSIgnoredParams`, relying on CloudLinux's
documented behaviour: a tracking-only query yields an empty `{QS_SUFFIX}`, and other
keys keep a `#query` suffix the writer never creates. This was verified on 2026-10-12
with synthetic canaries on a single-language and a multilingual site (CloudLinux
`mod_maxcache`); see `docs/validation-2026-10-12.md`. Names are case-sensitive.
Leave the list empty when a page reads these parameters in PHP, for example a form
field prefilled from `utm_source`. The names `p` and `maxcache_probe` are ignored.

Stored artifacts no longer keep the `csrf.token` script option of the request
that generated them. The browser fetches the visitor's own token only when a
non-GET `Joomla.request()` needs it; see `docs/dynamic-fragments.md`.
`maxcache:diagnose` reports older artifacts that still contain one.
Pages with a script option token are not stored unless the refresh loader can
be inserted; otherwise MAxCache reports `csrf-refresh-unavailable` and removes
older artifacts for that route.

New public cache directories use `0755`, including under a restrictive PHP
umask, so Apache can traverse them when it runs as a different Unix user from
PHP. Private backup directories retain the separate `0750` default. Existing
cache directory permissions require a scoped operational repair.

When deploying 0.1.40, review/apply the updated server snippet and perform an
approved, backed-up purge with pre/post route checks. Old artifacts served before PHP runs are not repaired
by installing a write guard alone.

## Pages with Forms

By default a page whose HTML contains a Joomla form token is never stored
(`csrf-token-in-response`). That covers RSForm! Pro, `com_contact` and any other
form that prints `form.token`: those pages are rendered by Joomla on every visit.

**Cache Pages with Forms** (`cache_form_pages`, off by default) stores them:

1. The stored copy has each token input replaced by
   `<input type="hidden" data-maxcache-form-token>`. The visitor who triggered the
   render still gets their real token.
2. Nothing is fetched while the visitor fills the form in. When they send it, the
   submit is held, the browser asks `com_ajax` for their own token, writes it into
   that form, and sends the form again through `requestSubmit()` so its own
   validation and handlers run. `form.submit()` waits the same way. Asking for the
   token starts their Joomla session, so from then on their requests bypass the
   static cache.
3. The token is fetched at submit and not earlier because a new visitor has no
   session: two first requests sent at the same moment each start one, and only the
   last cookie survives. A captcha that fetches its challenge on focus and keeps it
   in the session has set the cookie by the time the form is sent.
4. If the token is also used outside its input (a link, an inline script, a second
   field), raw or entity-encoded, the page is not stored.
5. The token is only written into `POST` forms that submit to the same site,
   including through any button's `formaction`. This is checked when the submit
   starts, again after the token arrives, and once more when the browser builds the
   form data; a form that changed target in between is sent without the token.

Requirements and limits:

- JavaScript, the `Ajax - MAxCache Fragment` plugin and the refresh script. Without
  JavaScript the form is sent without a token and Joomla rejects it.
- Only the token is per visitor. Everything else in the form is frozen as rendered
  when the page was stored, until the next purge. Do not enable it for forms with:
  - time-based spam checks or hidden fields holding a timestamp, date, IP address
    or one-time code
  - fields prefilled from the visitor, the session or the request
  - a server-generated captcha whose challenge is embedded in the HTML
- A script that serialises the form itself and sends it over AJAX, without a
  submit event or `form.submit()`, sends no token. It can ask for one with
  `MAxCache.csrfToken()`.
- RSForm! Pro's `Page Cache - RSForm! Pro` plugin excludes every page that shows a
  form. With this option on, MAxCache sets that one objection aside, so the plugin
  can stay enabled and an RSForm update that re-enables it changes nothing. Any
  other `pagecache` plugin that excludes the page is still obeyed, and so is
  RSForm's when the option is off.
- Test every form on the site after changing the setting.

Tested on Joomla 6.2 in a real browser, loading the stored page:

| Form | Result |
| --- | --- |
| RSForm! Pro 3.4.10, single-page and multipage example forms | sent, thank-you page |
| RSForm! Pro form in `mod_rsform` 3.1.0 on a cached page | sent, thank-you page |
| RSForm! Pro Cloudflare Turnstile 1.0.3 (Cloudflare test keys), as a page and in the module | sent, thank-you page |
| RSForm! Pro Joomla! Captcha 3.1.2 with Joomla's proof-of-work captcha, as a page and in the module | sent in repeated runs; see the note below |
| RSForm! Pro built-in captcha field | **fails**: the stored page embeds one visitor's captcha image, so a new visitor's correct answer is rejected once; the page Joomla then renders has their own captcha |
| Core login module (`mod_login`) inside a cached page | token accepted |
| Core contact form (`com_contact`) on a menu item | token accepted |

Joomla's proof-of-work captcha fetches its challenge when the form is focused and
keeps it in the session. An earlier design fetched the token on first interaction
too, and the two requests each started a session: about one submission in five
failed. Fetching only at submit removes that overlap. A script that sends its first
same-site request at the very moment of submit could still collide.

Other things to know:

- A form in a module posts to the page it is on. If that page's component rejects
  POST requests the form fails, cached or not.

Not tested: reCAPTCHA (no public test keys for v3) and hCaptcha, RSForm AJAX
validation, RSForm's Hashcash field, file uploads, RSForm through its content
plugin, and other form extensions.

## Joomla Console Commands

The package enables its companion console plugin during install/update. Run the
commands from the Joomla root:

```bash
php cli/joomla.php maxcache:status
php cli/joomla.php maxcache:status --format=json
php cli/joomla.php maxcache:diagnose --strict
php cli/joomla.php maxcache:purge
php cli/joomla.php maxcache:purge --confirm
php cli/joomla.php maxcache:warm --dry-run
php cli/joomla.php maxcache:warm --base-url=https://www.example.com
```

`maxcache:purge` without `--confirm` only prints the exact cache root and the
file/byte count it would remove. The command refuses an empty, relative, symlinked,
site-root, or known system-level cache path.

### Warm-up

With **Pages to store again after purging** above 0, the plugin notes which pages were stored
before each purge and asks for them again afterwards, up to that number. It is off by default.

- It works in the PHP process of the request that purged, after sending its answer: nobody
  waits for it. It needs PHP-FPM or LiteSpeed / CloudLinux LSAPI. With others, the option does
  nothing; use the command below.
- It starts when nothing has changed for 10 seconds, so several saves in a row count as one.
  Another purge in the middle makes it start again.
- It asks for one page at a time, home pages and sections first, and rests between pages as
  long as the last one took. After three refusals in a row (403, 429 or 5xx) it gives up. It
  never runs twice at once, nor for more than 10 minutes.
- After a purge from the console, or if the server stops the process, the next visit that
  reaches Joomla goes on with the list, for an hour.
- It asks only for pages of the hosts in **Known Site Hosts**, never for a name that came from
  a visitor. If that setting is empty, the option does nothing.
- Requests go to the address of this server, not through a CDN. If it does not answer there,
  they go to the public address.
- If Joomla has a scheduled task due, it puts a script in the page for browsers to run it. The
  plugin runs the task first, so the script does not stay in the stored pages.
- Pages purged by Cache Cleaner are not noted.

`maxcache:warm` requests the published top-level menu items of the site menus as a
guest, so the system plugin stores them again after a purge. Submenu items, articles
and category pages are not requested.

- The URLs are built from the menu paths, the SEF settings and the Language Filter
  prefixes, not by Joomla's router. An item assigned to all languages is requested
  once per published language. Run `--dry-run` first on a new site and compare the
  list with the real menu.
- `--base-url` selects the scheme and host. Without it the command uses `live_site`,
  then the first entry of `site_hosts` over `https`. Artifacts are per host and
  scheme, so warm the host visitors actually use.
- Pages whose artifact already exists are reported as `cached` and not requested.
  Redirects are reported (`http-301`) and not followed. `not-stored` means Joomla
  answered 200 but no artifact appeared: the page is excluded, bypassed, or stored
  under a pagecache-plugin variant. Only the desktop variant is warmed.
- Requests run one at a time with a 200 ms pause (`--delay-ms`) and a 20 s timeout
  (`--timeout`). The exit code is 1 when a request fails or returns a 5xx.

To warm after a scheduled purge, run it from cron as the site's user.

## Purging From Another Extension

Other extensions in the same Joomla request can ask for the same full purge as the
admin button (static cache plus Joomla caches) by dispatching `onMaxcachePurgeAll`.
Miras Backups does it after restoring files. The event is not reachable over HTTP,
so it carries no ACL or token check of its own; the caller is already code running
inside Joomla.

```php
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Event\Event;

if (PluginHelper::isEnabled('system', 'maxcache')) {
    $event = new Event('onMaxcachePurgeAll', ['result' => null]);
    Factory::getApplication()->getDispatcher()->dispatch('onMaxcachePurgeAll', $event);
    $result = $event->getArgument('result');
}
```

`result` is `null` when the installed MAx Cache predates the event. Otherwise it
holds `root`, `removed`, `files`, `bytes` and `joomla_caches_cleaned`, plus
`skipped: unsafe_root` when the configured cache root fails the same safety check
as `maxcache:purge`, or only `error` with a message if the purge threw.

## Route Diagnostics

For migration or purge checks, generate a pre/post route report with:

```bash
scripts/maxcache-route-report.sh --base-url https://example.com --routes routes.txt --cache-root /home/example/public_html/maxcache
```

The script is read-only unless `--purge-cmd` is provided. Use it before trusting
cached HTTP `200` responses during migrations: a route that becomes `404` after purge
was being masked by stale static HTML, not confirmed as a live Joomla route.

For CSRF-sensitive forms, include the reset/remind/login routes in `routes.txt`.
The report extracts Joomla-style hidden token names twice with cache-busting query
parameters and flags whether the token changes. The final `verdict` column gives
a per-phase hint such as `cache-present-verify-post-purge`, `live-route-missing-after-purge`,
`csrf-token-stale`, or `csrf-token-missing`. A fresh-token verdict requires both
independent probes to return a token and for those tokens to differ.

Use `--fail-on-risk` in migration automation. It exits non-zero unless every route
in the final phase is `live-ok`, `excluded-ok`, or `csrf-token-fresh`. Redirects
remain unresolved until their reported `location` target is added to the route file.

Use `docs/migration-purge-checklist.md` as the operational checklist for Joomla
major migrations and MAx Cache purge reviews.

## Joomla Auto-Updates

The package manifest is set up to use a Joomla update server feed at:

- `https://raw.githubusercontent.com/velisnolis/MAxCache-for-Joomla/main/updates/pkg_maxcache.xml`

The build script regenerates that feed with the current version, the matching GitHub
release asset URL, and the `sha256` checksum.

## Safe `.htaccess` Model

The plugin does not auto-write `.htaccess` on normal save.

Admin flow:

1. Save plugin settings
2. Preview snippet
3. Explicitly apply snippet

Each apply action requires confirmation, creates a timestamped backup and records
the applied hash, so the status field can report `applied`, `outdated` or
`not_applied`. When Akeeba Admin Tools manages `.htaccess`, the block goes into its
custom footer rules and Admin Tools rebuilds the file; without it, the plugin writes
its own managed block and warns if Admin Tools markers are present.

The place of the `mod_maxcache` block does not matter. Apache applies the rules of its own
snippet in order, so the plugin writes that block between the redirects of the site and
Joomla's rule for clean URLs. If something leaves it below that rule, the status is
`outdated` and applying the snippet moves it. Admin Tools only offers a place below: with
clean URLs, the plugin refuses to apply the Apache snippet there.

The Apache snippet answers HTTPS requests only, also behind a proxy that sends
`X-Forwarded-Proto: https`. The others reach Joomla, which redirects them if it is set to.

## Disabling and Uninstalling

The server answers with the stored pages without asking Joomla, so they must go when the
plugin does.

- **Disabling** the system plugin from Joomla deletes the stored pages. The server block
  stays in `.htaccess`: without stored pages every visit reaches Joomla, and enabling the
  plugin again needs no other step.
- **Uninstalling** the package also removes the server block, the cache folder and the
  MAx Cache Fragment module with the modules created from it. With
  Admin Tools, the block and the folder exception are taken out of its settings and the
  block out of `.htaccess`, without rebuilding the file. The backups of `.htaccess` stay in
  `administrator/maxcache-backups`.
- **Disabling it without Joomla**, for example in the database or with a tool that writes
  there, runs no plugin code and the stored pages stay. Run
  `php cli/joomla.php maxcache:purge --confirm` afterwards; `maxcache:diagnose` reports
  `stored-pages-while-disabled` until then.

## Cookie Guidance

`bypass_cookies` should only contain cookies that change the server-rendered HTML.

Typical examples:

- Joomla session or login cookies
- remember-me cookies
- anti-bot or edge challenge cookies when they materially change delivery

Do not include client-side consent cookies such as `yootheme_consent`.
That cookie should not split or bypass full-page cache, because it only controls banner
visibility in the browser through JavaScript.
