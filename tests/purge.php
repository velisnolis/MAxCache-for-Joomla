<?php

declare(strict_types=1);

// Purges as the site sees them: content saved in the administrator, pages being
// rendered while a purge runs, and several processes writing during a full purge.

require_once __DIR__ . '/fixtures/joomla-runtime.php';

use Joomla\CMS\Event\Application\AfterRouteEvent;
use Joomla\CMS\Event\Application\BeforeRespondEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use MaxcacheTests\Application;
use MaxcacheTests\Database;
use MaxcacheTests\Identity;
use MaxcacheTests\Input;
use Vendor\Plugin\Console\Maxcache\Support\MaxcacheState;
use Vendor\Plugin\System\Maxcache\Extension\Maxcache;
use Vendor\Plugin\System\Maxcache\Support\AtomicFileWriter;
use Vendor\Plugin\System\Maxcache\Support\CacheOperations;
use Vendor\Plugin\System\Maxcache\Support\CachePathBuilder;
use Vendor\Plugin\System\Maxcache\Support\DirectoryOperations;

define('_JEXEC', 1);
define('JPATH_ROOT', sys_get_temp_dir() . '/maxcache-purge-' . bin2hex(random_bytes(8)));
define('JPATH_ADMINISTRATOR', JPATH_ROOT . '/administrator');
define('JPATH_CACHE', JPATH_ROOT . '/administrator/cache');
const CACHE_ROOT = JPATH_ROOT . '/maxcache';
mkdir(JPATH_CACHE, 0700, true);
$parent = getmypid();
register_shutdown_function(static function () use ($parent): void {
    if (getmypid() === $parent) {
        DirectoryOperations::delete(JPATH_ROOT);
    }
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'Vendor\\Plugin\\System\\Maxcache\\';
    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../pkg_maxcache/packages/plg_system_maxcache/src/'
            . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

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

function plugin(string $client, string $request = '/', array $params = []): array
{
    Uri::$request = $request;
    $app = new Application($client, new Input([], $request), new Identity());
    Factory::$application = $app;
    $plugin = new Maxcache(['params' => $params + ['cache_root' => CACHE_ROOT, 'site_hosts' => 'example.test', 'debug_headers' => 1]]);
    $plugin->setApplication($app);
    $plugin->setDispatcher(new class {
        public function dispatch(string $name, object $event): object { return $event; }
    });

    return [$plugin, $app];
}

/** The artifact the writer creates for a public URL. */
function store(string $path, string $mode = 'mod_maxcache'): string
{
    $file = CachePathBuilder::build(['cache_root' => CACHE_ROOT, 'host' => 'example.test', 'request_path' => $path,
        'scheme' => 'https', 'vary_language' => 1, 'language_sefs' => ['ca', 'es'], 'snippet_mode' => $mode]);
    DirectoryOperations::ensurePublicCache(\dirname($file));
    AtomicFileWriter::write($file, 'old');

    return $file;
}

/** @return string[] URLs whose stored page survives the save. */
function survivors(array $urls, string $context, array $item, array $params = []): array
{
    CacheOperations::purge(CACHE_ROOT);
    $files = array_combine($urls, array_map(static fn (string $url): string => store($url, $params['server_snippet_mode'] ?? 'mod_maxcache'), $urls));
    [$plugin] = plugin('administrator', '/administrator/index.php', $params);
    $plugin->onContentAfterSave(new AfterSaveEvent('onContentAfterSave', ['context' => $context, 'subject' => (object) $item]));
    clearstatcache();

    return array_keys(array_filter($files, 'is_file'));
}

mkdir(CACHE_ROOT);
$languages = [['sef' => 'ca'], ['sef' => 'es']];
$article = ['id' => 42, 'catid' => 3, 'alias' => 'hola-mon', 'language' => '*'];

// Single language, SEF paths with and without ids, and the .html suffix.
Factory::$tables = ['#__languages' => [['sef' => 'ca']], '#__menu' => [], '#__extensions' => [['enabled' => 1]]];
check('saving an article purges it wherever its category is published', ['/', '/noticies', '/noticies/hola-mon-2'],
    survivors(['/', '/noticies', '/noticies/hola-mon', '/noticies/42-hola-mon', '/noticies/hola-mon.html',
        '/index.php/noticies/hola-mon', '/noticies/hola-mon-2'], 'com_content.article', $article));

// The menu item of an article has its own path, usually different from the alias.
Factory::$tables['#__menu'] = [['path' => 'empresa/qui-som', 'home' => 0]];
check('saving an article purges the menu items that show it', ['/', '/qui-som', '/empresa'],
    survivors(['/', '/qui-som', '/empresa', '/empresa/qui-som', '/empresa/qui-som.html', '/index.php/empresa/qui-som'],
        'com_content.article', $article));

// Multilingual: the menu path never carries the language prefix.
Factory::$tables['#__languages'] = $languages;
check('saving an article purges it under every language prefix', ['/ca', '/es', '/ca/empresa'],
    survivors(['/ca', '/es', '/ca/empresa', '/ca/empresa/qui-som', '/es/empresa/qui-som', '/ca/bloc/hola-mon', '/index.php/ca/bloc/hola-mon'],
        'com_content.article', $article));

// An article shown by a home menu item lives at / or /<language>.
Factory::$tables['#__menu'] = [['path' => 'inici', 'home' => 1]];
check('saving the home article purges the home pages and nothing below them', ['/contacte', '/ca/contacte'],
    survivors(['/', '/ca', '/es', '/index.php/es', '/contacte', '/ca/contacte'], 'com_content.article', $article));

// The front-end editor saves the same article under another context.
Factory::$tables['#__menu'] = [];
check('saving an article from the front end purges it too', ['/ca/bloc'],
    survivors(['/ca/bloc', '/ca/bloc/hola-mon'], 'com_content.form', $article));

// Accented aliases: the browser encodes them, the administrator has them as text.
Factory::$tables['#__menu'] = [['path' => 'què fem/d’instal·lacions', 'home' => 0]];
foreach (['mod_maxcache', 'apache'] as $mode) {
    check($mode . ': saving an article with accents purges its page', ['/ca/qu%C3%A8%20fem', '/ca/formaci%C3%B3-2'],
        survivors(['/ca/qu%C3%A8%20fem', '/ca/qu%C3%A8%20fem/d%E2%80%99instal%C2%B7lacions', '/ca/bloc/formaci%C3%B3', '/ca/bloc/42-formaci%C3%B3.html', '/ca/formaci%C3%B3-2'],
            'com_content.article', ['alias' => 'formació'] + $article, ['server_snippet_mode' => $mode]));
    // The visit itself, as the plugin receives it.
    CacheOperations::purge(CACHE_ROOT);
    Factory::$tables['#__menu'] = [];
    [$visitor, $app] = plugin('site', '/bloc/formaci%C3%B3', ['server_snippet_mode' => $mode]);
    $visitor->onAfterRoute(new AfterRouteEvent('onAfterRoute', ['subject' => $app]));
    $app->body = '<html>text</html>';
    $visitor->onBeforeRespond(new BeforeRespondEvent('onBeforeRespond', ['subject' => $app]));
    check($mode . ': a visit stores the page where the server looks for it', true,
        is_file(CACHE_ROOT . '/example.test/bloc/' . ($mode === 'apache' ? 'formació' : 'formaci%c3%b3') . '/index-https.html'));
    Factory::$tables['#__menu'] = [['path' => 'què fem/d’instal·lacions', 'home' => 0]];
}

// Changing the snippet mode must not leave a page that comes back later.
CacheOperations::purge(CACHE_ROOT);
$files = [store('/bloc/formaci%C3%B3', 'apache'), store('/bloc/formaci%C3%B3', 'mod_maxcache')];
[$editor] = plugin('administrator');
$editor->onContentAfterSave(new AfterSaveEvent('onContentAfterSave', ['context' => 'com_content.article', 'subject' => (object) (['alias' => 'formació'] + $article)]));
check('a purge covers the names of both server modes', [false, false], array_map('is_file', $files));

// Joomla would hand its stored copy of the old structured data to the next page.
Factory::$cleanedCacheGroups = [];
survivors([], 'com_content.article', $article);
check('saving an article renews the structured data Joomla keeps', ['clean schemaorg'], Factory::$cleanedCacheGroups);

// Updating removes the page of /index.php that older versions stored, and only that one.
eval('namespace Joomla\\CMS\\Installer; class InstallerScript {}');
require __DIR__ . '/../pkg_maxcache/script.php';
CacheOperations::purge(CACHE_ROOT);
foreach (['', '/index.php', '/sub/index.php', '/index.php/ca', '/contacte'] as $path) {
    mkdir(CACHE_ROOT . '/example.test' . $path, 0755, true);
    touch(CACHE_ROOT . '/example.test' . $path . '/index-https.html');
}
touch(CACHE_ROOT . '/example.test/index.php/index-mobile-https.html_gzip');
check('updating deletes the stored copies of /index.php', 3, \Pkg_MaxcacheInstallerScript::deleteUnservedPages(CACHE_ROOT));
check('updating keeps the other pages', [true, true, true, false], array_map(
    static fn (string $path): bool => is_file(CACHE_ROOT . '/example.test' . $path . '/index-https.html'),
    ['', '/index.php/ca', '/contacte', '/index.php']
));
check('updating without a cache root deletes nothing', 0, \Pkg_MaxcacheInstallerScript::deleteUnservedPages(''));

// Versions before 0.1.46 encoded names in a way no server looks for.
CacheOperations::purge(CACHE_ROOT);
$names = ['qu%C3%A8-fem', 'qu%C3%A8-fem/web', 'a%2Cb', 'a%27b', 'formaci%c3%b3', 'bon%20dia', 'què-fem', 'web', 'C3'];
foreach ($names as $name) {
    mkdir(CACHE_ROOT . '/example.test/' . $name, 0755, true);
    touch(CACHE_ROOT . '/example.test/' . $name . '/index-https.html');
}
// A cache root shared with other content by mistake.
touch(CACHE_ROOT . '/example.test/qu%C3%A8-fem/foto.jpg');
check('updating deletes the pages stored under names of earlier versions', 4, \Pkg_MaxcacheInstallerScript::deleteUnservedPages(CACHE_ROOT));
check('updating only deletes stored pages', true, is_file(CACHE_ROOT . '/example.test/qu%C3%A8-fem/foto.jpg'));
unlink(CACHE_ROOT . '/example.test/qu%C3%A8-fem/foto.jpg');
\Pkg_MaxcacheInstallerScript::deleteUnservedPages(CACHE_ROOT);
check('updating leaves only names the server looks for', ['formaci%c3%b3', 'bon%20dia', 'què-fem', 'web', 'C3'],
    array_values(array_filter($names, static fn (string $name): bool => is_dir(CACHE_ROOT . '/example.test/' . $name))));

// Menu items.
Factory::$tables['#__menu'] = [];
check('saving a menu item purges its page and its children', ['/ca', '/ca/contacte'],
    survivors(['/ca', '/ca/contacte', '/ca/serveis', '/ca/serveis/web', '/ca/serveis.html'], 'com_menus.item',
        ['id' => 7, 'path' => 'serveis', 'alias' => 'serveis', 'home' => 0]));
check('saving a home menu item purges everything', [],
    survivors(['/', '/ca', '/ca/contacte'], 'com_menus.item', ['id' => 1, 'path' => 'inici', 'alias' => 'inici', 'home' => 1]));
check('other content types purge nothing', ['/ca'],
    survivors(['/ca'], 'com_users.user', ['id' => 1, 'alias' => 'ca']));

// maxcache:warm looks for the file that a visit stores.
foreach (['MaxcacheState', 'WarmPlanner'] as $class) {
    require_once __DIR__ . '/../pkg_maxcache/packages/plg_console_maxcache/src/Support/' . $class . '.php';
}
foreach (['mod_maxcache', 'apache'] as $mode) {
    $tables = Factory::$tables;
    Factory::$tables = ['#__languages' => [['sef' => 'ca'], ['sef' => 'es']], '#__extensions' => [['enabled' => 1,
        'params' => json_encode(['cache_root' => CACHE_ROOT, 'vary_language' => 1, 'server_snippet_mode' => $mode])]]];
    check('the console finds the stored page of an address with accents: ' . $mode, store('/ca/formaci%C3%B3', $mode),
        (new MaxcacheState(new Database()))->artifactPath('https://example.test/ca/formaci%C3%B3'));
    Factory::$tables = $tables;
}

// A failing purge must not turn a saved article into an error page.
if (\function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    $file = store('/bloqueig/hola-mon');
    chmod(CACHE_ROOT, 0500);
    [$plugin, $app] = plugin('administrator');
    $plugin->onContentAfterSave(new AfterSaveEvent('onContentAfterSave', ['context' => 'com_content.article', 'subject' => (object) $article]));
    chmod(CACHE_ROOT, 0755);
    check('a failed purge warns the editor', 'warning', $app->messages[0][1] ?? null);
    check('a failed purge keeps the stored page', true, is_file($file));
}

// A page rendered from content read before a purge must not be stored after it.
foreach ([
    'full purge' => static fn () => CacheOperations::purge(CACHE_ROOT),
    'targeted purge' => static function () use ($article): void {
        [$editor] = plugin('administrator');
        $editor->onContentAfterSave(new AfterSaveEvent('onContentAfterSave', ['context' => 'com_content.article', 'subject' => (object) $article]));
    },
    'no purge' => static fn () => null,
] as $label => $purge) {
    CacheOperations::purge(CACHE_ROOT);
    [$visitor, $app] = plugin('site', '/bloc/hola-mon');
    $visitor->onAfterRoute(new AfterRouteEvent('onAfterRoute', ['subject' => $app]));
    $purge();
    Uri::$request = '/bloc/hola-mon';
    Factory::$application = $app;
    $app->body = '<html>old content</html>';
    $visitor->onBeforeRespond(new BeforeRespondEvent('onBeforeRespond', ['subject' => $app]));
    check($label . ' during a render decides whether the page is stored', $label === 'no purge',
        is_file(CACHE_ROOT . '/example.test/bloc/hola-mon/index-https.html'));
}

// Visitors keep writing pages while the purge runs.
if (\function_exists('pcntl_fork')) {
    $end = microtime(true) + 2;
    $children = [];

    for ($worker = 0; $worker < 3; ++$worker) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            while (microtime(true) < $end) {
                $directory = CACHE_ROOT . '/example.test/p' . random_int(0, 200);

                if (DirectoryOperations::ensurePublicCache($directory)) {
                    AtomicFileWriter::write($directory . '/index-https.html', str_repeat('x', 20000));
                }

                usleep(1000);
            }

            exit(0);
        }

        $children[] = $pid;
    }

    $purges = 0;
    $errors = [];

    while (microtime(true) < $end) {
        try {
            CacheOperations::purge(CACHE_ROOT);
            ++$purges;
        } catch (\Throwable $exception) {
            $errors[] = $exception->getMessage();
        }

        usleep(50000);
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    check('a full purge survives concurrent writers', [], array_slice($errors, 0, 3));
    check('the concurrent purge check really ran', true, $purges > 5);
    CacheOperations::purge(CACHE_ROOT);
    check('nothing is left after the last purge', 0, CacheOperations::stats(CACHE_ROOT)['files']);
    check('no temporary directories are left after concurrent purges', [], glob(CACHE_ROOT . '/.purge-*'));
} else {
    echo "Concurrent purge check: SKIPPED (pcntl not available)\n";
}

echo 'Purge tests: ' . $assertions . " assertions\n";
if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
