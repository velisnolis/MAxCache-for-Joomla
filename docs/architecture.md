# Architecture

## Why not reuse Joomla core page cache internals

Joomla core page cache stores responses as internal cache entries keyed by a hash
derived from the full URL and optional pagecache plugin inputs.

That works for Joomla-managed response caching, but not for MAx Cache, because
`mod_maxcache` needs a predictable filesystem path for a request.

## Reused from core plugin UX

The plugin keeps the admin ergonomics of `System - Cache`:

- enable / disable as a normal `system` plugin
- `browsercache`
- `exclude_menu_items`
- `exclude`

These three fields map directly to the Joomla administrator experience, and the
exclusions already saved in `System - Cache` are applied as well.

The plugin also imports the existing `pagecache` plugins and honours their exclusion
decisions and cache-key variants. That matters for sites relying on plugins like
RSForm's page cache exclusion listener.

## New MAx Cache fields

- `cache_root`: root directory for generated static files
- `path_mode`: how the plugin builds a filesystem path
- `vary_language`: create separate files per active site language
- `vary_mobile`: create separate files per mobile/desktop split. The server snippet
  asks for the `-mobile` file only when this is on: `mod_maxcache` has no fallback to
  the shared page when the mobile file does not exist
- `bypass_cookies`: requests with these cookies skip static cache delivery
- `allowed_query_params`: reserved for future query-key support; currently ignored
  because all requests with query parameters bypass static writes and generated
  snippets do not enable query variants
- `tracking_query_params`: optional; server rules serve the canonical artifact when a
  query contains only these names. PHP never writes from such requests
- `write_gzip`: write precompressed output alongside HTML
- `purge_strategy`: `targeted` (the default) purges after every change. `full` lets the site
  choose: after every change, at intervals, or through Regular Labs Cache Cleaner. The names
  come from versions before 0.1.49, when `targeted` only removed the pages of the article
- `cache_form_pages`: store pages with a Joomla form token, replacing the token
  with a placeholder the browser fills on first interaction; off by default
- `debug_headers`: add MAx Cache debug headers
- `server_snippet_mode`: choose Apache / generic mod_maxcache snippet output
- `site_hosts`: known frontend hosts for stored paths and snippet generation

## Request lifecycle

1. `onAfterRoute`
Checks whether the request is a frontend guest `GET` that is eligible for static cache.

2. Request eligibility
Reject when any of the following are true:

- logged-in user
- POST/PUT/DELETE/etc.
- active message queue
- excluded menu item
- excluded URL pattern
- bypass cookie present
- any query parameters present, even if saved in `allowed_query_params`
- response expected to be non-HTML

Cookie policy:

- bypass only on cookies that alter the server-rendered document
- do not bypass on client-side consent cookies such as `yootheme_consent`
- banner visibility should be handled by front-end JavaScript on top of the same cached HTML

3. Cache key model
Build a deterministic path instead of a Joomla hash:

`{cache_root}/{HTTP_HOST}/{language-prefix}/{normalized-sef-path}/index{mobile_suffix}{ssl_suffix}.html`

The server builds the same path from the request and only finds an exact match, so
`CachePathBuilder` names each segment the way the active snippet mode does:

| Request | `mod_maxcache` | Apache snippet |
|---|---|---|
| `/qu%C3%A8-fem` | `qu%c3%a8-fem` | `què-fem` |
| `/a,b` | `a,b` | `a,b` |
| `/a%2Cb` | `a%2cb`, never written: the page is stored as `a,b` | `a,b` |
| `/a%3Fb` | `a%3fb` | not stored |

Examples:

- `/var/cache/joomla-maxcache/www.boiraesdeveniments.com/ca/index.html`
- `/var/cache/joomla-maxcache/www.boiraesdeveniments.com/ca/coneix-nos/index.html`
- `/var/cache/joomla-maxcache/www.boiraesdeveniments.com/en/about-us/index-mobile.html`

4. `onAfterRender`
Disable dynamic gzip in-app before writing cache artifacts so the plugin stores the
canonical uncompressed HTML body.

5. `onBeforeRespond`
Recheck guest/message state and the actual HTTP response status before writing.
Ask the `pagecache` plugins a second time: some, like RSForm! Pro's, only know
the page must be excluded after it has been rendered.
Reject explicit `private`/`no-store` response directives or HTML containing a
Joomla form token (unless `cache_form_pages` replaces it); send privacy/bypass headers and remove both older plain/gzip
artifacts. Otherwise write the rendered HTML to the deterministic target path and
optionally create a gzip companion file. The safety decision and debug headers
must precede sending the response. Joomla's generic browser-cache headers are
added later by `respond()` and do not determine static write eligibility.

6. Purge hooks
Every change that visitors can see purges the whole tree. An article can be in blogs, in
modules of every page and in the dynamic content of a page builder, and nothing records
where. Up to 0.1.48 the plugin only removed the pages of the article, and the others kept
the old text until somebody purged by hand.

- `onContentCleanCache`: every model of Joomla cleans its caches after a change, also when
  it sorts a list or duplicates a module, which have no event of their own. The group says
  which extension changed. `PUBLIC_COMPONENTS` has the ones that count: looking for updates
  cleans `_system`, and backup tools clean their own, many times a day. On the site this
  event is ignored, because a visitor who rates an article also causes it.
- `onContentAfterSave`, with the lowest priority: custom fields are saved in this event,
  after the caches are cleaned. `onContentChangeState` and `onContentAfterDelete` cover
  code that does not use the models.
- `onExtensionAfterSave` and `onApplicationAfterSave`: options of components, which only
  clean `_system`, and the global configuration, written after the caches are cleaned.
- `onAfterRespond`: YOOtheme Pro writes modules, the customizer and its templates directly
  in the database, the last ones in this event. The plugin looks at the route of the
  request and at the user, who needs the permission that YOOtheme asks for (`core.edit` on
  `com_templates`): the answer to a stranger can be a redirect or the login form. Clearing the
  cache of YOOtheme counts too: it deletes images that stored pages use.

One save purges several times. Only the last purge comes after everything is written, and
purging an empty tree takes about a millisecond.

`ScheduledChanges` covers start and end dates, which have no event. The first request that
reaches Joomla after a purge writes the next date in `.next-change`, in the cache root, with
the generation of the cache: a date from another generation is looked up again. A page is
only rendered to be stored once that date is written, so a date that comes before the next
request is not lost; the first page of a new cache root writes it before being stored. The first request after that date purges. It waits until the second is
over, because Joomla still shows what ends in it. This runs in `onAfterInitialise`: Joomla
does not reach `onAfterRoute` when the address does not exist.

A purge renames what it removes into a private `.purge-*` directory inside the
cache root and deletes it from there, so visitors never write in a tree that is being
deleted. It also renews `.generation` in the cache root. A request reads it
before Joomla loads the content and again before writing, and does not store the page
if it changed.

7. Disabling and uninstalling
Stored pages do not expire, so none may outlive the plugin. Every way of disabling it in
Joomla ends in `Table\Extension`, whose `onTableAfterStore` and `onTableAfterPublish`
events reach the plugin after the change: it reads its row and purges everything if it is
disabled. Before writing a page it reads the row again, because Joomla may run a disabled
plugin while its list of plugins is cached.

The package script disables the plugin first and then calls `Uninstaller`, which removes the
cache folder, the block of `.htaccess` and the Admin Tools settings. Each step is
independent, and a failure becomes a message with what to delete by hand.

## Server role split

Joomla plugin responsibilities:

- decide eligibility
- write static artifacts
- purge them
- expose enough settings for admins

Server responsibilities:

- resolve the incoming request to the deterministic cache path
- serve the static file before PHP when present
- bypass when cookies/query-string rules say so

The plugin never rewrites `.htaccess` on save. Many Joomla sites delegate `.htaccess`
management to tooling such as Akeeba Admin Tools, so writes stay opt-in.

Admin flow:

- `Save without applying`: persist plugin settings only
- `Preview snippet`: show the exact managed block
- `Apply snippet`: explicit action only, always with confirmation and backup

The plugin compares the applied managed block hash with the newly generated snippet
hash, so the admin UI and `maxcache:status` report:

- snippet not applied
- snippet applied
- applied snippet is outdated

## Repository structure

- `pkg_maxcache/pkg_maxcache.xml`: Joomla package manifest
- `pkg_maxcache/packages/plg_system_maxcache/maxcache.xml`: plugin manifest
- `pkg_maxcache/packages/plg_system_maxcache/src/Extension/Maxcache.php`: plugin runtime
- `pkg_maxcache/packages/plg_console_maxcache/`: Joomla console companion
- `updates/pkg_maxcache.xml`: Joomla update feed

## Not implemented

- query-specific cache keys: requests with a query string are never stored
- purging only the pages that show a change
- cache warm-up beyond the top-level menu items requested by `maxcache:warm`
