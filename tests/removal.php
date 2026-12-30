<?php

declare(strict_types=1);

// Disabling and uninstalling: the server answers with the stored pages without asking
// Joomla, so none may be left behind once nobody renews them.

require_once __DIR__ . '/fixtures/joomla-runtime.php';

use Joomla\CMS\Event\Application\AfterRouteEvent;
use Joomla\CMS\Event\Application\BeforeRespondEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Table\Content;
use Joomla\CMS\Table\Extension;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use MaxcacheTests\Application;
use MaxcacheTests\Identity;
use MaxcacheTests\Input;
use Vendor\Plugin\System\Maxcache\Extension\Maxcache;
use Vendor\Plugin\System\Maxcache\Support\AtomicFileWriter;
use Vendor\Plugin\System\Maxcache\Support\DirectoryOperations;
use Vendor\Plugin\System\Maxcache\Support\HtaccessManager;
use Vendor\Plugin\System\Maxcache\Support\SnippetBuilder;

define('_JEXEC', 1);
define('JPATH_ROOT', sys_get_temp_dir() . '/maxcache-removal-' . bin2hex(random_bytes(8)) . '/site');
define('JPATH_ADMINISTRATOR', JPATH_ROOT . '/administrator');
define('JPATH_CACHE', JPATH_ROOT . '/administrator/cache');
const CACHE_ROOT = JPATH_ROOT . '/maxcache';
const PAGE = CACHE_ROOT . '/example.test/contacte/index-https.html';
const HTACCESS = JPATH_ROOT . '/.htaccess';
mkdir(JPATH_CACHE, 0700, true);
register_shutdown_function(static fn () => DirectoryOperations::delete(\dirname(JPATH_ROOT)));

spl_autoload_register(static function (string $class): void {
    $prefix = 'Vendor\\Plugin\\System\\Maxcache\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../pkg_maxcache/packages/plg_system_maxcache/src/'
            . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
eval('namespace Joomla\\CMS\\Installer; class InstallerScript {}');
require __DIR__ . '/../pkg_maxcache/script.php';

$failures = [];
$assertions = 0;

function check(string $label, mixed $expected, mixed $actual): void
{
    global $failures, $assertions;
    ++$assertions;
    if ($expected !== $actual) {
        $failures[] = $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
    }
}

/** The plugin as Joomla loaded it when the request started, still enabled. */
function plugin(string $client, array $params = []): array
{
    Uri::$request = '/contacte';
    $app = new Application($client, new Input([], '/contacte'), new Identity());
    Factory::$application = $app;
    $plugin = new Maxcache(['params' => $params + ['cache_root' => CACHE_ROOT, 'site_hosts' => 'example.test', 'debug_headers' => 1]]);
    $plugin->setApplication($app);
    $plugin->setDispatcher(new class {
        public function dispatch(string $name, object $event): object { return $event; }
    });

    return [$plugin, $app];
}

function storedPage(): void
{
    DirectoryOperations::ensurePublicCache(\dirname(PAGE));
    AtomicFileWriter::write(PAGE, 'stored');
}

/** The row of the plugin after the change. */
function inDatabase(int $enabled, array $params = ['cache_root' => CACHE_ROOT]): void
{
    Factory::$tables = ['#__extensions' => [['enabled' => $enabled, 'params' => json_encode($params)]]];
}

/** @return array{bool, ?string, bool} Whether the page is still served, the type of the message shown, and whether it names the folder. */
function tableEvent(string $name, object $table, int $enabled, array $params = []): array
{
    storedPage();
    inDatabase($enabled);
    [$plugin, $app] = plugin('administrator', $params);
    $method = Maxcache::getSubscribedEvents()[$name] ?? null;
    if ($method !== null) {
        $plugin->{$method}(new Event($name, ['subject' => $table]));
    }
    clearstatcache();

    return [is_file(PAGE), $app->messages[0][1] ?? null, str_contains($app->messages[0][0] ?? '', 'pages that MAx Cache stored in ' . JPATH_ROOT)];
}

// The plugin form, the extension manager and the console store the row; the list of plugins publishes it.
foreach (['onTableAfterStore', 'onTableAfterPublish'] as $name) {
    check($name . ': disabling the plugin deletes the stored pages', [false, 'message', false], tableEvent($name, new Extension(), 0));
    check($name . ': other changes of extensions keep them', [true, null, false], tableEvent($name, new Extension(), 1));
    check($name . ': other tables are not looked at', [true, null, false], tableEvent($name, new Content(), 0));
}

check('disabling with an unsafe cache root says that the pages may still be there, and where', [true, 'error', true],
    tableEvent('onTableAfterStore', new Extension(), 0, ['cache_root' => JPATH_ROOT]));

// Joomla can keep running a disabled plugin while its list of plugins is cached.
foreach ([1 => true, 0 => false] as $enabled => $stored) {
    DirectoryOperations::delete(CACHE_ROOT);
    mkdir(CACHE_ROOT);
    inDatabase($enabled);
    [$visitor, $app] = plugin('site');
    $visitor->onAfterRoute(new AfterRouteEvent('onAfterRoute', ['subject' => $app]));
    $visitor->onBeforeRespond(new BeforeRespondEvent('onBeforeRespond', ['subject' => $app]));
    check('a visit stores its page only while the plugin is enabled: ' . $enabled, $stored, is_file(PAGE));
}

/** @return array{bool, array} The result of the script and the messages shown. */
function uninstall(array $params = ['cache_root' => CACHE_ROOT]): array
{
    inDatabase(1, $params);
    Factory::$executed = [];
    [, $app] = plugin('administrator');
    $result = (new \Pkg_MaxcacheInstallerScript())->uninstall(null);
    clearstatcache();

    return [$result, $app->messages];
}

$snippet = "<IfModule maxcache_module>\n    MaxCache On\n</IfModule>";
$rules = "# mine\n\n\n\nRewriteEngine On\n";

storedPage();
file_put_contents(HTACCESS, $rules);
HtaccessManager::applySnippet($snippet);
check('the block was applied', true, str_contains(file_get_contents(HTACCESS), HtaccessManager::BEGIN_MARKER));
check('uninstalling reports nothing to finish by hand', [true, []], uninstall());
check('uninstalling gives back the same .htaccess', $rules, file_get_contents(HTACCESS));
check('uninstalling deletes the stored pages and their folder', false, file_exists(CACHE_ROOT));
check('uninstalling disables the plugin first, so that no visit stores a page', ['#__extensions'], Factory::$executed);

$block = HtaccessManager::buildManagedBlock($snippet);
foreach ([
    'at the start' => [$block . "\n\n# after\n", "# after\n"],
    'in the middle' => ["# before\n\n" . $block . "\n\n# after\n", "# before\n\n# after\n"],
    'twice' => ["# before\n" . $block . "\n" . $block . "\n", "# before\n"],
    'with Windows line endings' => ["# before\r\n\r\n" . str_replace("\n", "\r\n", $block) . "\r\n", "# before\r\n"],
    'absent' => [$rules, $rules],
] as $case => [$before, $after]) {
    file_put_contents(HTACCESS, $before);
    check('uninstalling with the block ' . $case, [[true, []], $after], [uninstall(), file_get_contents(HTACCESS)]);
}

// Apache applies its rules in order. Below the one of Joomla for clean URLs, those of MAx Cache
// only see /index.php; above the redirects of the site, they would answer before them.
$apache = SnippetBuilder::buildApacheSnippet(['cache_root' => CACHE_ROOT]);
$joomla = <<<'APACHE'
# If the requested path and file is not /index.php and the request
# has not already been internally rewritten to the index.php script
RewriteCond %{REQUEST_URI} !^/index\.php
# and the requested path and file doesn't directly match a physical file
RewriteCond %{REQUEST_FILENAME} !-f

RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule .* index.php [L]
APACHE . "\n";
$above = <<<'APACHE'
# Joomla
RewriteCond %{QUERY_STRING} GLOBALS(=|\[|\%[0-9A-Z]{0,2})
RewriteRule .* index.php [F]
RewriteRule ^old$ /index.php?id=3 [R=301,L]
RewriteRule ^short$ index.php?id=3 [L]
RewriteCond %{HTTPS} off
RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
RewriteRule .* api/index.php [L]
APACHE . "\n";
$below = "\n# RewriteRule .* index.php [L]\nRewriteRule \"^(.*)\\.css\" \"$1\\.css\\.gz\" [QSA]\n";

foreach ([
    'the rules of Joomla' => [$above, $joomla . $below],
    'the rules of Joomla after a blank line' => [$above . "\n", $joomla],
    'indented rules in a container' => [$above . "<IfModule mod_rewrite.c>\n", preg_replace('/^(?=.)/m', "\t", $joomla) . "</IfModule>\n"],
    'the block of another program' => ["# BEGIN other\n" . $above . "# END other\n", $joomla],
    'Windows line endings' => [str_replace("\n", "\r\n", $above), str_replace("\n", "\r\n", $joomla . $below)],
    'a condition in two lines' => [$above, "RewriteCond %{REQUEST_FILENAME} \\\n    !-f\nRewriteRule ^(.*)$ /index.php [QSA,L]"],
    'nothing but the rules' => ['', $joomla],
    'no rule for clean URLs' => [$above . "# RewriteRule .* index.php [L]\n", ''],
] as $case => [$first, $last]) {
    file_put_contents(HTACCESS, $first . $last);
    HtaccessManager::applySnippet($apache);
    $applied = (string) file_get_contents(HTACCESS);
    [$before, $after] = explode(HtaccessManager::buildManagedBlock($apache), $applied) + [1 => 'no block'];
    check("Apache rules, $case: they go between the redirects and Joomla", [trim($first), trim($last)], [trim($before), trim($after)]);
    HtaccessManager::applySnippet($apache);
    check("Apache rules, $case: applying them again changes nothing", $applied, file_get_contents(HTACCESS));
    uninstall();
    check("Apache rules, $case: uninstalling gives back the same .htaccess", $first . $last, file_get_contents(HTACCESS));
}

foreach (['Apache' => $apache, 'mod_maxcache' => $snippet] as $mode => $old) {
    file_put_contents(HTACCESS, $above . $joomla . "\n" . HtaccessManager::buildManagedBlock($old) . "\n");
    HtaccessManager::applySnippet($apache);
    $contents = (string) file_get_contents(HTACCESS);
    check("Apache rules: a $mode block below Joomla is moved", [$above, "\n" . $joomla], explode("\n" . HtaccessManager::buildManagedBlock($apache), $contents));
}
file_put_contents(HTACCESS, HtaccessManager::buildManagedBlock($apache . "\n# old") . "\n\n" . $above . $joomla);
HtaccessManager::applySnippet($apache);
check('Apache rules: a block that somebody put higher stays there', HtaccessManager::buildManagedBlock($apache) . "\n\n" . $above . $joomla, file_get_contents(HTACCESS));
file_put_contents(HTACCESS, $above . $joomla);
HtaccessManager::applySnippet($snippet);
check('the block of mod_maxcache still goes at the end', $above . $joomla . "\n" . HtaccessManager::buildManagedBlock($snippet) . "\n", file_get_contents(HTACCESS));

/** State shown for a block below the rule of Joomla. */
function stateBelow(string $snippet, bool $cleanUrls): string
{
    global $above, $joomla;
    file_put_contents(HTACCESS, $above . $joomla . HtaccessManager::buildManagedBlock($snippet));
    Factory::$application = new Application('administrator', new Input([], '/'), new Identity(), ['sef_rewrite' => $cleanUrls]);

    return HtaccessManager::getStatus($snippet)['state'];
}
check('Apache rules below Joomla are not reported as applied', 'outdated', stateBelow($apache, true));
check('without clean URLs their place does not matter', 'applied', stateBelow($apache, false));
check('nor does it for mod_maxcache', 'applied', stateBelow($snippet, true));

unlink(HTACCESS);
check('uninstalling without .htaccess', [true, []], uninstall());
check('uninstalling does not create one', false, file_exists(HTACCESS));

// Joomla goes on with the uninstall whatever happens here: say what is left.
storedPage();
file_put_contents(HTACCESS, $rules . "\n" . $block . "\n");
$backups = JPATH_ADMINISTRATOR . '/maxcache-backups';
DirectoryOperations::delete($backups);
file_put_contents($backups, 'not a directory');
[$result, $messages] = uninstall();
unlink($backups);
check('a block that cannot be removed is reported', [true, ['warning']], [$result, array_column($messages, 1)]);
check('the message names the lines to delete', true, str_contains($messages[0][0] ?? '', HtaccessManager::BEGIN_MARKER));
check('the pages are deleted anyway', false, file_exists(PAGE));

// The purge only takes the pages out of the public folders: here they cannot be deleted afterwards.
if (\function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    storedPage();
    file_put_contents(HTACCESS, $rules);
    chmod(\dirname(PAGE), 0500);
    [$result, $messages] = uninstall();
    check('pages that cannot be deleted are reported', [true, ['warning'], true],
        [$result, array_column($messages, 1), str_contains($messages[0][0] ?? '', CACHE_ROOT)]);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CACHE_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        chmod((string) $item, 0700);
    }
}

// A mistaken cache root must not take the site with it, neither here nor by hand.
foreach (['the site' => JPATH_ROOT, 'a folder above the site' => \dirname(JPATH_ROOT)] as $case => $root) {
    file_put_contents(HTACCESS, $rules);
    [$result, $messages] = uninstall(['cache_root' => $root]);
    check('uninstalling refuses to delete ' . $case, [true, ['warning'], true], [$result, array_column($messages, 1), is_file(HTACCESS)]);
    check('the message does not ask to empty ' . $case, [true, false],
        [str_contains($messages[0][0] ?? '', 'pages that MAx Cache stored in ' . $root), str_contains($messages[0][0] ?? '', 'contents')]);
}

// Sites that disabled an earlier version keep serving its pages until they are deleted.
foreach ([0 => false, 1 => true] as $enabled => $kept) {
    storedPage();
    inDatabase($enabled);
    plugin('administrator');
    (new \Pkg_MaxcacheInstallerScript())->postflight('update', null);
    clearstatcache();
    check('updating keeps the stored pages only if the plugin is enabled: ' . $enabled, $kept, is_file(PAGE));
}

// Clearing the cache of Joomla deletes what is in administrator/cache, where versions before 0.1.50 kept the backups.
$old = JPATH_CACHE . '/maxcache-backups';

/** @return array{array, array<string, string>, array<string, string>, bool} Messages, and the files in the new folder and in the old one. */
function updated(string $type = 'update'): array
{
    global $old, $backups;
    inDatabase(1);
    [, $app] = plugin('administrator');
    (new \Pkg_MaxcacheInstallerScript())->postflight($type, null);
    clearstatcache();
    $read = static fn (string $folder): array => array_map('file_get_contents', array_combine(array_map('basename', glob($folder . '/*')), glob($folder . '/*')));

    return [array_column($app->messages, 1), $read($backups), $read($old), is_dir($old)];
}

DirectoryOperations::delete($backups);
check('updating without backups creates no folder', [[[], [], [], false], false], [updated(), is_dir($backups)]);

file_put_contents(HTACCESS, $rules);
HtaccessManager::applySnippet($snippet);
$copies = array_map('file_get_contents', glob($backups . '/htaccess.*.bak'));
check('applying the block keeps a copy outside the cache of Joomla', [[$rules], false], [$copies, file_exists($old)]);

DirectoryOperations::delete($backups);
mkdir($old);
check('updating removes an empty folder of backups', [[[], [], [], false], false], [updated(), is_dir($backups)]);

mkdir($old);
file_put_contents($old . '/htaccess.1.bak', 'one');
file_put_contents($old . '/by-hand.tgz', 'two');
touch($old . '/by-hand.tgz', 1_000_000_000);
check('updating moves the backups and whatever is with them', [[], ['by-hand.tgz' => 'two', 'htaccess.1.bak' => 'one'], [], false], updated());
check('they keep their date', 1_000_000_000, filemtime($backups . '/by-hand.tgz'));
check('their folder is private', 0, fileperms($backups) & 0007);
check('Apache is told not to serve them', "Require all denied\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteRule ^ - [F]\n</IfModule>\n", @file_get_contents($backups . '/.htaccess'));

mkdir($old);
file_put_contents($old . '/htaccess.1.bak', 'another');
file_put_contents($old . '/htaccess.2.bak', 'three');
check('a backup is never overwritten, and the one left is reported',
    [['warning'], ['by-hand.tgz' => 'two', 'htaccess.1.bak' => 'one', 'htaccess.2.bak' => 'three'], ['htaccess.1.bak' => 'another'], true], updated());

DirectoryOperations::delete($backups);
file_put_contents($backups, 'not a directory');
[$messages, , $left] = updated();
check('backups that cannot be moved stay where they were', [['warning'], ['htaccess.1.bak' => 'another']], [$messages, $left]);
unlink($backups);
check('a new installation does not look for them', [[], [], ['htaccess.1.bak' => 'another'], true], updated('install'));

echo 'Removal tests: ' . $assertions . " assertions\n";
if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
