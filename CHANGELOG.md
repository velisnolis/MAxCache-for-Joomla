# Changelog

Release notes for MAxCache for Joomla, newest first. Each version is published as a
GitHub release with the installable ZIP.

## 0.1.51

- **Pages can be stored again by themselves after a purge.** Since 0.1.49 every change empties
  the whole cache, and each page was slow for its first visitor. With the new option **Pages to
  store again after purging**, the site asks for the pages it had stored, one at a time and in
  the background, once nothing has changed for 10 seconds. It is off by default, and needs
  the **Known Site Hosts** and PHP-FPM or LiteSpeed / CloudLinux LSAPI. See [Warm-up](README.md#warm-up).
- Purges asked for by another extension from the console, for example in a scheduled task,
  worked but answered with an error.

## 0.1.50

- **Clearing the cache of Joomla no longer deletes the backups of `.htaccess`.** The plugin
  saves one before each change of the server rules, and kept them in `administrator/cache`,
  where **Clear Cache** deletes all of them and **Clear Expired Cache** those older than the
  cache time. They are now in `administrator/maxcache-backups`, which visitors cannot read.
- Updating moves the existing ones there, with anything else kept in that folder. If some
  cannot be moved, the update says so and leaves them where they were.

## 0.1.49

- **Visitors see every change.** Saving an article only renewed its own pages: blogs, modules
  and home pages that show it kept the old text, and changes in categories, modules, menus,
  templates and settings renewed nothing. Now any of them empties the static cache, and the
  next visits store the pages again.
- It also covers what YOOtheme Pro saves without telling Joomla: modules, the customizer and
  templates. Clearing the cache of YOOtheme deletes images that stored pages use, so it
  empties the static cache too.
- **Start and end dates work.** Articles, featured articles, modules, menu items, banners,
  contacts, news feeds and tags appear or disappear with the first request that reaches Joomla
  after the date.
- Looking for updates, backups and changes in users do not empty the cache.
- The option **Purge Strategy** is now **When to purge**: after every change, or choose when.
  The saved settings stay as they are.

After updating, purge once: the stored pages may be older than the last changes.

## 0.1.48

Only for sites with the Apache snippet. Those with `mod_maxcache` do not change.

- **The Apache snippet now works on sites with clean URLs.** The plugin wrote it at the end
  of `.htaccess`, below the rule of Joomla that sends every address to `index.php`, so Joomla
  rendered those pages on every visit although the status said `applied`. The block now goes
  above that rule and below the redirects of the site.
- If the block is below that rule, the status is `outdated` and applying the snippet moves it.
- The stored page is only served over HTTPS. Visits over HTTP reach Joomla, which redirects
  them with **Force HTTPS**.
- With Admin Tools and clean URLs, the plugin refuses to apply the Apache snippet and says
  why: the custom rules of Admin Tools go below those of Joomla.
- `tests/live/run.sh` checks a package on a real Joomla before publishing it.

After updating, sites with the Apache snippet have to apply it again. The others do not need
to do anything.

## 0.1.47

- **Disabling the plugin no longer leaves the site frozen.** The server went on
  answering with the stored pages, and nothing renewed them. They are now deleted when
  the plugin is disabled from the list of plugins, its form, the extension manager or
  the console. The server block stays, so enabling the plugin again is enough.
- With Joomla's cache on, Joomla can keep running the plugin for a while after it is
  disabled. No page is stored during that time.
- **Uninstalling leaves nothing behind.** The stored pages and their folder are deleted,
  and so is the MAx Cache Fragment module, which stayed installed.
- With Admin Tools, uninstalling takes the block out of its settings and out of
  `.htaccess` without rebuilding the file. The rebuild lost the rules added to the file
  by hand.
- If something cannot be removed, the uninstall says what to delete by hand.
- A cache root that contains the site is now refused, as the site root already was.
- `maxcache:diagnose` reports the pages that are still being served when the plugin was
  disabled without Joomla, for example in the database.
- With the Apache snippet, `maxcache:warm` finds the stored pages with accents in their
  address again. In 0.1.46 it requested them every time and reported them as not stored.

No snippet reapply or purge is needed when updating from 0.1.45 or 0.1.46. If the plugin
is disabled, the update deletes the pages that were still being served.

## 0.1.46

- **Pages with accents or other encoded characters in their address are served
  statically.** They were stored, but under a name the server does not look for, so
  Joomla rendered every visit: `mod_maxcache` keeps the percent codes in lower case and
  the Apache snippet uses the decoded name, while the plugin wrote them in upper case.
  Addresses with only letters without accents, digits and hyphens do not change.
- Targeted purge finds those pages too, whichever server mode stored them.
- The update deletes the pages stored under the old names. They are stored again when
  somebody visits them.

No snippet reapply or purge is needed when updating from 0.1.45. From an earlier
version, follow the notes of 0.1.45 as well.

## 0.1.45

- **Computers no longer get the home page at other URLs.** A visit to `/index.php`
  stored a page there, and since Joomla's rewrite rules turn every URL into
  `/index.php` inside the server, it was served for every URL without a stored page:
  pages excluded from the cache, pages not visited yet and missing pages. `/index.php`
  is never stored now, and the update deletes the copies of earlier versions.
- Phones get the static page on `mod_maxcache` servers. The generated snippet asked
  for a mobile file for every phone, which the plugin only writes when **Vary by
  Mobile** is on, so with the default settings every phone request was rendered by
  Joomla. With the option on, tablets now use the mobile page in both the writer and
  the server, and the Apache snippet picks the file for the visitor's device.
- Targeted purge finds the changed page in every URL form. Saving an article or menu
  item from the administrator left the old page stored when its URL had a language
  prefix, a category or parent path, `index.php/` or `.html`, and when a home menu
  item showed the article. Articles edited from the front end are purged as well.
- A full purge no longer stops half way when a visitor stores a page meanwhile. Pages
  are taken out of the cache at once and deleted afterwards; the cache directory
  itself now stays. A page that was being rendered during any purge is not stored.
- Purging changed content also clears the structured data (JSON-LD) that Joomla keeps
  for a few minutes even with its cache off. The purged page was stored again with the
  old headline in it.
- If a purge fails while content is being saved, the editor sees a warning instead of
  an error page.

**Reapply the server snippet after updating** if the snippet mode is `mod_maxcache`:
its status shows `outdated` until then and phones keep bypassing the cache. The Apache
snippet only changes when **Vary by Mobile** is on. No purge is needed.

Phones now share the stored page with computers. If the site prints different HTML for
phones, turn **Vary by Mobile** on before reapplying the snippet.

## 0.1.44

- With **Cache Pages with Forms** on, RSForm! Pro pages are stored while its
  `Page Cache - RSForm! Pro` plugin is enabled. Before, that plugin had to be
  disabled by hand, and every RSForm update enabled it again. Other pagecache
  plugins are still obeyed.

No change to the generated server snippet or the cache layout: updating from 0.1.43
needs no snippet reapply or purge. Nothing changes while the option is off.

## 0.1.43

- `maxcache:warm` requests the published top-level menu items as a guest so their
  pages are stored again after a purge. See [Warm-up](README.md#warm-up).
- New option **Cache Pages with Forms**, off by default. When on, pages with a
  Joomla form token are stored without it and the browser fetches the visitor's
  own token when the form is sent. See [Pages with Forms](README.md#pages-with-forms)
  for what was tested and the cases where it must stay off.
- Pagecache plugins are asked again after the page is rendered. RSForm! Pro's
  exclusion listener only answers once a form has been displayed, so it never
  reached MAxCache, and a form page was stored when RSForm's CSRF option was off.
  Such pages are now rejected with `pagecache-plugin`.
- The "should be the last enabled system plugin" warning on the plugin edit page
  was never shown, because it compared against a property Joomla plugins do not
  have.
- Catalan (`ca-ES`) and Spanish (`es-ES`) translations of the settings form and
  extension names. Status panels and administrator messages remain in English.

No change to the generated server snippet or the cache layout: updating from 0.1.42
needs no snippet reapply or purge. With the new option off, pages with forms are
handled as before. A site that had turned RSForm's CSRF option off will stop
storing its form pages.

## 0.1.42

- Admin Tools status reads saved configuration without loading editor form plugins.
  Explicit apply/rebuild runs Admin Tools' own validated commands inside the current
  Joomla administrator request. It no longer starts a separate PHP CLI process,
  avoiding the JCE Pro 3.0.4 `ConsoleApplication::getDocument()` failure.
- Admin Tools backups are verified before any configuration change, use distinct
  names across repeated applies, and the managed block is checked after rebuilding.
- The server status field uses the saved snippet settings without PHP warnings.

No change to the generated server snippet or cache artifacts. Updating from 0.1.41
needs no purge. If a previous Admin Tools apply failed, use the explicit Apply
snippet action after updating.

## 0.1.41

- Other extensions can request a full purge (static cache plus Joomla caches) by
  dispatching `onMaxcachePurgeAll` inside the same Joomla request. The outcome is
  returned in the event's `result` argument. See
  [Purging From Another Extension](#purging-from-another-extension).

No change to the server snippet, cache layout or stored pages: updating from
0.1.40 needs no snippet reapply or purge.

## 0.1.40

- Public cache directories are created with `0755`, including under a restrictive
  PHP umask, so Apache can read artifacts when it runs as a different Unix user.
- Shared artifacts no longer retain a visitor's `csrf.token`. The browser obtains
  its own token on demand; pages are not stored when the refresh loader is unavailable.
- Admin actions enforce Joomla ACLs as well as CSRF validation. The final response
  is checked before sending; private responses, errors and hidden-token forms
  remove matching older plain/gzip artifacts.
- Session-cookie exclusions, anchored URL patterns, gzip MIME declarations and
  snippet hashes are consistent across the administrator, frontend and CLI.
- Optional tracking query parameters serve the canonical cached page. All queries
  continue to bypass static writes, preserving the canonical artifact.
- Route reports identify incomplete token probes and correctly accept routes
  rendered and stored live after a purge.

After updating, review existing cache directory permissions, review/reapply the
server snippet, and purge/regenerate old artifacts with a verified backup and
pre/post route checks. Installing the package alone does not repair previously
stored pages or existing directory permissions.

## 0.1.39

- Joomla 6 filesystem compatibility:
  - replaces runtime uses of the removed `Joomla\CMS\Filesystem\Folder` class
    with dependency-free directory operations
  - restores automatic creation of `.htaccess` and Admin Tools backup
    directories when they do not exist yet
  - keeps cache artifact creation and targeted directory purges operational
    after a Joomla 5.4 to 6 migration
- Adds regression coverage for nested directory creation, discovery, and
  recursive deletion without Joomla legacy filesystem classes.

## 0.1.38

- Dynamic Joomla module fragments:
  - `MAxCache Dynamic Fragment` outputs a cache-safe placeholder instead of
    executing the selected source module inside the static page shell
  - the signed `com_ajax` request renders only the source module configured by
    a published and accessible fragment instance
  - `visible`, `immediate`, and manual loading triggers support login modals,
    mobile dialogs, and inline dynamic blocks
- Response safety:
  - static writes are rejected with `csrf-token-in-response` when the final HTML
    contains a Joomla form token
  - an unsafe response removes the matching old plain/gzip artifacts instead of
    leaving stale token-bearing HTML available
  - console status/diagnosis reports `csrf-token-in-cache` with bounded samples
    when existing static artifacts contain Joomla form tokens

See [Dynamic module fragments](docs/dynamic-fragments.md) for the setup pattern
used with login modules, Modules Anywhere, and Conditional Content.

## 0.1.37

- Refreshes Joomla's `com_plugins` metadata cache after package install/update,
  so newly enabled `maxcache:*` console commands are available immediately.
- `maxcache:status` and `maxcache:diagnose` now compare the applied `.htaccess`
  snippet hash with the current effective configuration and report
  `applied`, `outdated`, or `not_applied`.
- Keeps server configuration changes explicit: diagnosis reports drift but never
  rewrites `.htaccess`.

## 0.1.36

- Joomla console operations:
  - `maxcache:status` reports the installed version, effective safeguards, cache root, artifact counts, and server integration
  - `maxcache:diagnose` reports configuration errors and warnings, with JSON and strict modes for automation
  - `maxcache:purge` is a dry run unless the operator passes `--confirm`
- shared purge safety:
  - administrator and console purges use the same cache-root validation and filesystem operation
- automation-safe route diagnostics:
  - report redirect targets in a `location` column
  - `--fail-on-risk` returns exit code 1 when the final phase is not conclusively safe
  - deterministic shell fixtures cover excluded routes, fresh/stale CSRF tokens, redirects, and missing routes

## 0.1.35

- route diagnostics verdicts:
  - add a `verdict` column to `scripts/maxcache-route-report.sh`
  - flags stale-cache masking, post-purge missing routes, stale CSRF tokens, fresh CSRF tokens, and verified exclusions
- migration checklist:
  - document the pre/post purge workflow for Joomla major migrations
  - include route sets for multilingual roots and `com_users` reset/remind forms

## 0.1.34

- safer built-in exclusions:
  - exclude Joomla `com_users` and `/component/users` routes from runtime writes and generated server snippets
  - prevents reset/remind/login/profile forms from being cached with stale CSRF tokens
- route diagnostics:
  - add `scripts/maxcache-route-report.sh` for migration pre/post purge checks
  - reports HTTP status, MAxCache debug headers, matching static files, and Joomla-style token changes

## 0.1.33

- resolved Joomla session-cookie bypass:
  - generated Apache and mod_maxcache snippets now also include real session names from Joomla's session services when available
  - fixes sites where the runtime session cookie differs from the configured `session_name` hash

## 0.1.32

- server-side login/session bypass:
  - generated Apache and mod_maxcache snippets now include Joomla frontend session cookie names derived from the site secret
  - snippet preview, status checks, and apply actions use the same effective bypass-cookie list
  - runtime bypass checks use the configured cookies plus Joomla session-cookie candidates

## 0.1.31

- prefixed language cache paths:
  - fixes duplicated language prefixes in generated paths such as `/cat/cat/llet`
  - shares language-routing detection between runtime and installer recommendations
  - adds local tests for real `/cat/`, `/esp/`, and `/ca/` URL cases
- admin and operations:
  - warns when Joomla `System - Cache` is enabled and can serve pages before MAx Cache
  - caches the admin snippet-status check briefly to avoid Admin Tools CLI shell-outs on every admin render
  - requests Joomla cache cleaning when purging MAx Cache or saving MAx Cache configuration
- invalidation and hardening:
  - purges stale static files on content/menu state changes and deletes, not only saves
  - writes static artifacts and managed `.htaccess` changes atomically
  - reports invalid exclusion regex patterns and skips them at runtime/snippet generation

## 0.1.30

- admin purge button:
  - show the `Purge MAx Cache` action whenever the plugin is active in authenticated admin pages
  - no longer require the generated server snippet to be applied before exposing the purge action
  - warn when the server snippet is not applied, outdated, or cannot be verified

## 0.1.29

- language-prefixed cache path detection:
  - detects Joomla language SEF prefixes such as `/ca/`, `/cat/`, and `/esp/`
  - recommends language-aware cache paths whenever Language Filter exposes a prefix, even with a single published language
- System Cache exclusion inheritance:
  - MAx Cache now applies `System - Cache` excluded menu items and URL patterns at runtime
  - server snippet preview/status/apply use the same effective exclusions
- admin UX:
  - inherited `System - Cache` exclusions are shown in the built-in exclusions panel
  - admin purge button remains hidden on the login screen
  - admin purge button remains available in tablet/mobile layouts through a floating fallback

## 0.1.28

- Admin Tools compatibility fix:
  - Joomla CLI calls now enable `apc.enable_cli=1` automatically when the site uses `apcu`
  - this fixes Admin Tools snippet apply/read failures on hosts where APCu is disabled for CLI
- guest session tracking warning:
  - adds a prominent warning when Joomla `Guest Session Tracking` is enabled
  - repeats the warning after `Apply snippet` so guest-cache bypasses are harder to miss

## 0.1.27

- full purge automation controls:
  - regenerate after Joomla save
  - regenerate on interval
- direct integration with Regular Labs Cache Cleaner:
  - save + integrate from the MAx Cache settings page
  - automatically add `maxcache` to Cache Cleaner custom folders
  - copy MAx Cache full-regeneration settings into Cache Cleaner
- more accurate Regular Labs detection:
  - only reports Cache Cleaner when the extension is actually installed
- admin form fixes:
  - fixed broken inline JavaScript in `Site Hosts`
  - hide full-regeneration controls when purge strategy is `Targeted`
