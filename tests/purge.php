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
use Joomla\Event\Event;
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

function plugin(string $client, string $request = '/', array $params = [], array $input = [], ?Identity $user = null): array
{
    Uri::$request = $request;
    $_SERVER['REQUEST_TIME'] = time();
    $app = new Application($client, new Input($input, $request), $user ?? new Identity());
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

/** Calls the plugin as Joomla does, through the events it subscribes to. */
function dispatch(Maxcache $plugin, Event $event): void
{
    $listener = Maxcache::getSubscribedEvents()[$event->name];
    $plugin->{((array) $listener)[0]}($event);
}

/** Whether the stored pages are gone after an event. */
function purges(Event $event, string $client = 'administrator', array $params = [], array $input = [], int $status = 200, ?Identity $user = null): bool
{
    CacheOperations::purge(CACHE_ROOT);
    $files = [store('/'), store('/ca/noticies/hola-mon')];
    [$plugin, $app] = plugin($client, '/administrator/index.php', $params, $input, $user);
    $app->statusCode = $status;
    dispatch($plugin, $event);
    clearstatcache();
    $left = count(array_filter($files, 'is_file'));
    check($event->name . ' purges all or nothing', true, $left === 0 || $left === count($files));

    return $left === 0;
}

function saved(string $context, string $event = 'onContentAfterSave'): AfterSaveEvent
{
    return new AfterSaveEvent($event, ['context' => $context, 'subject' => (object) ['id' => 42, 'alias' => 'hola-mon']]);
}

function cleaned(string $group): Event
{
    return new Event('onContentCleanCache', ['defaultgroup' => $group]);
}

mkdir(CACHE_ROOT);
Factory::$tables = ['#__languages' => [['sef' => 'ca'], ['sef' => 'es']], '#__menu' => [], '#__extensions' => [['enabled' => 1]]];

// What visitors can see. An article can be in any page: blogs, modules, a page builder.
foreach (['com_content.article', 'com_content.form', 'com_categories.category', 'com_menus.item', 'com_menus.menu', 'com_tags.tag', 'com_contact.contact', 'com_fields.field'] as $context) {
    check('saving ' . $context . ' purges', true, purges(saved($context)));
}
check('saving an article on the site purges', true, purges(saved('com_content.form'), 'site'));
foreach (['com_modules.module', 'com_templates.style', 'com_config.component', 'com_plugins.plugin', 'com_languages.language'] as $context) {
    check('saving ' . $context . ' purges', true, purges(saved($context, 'onExtensionAfterSave')));
}
foreach (['onContentChangeState', 'onContentAfterDelete'] as $name) {
    check($name . ' of an article purges', true, purges(new Event($name, ['context' => 'com_content.article'])));
}
check('saving the global configuration purges', true, purges(new Event('onApplicationAfterSave')));
// Sorting a list and duplicating a module only clean the caches of Joomla.
foreach (['com_content', 'com_content.article', 'com_modules', 'mod_articles_latest', 'com_menus', 'com_templates'] as $group) {
    check('cleaning the group ' . $group . ' purges', true, purges(cleaned($group)));
}

// What they cannot see, and what happens in the background.
foreach (['com_users.user', 'com_scheduler.task', ''] as $context) {
    check('saving ' . $context . ' purges nothing', false, purges(saved($context)));
}
foreach (['_system' => 'looking for updates', 'com_akeebabackup' => 'a backup', 'com_users' => 'a user', 'com_users.user' => 'a field of the users'] as $group => $case) {
    check('the cache cleaned by ' . $case . ' purges nothing', false, purges(cleaned($group)));
}
check('a visitor who rates an article purges nothing', false, purges(cleaned('com_content'), 'site'));

// YOOtheme writes in the database without the models of Joomla.
$designer = new Identity(false, ['core.edit:com_templates']);
$yootheme = static fn (string $route, string $method = 'POST', int $status = 200, string $option = 'com_ajax', ?Identity $user = null, string $client = 'administrator'): bool
    => purges(new Event('onAfterRespond'), $client, [], ['option' => $option, 'p' => $route, 'method' => $method], $status, $user ?? $designer);
foreach (['customizer', 'module', 'builder/template', 'builder/template/reorder', 'theme/style', 'cache/clear'] as $route) {
    check('YOOtheme: ' . $route . ' purges', true, $yootheme($route));
}
check('YOOtheme: deleting a template purges', true, $yootheme('builder/template', 'DELETE'));
check('YOOtheme: opening the customizer purges nothing', false, $yootheme('customizer', 'GET'));
check('YOOtheme: a refused save purges nothing', false, $yootheme('customizer', 'POST', 403));
check('YOOtheme: the preview of the builder purges nothing', false, $yootheme('builder/encode'));
check('YOOtheme: another component purges nothing', false, $yootheme('customizer', 'POST', 200, 'com_content'));
// Strangers get a redirect or the login form, which are not errors, and any answer without YOOtheme.
foreach (['a stranger' => new Identity(), 'a user who cannot edit templates' => new Identity(false, ['core.login.admin'])] as $who => $user) {
    foreach (['site', 'administrator'] as $client) {
        foreach ([200, 303] as $status) {
            check("YOOtheme: $who purges nothing in the $client, $status", false, $yootheme('customizer', 'POST', $status, 'com_ajax', $user, $client));
        }
    }
}

// The strategy decides whether changes purge.
$module = saved('com_modules.module', 'onExtensionAfterSave');
check('full strategy: purges on save by default', true, purges($module, 'administrator', ['purge_strategy' => 'full']));
check('full strategy: not when it is off', false, purges($module, 'administrator', ['purge_strategy' => 'full', 'full_regenerate_on_save' => 0]));

// The visit itself, as the plugin receives it.
foreach (['mod_maxcache', 'apache'] as $mode) {
    CacheOperations::purge(CACHE_ROOT);
    [$visitor, $app] = plugin('site', '/bloc/formaci%C3%B3', ['server_snippet_mode' => $mode]);
    $visitor->onAfterRoute(new AfterRouteEvent('onAfterRoute', ['subject' => $app]));
    $app->body = '<html>text</html>';
    $visitor->onBeforeRespond(new BeforeRespondEvent('onBeforeRespond', ['subject' => $app]));
    check($mode . ': a visit stores the page where the server looks for it', true,
        is_file(CACHE_ROOT . '/example.test/bloc/' . ($mode === 'apache' ? 'formació' : 'formaci%c3%b3') . '/index-https.html'));
}

// Start and end dates: Joomla has no event for them, so the first request after one purges.
$visit = static function (array $params = []): bool {
    $file = store('/bloc');
    [$visitor] = plugin('site', '/contacte', $params);
    dispatch($visitor, new Event('onAfterInitialise'));
    clearstatcache();

    return !is_file($file);
};
$next = CACHE_ROOT . '/.next-change';
$tables = Factory::$tables;
CacheOperations::purge(CACHE_ROOT);
$note = static fn (string $date): string => CacheOperations::generation(CACHE_ROOT) . ' ' . $date;
check('without dates no visit purges', [false, false, $note('')], [$visit(), $visit(), file_get_contents($next)]);
CacheOperations::purge(CACHE_ROOT);
check('a purge forgets the next date', false, is_file($next));
Factory::$tables['#__content'] = [['publish_up' => '2099-01-01 10:00:00']];
Factory::$tables['#__modules'] = [['publish_down' => '2098-01-01 10:00:00']];
check('a visit before the date does not purge', [false, false], [$visit(), $visit()]);
check('the nearest date counts, in UTC', $note((string) gmmktime(10, 0, 0, 1, 1, 2098)), file_get_contents($next));
check('the note with the date is not a stored page', 1, CacheOperations::stats(CACHE_ROOT)['files']);
file_put_contents($next, $note((string) (time() + 60)));
check('a minute before nothing happens', false, $visit());
// Joomla shows what ends at 10:00:00 during that whole second.
while (microtime(true) - time() > 0.5) {
    usleep(10000);
}
file_put_contents($next, $note((string) time()));
check('in the second of the date nothing happens yet', false, $visit());
Factory::$conditions = [];
unlink($next);
$visit();
check('and that date still counts', [], preg_grep('/^\w+_(up|down) (?!>= )/', Factory::$conditions));
foreach (['#__content', '#__content_frontpage', '#__modules', '#__menu', '#__banners', '#__contact_details', '#__newsfeeds', '#__tags'] as $table) {
    check('the dates of ' . $table . ' count', true, \in_array($table, Factory::$queried, true));
}
// A visit may read the dates just before someone saves, and write them after the purge.
file_put_contents($next, 'before ' . (time() + 60));
check('a date from before the last purge is looked up again', [false, $note((string) gmmktime(10, 0, 0, 1, 1, 2098))], [$visit(), file_get_contents($next)]);
file_put_contents($next, $note((string) (time() - 1)));
check('with purges on save off, neither do dates purge', false, $visit(['purge_strategy' => 'full', 'full_regenerate_on_save' => 0]));
check('the first visit after the date purges, and the second does not', [true, false], [$visit(), $visit()]);
// The visit that purges stores its own page: another date may come before the next visit.
file_put_contents($next, $note((string) (time() - 1)));
[$visitor, $app] = plugin('site', '/contacte');
dispatch($visitor, new Event('onAfterInitialise'));
$visitor->onAfterRoute(new AfterRouteEvent('onAfterRoute', ['subject' => $app]));
check('the visit that purges can store its page', 'eligible', array_column($app->headers, 'value', 'name')['X-MAxCache-State'] ?? null);
check('the visit that purges notes the next date before its page is rendered', $note((string) gmmktime(10, 0, 0, 1, 1, 2098)), (string) @file_get_contents($next));
// On a new site the first page creates the cache root. A date that comes while it is rendered counts.
CacheOperations::remove(CACHE_ROOT, '/nowhere');
[$visitor, $app] = plugin('site', '/contacte');
$started = $_SERVER['REQUEST_TIME'] -= 5;
Factory::$conditions = [];
dispatch($visitor, new Event('onAfterInitialise'));
$visitor->onAfterRoute(new AfterRouteEvent('onAfterRoute', ['subject' => $app]));
$app->body = '<html>text</html>';
$visitor->onBeforeRespond(new BeforeRespondEvent('onBeforeRespond', ['subject' => $app]));
check('the first page of a new cache root is stored with the next date', [true, ' ' . gmmktime(10, 0, 0, 1, 1, 2098)],
    [is_file(CACHE_ROOT . '/example.test/contacte/index-https.html'), (string) @file_get_contents($next)]);
check('dates count from the start of the request', true, \in_array('publish_up >= ' . gmdate('Y-m-d H:i:s', $started), Factory::$conditions, true));
CacheOperations::purge(CACHE_ROOT);
Factory::$tables = null;
check('without a database the visit goes on', [false, false], [$visit(), is_file($next)]);
Factory::$tables = $tables;

// Joomla would hand its stored copy of the old structured data to the next page.
Factory::$cleanedCacheGroups = [];
purges(saved('com_content.article'));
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
    // Joomla can write in the root but not take this folder out of it.
    chmod(CACHE_ROOT . '/example.test', 0500);
    [$plugin, $app] = plugin('administrator');
    dispatch($plugin, saved('com_content.article'));
    chmod(CACHE_ROOT . '/example.test', 0755);
    check('a failed purge warns the editor', 'warning', $app->messages[0][1] ?? null);
    check('a failed purge keeps the stored page', true, is_file($file));
}

// A page rendered from content read before a purge must not be stored after it.
foreach ([
    'full purge' => static fn () => CacheOperations::purge(CACHE_ROOT),
    'saving' => static function (): void {
        [$editor] = plugin('administrator');
        dispatch($editor, saved('com_content.article'));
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
