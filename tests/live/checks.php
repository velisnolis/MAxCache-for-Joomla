<?php

declare(strict_types=1);

// The checks. Each group leaves the site ready for itself, so any of them can run alone.

use Vendor\Plugin\System\Maxcache\Support\AtomicFileWriter;

require __DIR__ . '/lib.php';

umask(0022);
error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
// A check that could not do its work must not pass.
set_error_handler(static fn (int $level, string $message, string $file, int $line): bool
    => error_reporting() & $level ? throw new ErrorException($message, 0, $level, $file, $line) : true);

// The rules of Joomla for clean URLs; sites without them only use /index.php/ addresses.
const REWRITE = <<<'APACHE'

    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/index\.php
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule .* index.php [L]

    APACHE;

$groups = [];

$groups['install'] = static function () use (&$htaccess): void {
    uninstall();
    check('nothing is left before installing', installed() === [], implode(', ', installed()));
    install('package.zip');
    check('the whole package is installed', count(installed()) === 5, implode(', ', installed()));
    preg_match('/<version>([^<]+)/', (string) file_get_contents(SITE_ROOT . '/administrator/manifests/packages/pkg_maxcache.xml'), $version);
    check('the console reports the version', str_contains(console('maxcache:status')[1], $version[1]));
    check('installing does not touch .htaccess', file_get_contents(HTACCESS) === $htaccess);
    check('it detects mod_maxcache', value("SELECT JSON_VALUE(params, '$.server_snippet_mode') FROM #__extensions WHERE " . PLUGIN) === 'mod_maxcache');
    prepare();
    check('saving the settings works', str_contains(saveForm('com_plugins', 'plugin.edit&extension_id='
        . value('SELECT extension_id FROM #__extensions WHERE ' . PLUGIN), 'style-form', ['task' => 'plugin.save']), 'saved'));
    check('the server rules are still up to date', status() === 'applied', status());

    foreach (['mod_maxcache', 'apache'] as $mode) {
        prepare(['server_snippet_mode' => $mode]);
        visit('/mx-blog/mx-article');
        checkStatic("$mode, rules applied with the button", '/mx-blog/mx-article');
    }
    $page = visit('http://' . HOST . '/mx-blog/mx-article');
    check('apache, over HTTP: Joomla answers, not the page stored for HTTPS', $page->code === 200 && !$page->isStatic(), $page->served());
    // Where versions before 0.1.48 wrote them: Joomla's rules send every address to /index.php first.
    preg_match('/# BEGIN MAx Cache.*# END MAx Cache[^\n]*/s', (string) file_get_contents(HTACCESS), $block);
    file_put_contents(HTACCESS, $htaccess . "\n" . $block[0] . "\n");
    check('apache, below the rules of Joomla: they are not reported as applied', status() === 'outdated', status());
    prepare(['server_snippet_mode' => 'apache']);
    visit('/mx-blog/mx-article');
    checkStatic('apache, moved with the button', '/mx-blog/mx-article');
};

$groups['update'] = static function (): void {
    foreach (['enabled' => 1, 'disabled' => 0] as $state => $enabled) {
        uninstall();
        install('previous.zip');
        prepare();
        visit('/');
        checkStatic("$state, previous release", '/');
        sql("UPDATE #__extensions SET enabled = $enabled WHERE " . PLUGIN);
        $rules = file_get_contents(HTACCESS);
        $copies = backups();
        check("$state: the previous release kept copies of .htaccess", $copies !== []);
        $settings = value('SELECT params FROM #__extensions WHERE ' . PLUGIN);
        install('package.zip');
        check("$state: the update keeps the settings", value('SELECT params FROM #__extensions WHERE ' . PLUGIN) === $settings);
        check("$state: the update keeps .htaccess", file_get_contents(HTACCESS) === $rules);
        check("$state: the update keeps the copies of .htaccess", backups() === $copies, implode(' ', array_keys(backups())));
        check("$state: none is left in the cache of Joomla", !file_exists(SITE_ROOT . '/administrator/cache/maxcache-backups'));
        check("$state: the update keeps the plugin $state", (int) value('SELECT enabled FROM #__extensions WHERE ' . PLUGIN) === $enabled);
        check("$state: the server rules are up to date", status() === 'applied', status());
        check("$state: stored pages after the update", count(stored()) === $enabled, implode(' ', stored()));
        check("$state: the home page is served by " . ($enabled ? 'the server' : 'Joomla'), visit('/')->isStatic() === (bool) $enabled);
    }
};

// Joomla deletes what it finds in its cache folder: everything, or the files older than the cache time.
$groups['backups'] = static function (): void {
    foreach (['purge' => 'Clear Expired Cache', 'deleteAll' => 'Clear Cache'] as $task => $button) {
        // Other rules, so that they are applied again and there is a new copy.
        prepare(['server_snippet_mode' => $task === 'purge' ? 'apache' : 'mod_maxcache']);
        $copies = backups();
        check("before $button: there are copies of .htaccess", $copies !== []);
        $witness = SITE_ROOT . '/administrator/cache/mx-witness/old.php';
        is_dir(dirname($witness)) || mkdir(dirname($witness));
        file_put_contents($witness, 'x');
        foreach ([$witness, ...backupFiles()] as $file) {
            touch($file, time() - 30 * 86400);
        }
        $message = task(['option' => 'com_cache', 'task' => $task]);
        clearstatcache();
        check("$button: Joomla empties its cache", !file_exists($witness), $message);
        check("$button: the copies of .htaccess are kept", backups() === $copies, implode(' ', array_keys(backups())));
    }
    // As on servers where the permissions of the folder do not stop Apache.
    $file = backupFiles()[0] ?? SITE_ROOT . '/none';
    chmod(dirname($file), 0755);
    chmod($file, 0644);
    $page = visit(substr($file, strlen(SITE_ROOT)));
    // 404 where the server sends its own 403 page through the rules of Joomla.
    check('visitors cannot read the copies', in_array($page->code, [403, 404], true) && !str_contains($page->body, trim((string) file_get_contents($file))), $page->served());
};

$groups['devices'] = static function (): void {
    foreach (['mod_maxcache' => '0', 'apache' => '1'] as $mode => $gzip) {
        prepare(['server_snippet_mode' => $mode, 'write_gzip' => $gzip]);
        foreach (['desktop', 'iphone'] as $first) {
            purge();
            visit('/mx-blog/mx-article', $first);
            foreach (array_keys(DEVICES) as $device) {
                $page = checkStatic("$mode, first visit from $first", '/mx-blog/mx-article', $device);
                check("$mode: $device gets the whole article", $page->titles() !== '' && str_contains($page->body, '</html>'), $page->served());
            }
        }
    }
};

// Joomla's rules turn every URL into /index.php inside the server: a page stored there would
// be the answer to all of them.
$groups['index.php'] = static function (): void {
    prepare();
    foreach (['/index.php', '/index.php/', '/index%2Ephp', '/index.php/.', '/index.php/x/..', '/x/../index.php'] as $path) {
        visit($path);
    }
    foreach (['desktop' => 'article', 'iphone' => 'other', 'ipad' => 'page'] as $device => $name) {
        $page = visit('/this-page-does-not-exist', $device);
        check("$device gets a 404 for a missing page", $page->code === 404, $page->served());
        $page = visit('/mx-blog/mx-' . $name, $device);
        check("$device gets a page that was not stored", str_contains($page->titles(), 'mx-' . $name), $page->served());
    }
    check('/index.php is not stored', preg_grep('#index\.php/index#', stored()) === [], implode(' ', stored()));
};

$groups['purge'] = static function (): void {
    // Clean URLs, .html suffix, two more languages, default language without prefix.
    $forms = [
        'clean URLs' => [true, false, false, false],
        'index.php and .html' => [false, true, false, false],
        'languages, clean URLs' => [true, false, true, false],
        'languages, clean URLs and .html' => [true, true, true, false],
        'languages, index.php' => [false, false, true, false],
        'languages, default without prefix' => [true, false, true, true],
    ];
    foreach ($forms as $form => [$clean, $html, $languages, $hidePrefix]) {
        prepare([], ['sef_rewrite' => $clean ? 'true' : 'false', 'sef_suffix' => $html ? 'true' : 'false'], $languages, $hidePrefix);
        $base = $clean ? '' : '/index.php';
        $end = $html ? '.html' : '';
        $slash = $html ? '/' : '';
        // Every address of each article.
        $urls = $languages ? [
            'ca' => ["$base/ca/noticies/mx-ca$end"],
            'es' => ["$base/es/noticias/mx-es$end"],
            'home-ca' => ["$base/ca$slash"],
            'home-es' => ["$base/es$slash"],
            'article' => ["$base/ca/noticies/mx-article$end", "$base/es/noticias/mx-article$end", $base . ($hidePrefix ? '' : '/en') . "/mx-blog/mx-article$end"],
            'other' => ["$base/ca/noticies/mx-other$end"],
        ] : [
            'article' => ["$base/mx-blog/mx-article$end"],
            'page' => ["$base/mx-blog/mx-page$end"],
            'front' => ['/'],
            'other' => ["$base/mx-blog/mx-other$end"],
        ];
        $blogs = $languages ? ["$base/ca/noticies$end", "$base/es/noticias$end"] : ["$base/mx-blog$end"];
        $visitAll = static fn () => array_map(visit(...), array_merge($blogs, ...array_values($urls)));
        $visitAll();
        foreach (array_merge(...array_values($urls)) as $path) {
            checkStatic($form, $path);
        }
        $edit = static function (string $name, string $where, callable $save) use ($form, $urls, $blogs, $visitAll): void {
            $visitAll();
            $title = "MXLAB mx-$name v" . nextNumber();
            $save($title);
            foreach ($urls[$name] as $path) {
                $page = visit($path);
                check("$form: $path shows the article saved in the $where", $page->titles() === $title, $page->served());
            }
            foreach ($blogs as $path) {
                $page = visit($path);
                check("$form: $path lists the article saved in the $where", !in_array($name, ['article', 'page'], true) || str_contains($page->titles(), $title), $page->served());
            }
        };
        foreach (array_diff(array_keys($urls), ['other']) as $name) {
            $edit($name, 'administrator', static fn (string $title) => saveArticle($name, $title));
        }
        if ($languages) {
            continue;
        }

        $visitAll();
        saveMenuItem('menu-page');
        check("$form: saving a menu item empties the cache", stored() === [], implode(' ', stored()));

        $editor = new Browser();
        [$fields, $action] = form($editor->get("$base/component/users/login$end", true), 'com-users-login__form');
        $editor->post($action, ['username' => 'mxlab', 'password' => getenv('MXLAB_PASSWORD')] + $fields);
        $edit('article', 'site', static function (string $title) use ($editor): void {
            global $ids;
            [$fields, $action] = form($editor->get('/index.php?option=com_content&task=article.edit&a_id=' . $ids['article'], true), 'adminForm');
            $editor->post($action, ['jform[title]' => $title, 'task' => 'article.save'] + $fields);
        });
    }
};

// A change can be seen in pages of other content: lists, modules and menus.
$groups['changes'] = static function (): void {
    global $ids;
    prepare();
    $modules = $ids['module-custom'] . ',' . $ids['module-articles_latest'] . ',' . $ids['module-menu'];
    sql("UPDATE #__modules SET published = 1 WHERE id IN ($modules)");
    $other = '/mx-blog/mx-other';
    $list = static fn (string $view, string $task, int ...$items): string => task(['option' => 'com_' . (['articles' => 'content', 'items' => 'menus'][$view] ?? $view),
        'view' => $view, 'extension' => 'com_content', 'menutype' => 'mxlab', 'task' => $view . '.' . $task, 'cid[]' => $items, 'order[]' => range(1, count($items))]);
    // The page is stored before the change, and afterwards it has the text or not.
    $renews = static function (string $change, callable $do, string $text = '', bool $shown = true) use ($other): void {
        visit($other);
        check("$change: $other is stored before", ($page = visit($other))->isStatic(), $page->served());
        $answer = $do();
        $page = visit($other);
        check("$change: $other is renewed", !$page->isStatic(), $page->served() . ' ' . $answer);
        check("$change: visitors see it", $text === '' || str_contains($page->body, $text) === $shown, $page->served() . ' ' . $answer);
    };
    $yoothemePlugin = " WHERE type = 'plugin' AND folder = 'system' AND element = 'yootheme'";
    $yoothemeState = (int) value('SELECT enabled FROM #__extensions' . $yoothemePlugin);
    $keeps = static function (string $change, callable $do) use ($other): void {
        visit($other);
        $do();
        $page = visit($other);
        check("$change: $other stays stored", $page->isStatic(), $page->served());
    };

    try {
        $renews('saving a module', static fn () => saveForm('com_modules', 'module.edit&id=' . $ids['module-custom'], 'module-form', ['jform[title]' => 'MXMODULE one', 'task' => 'module.save']), 'MXMODULE one');
        $renews('unpublishing a module', static fn () => $list('modules', 'unpublish', $ids['module-custom']), 'MXMODULE one', false);
        $renews('publishing a module', static fn () => $list('modules', 'publish', $ids['module-custom']), 'MXMODULE one');
        $renews('sorting the modules', static fn () => $list('modules', 'saveOrderAjax', $ids['module-menu'], $ids['module-custom']));
        $renews('duplicating a module', static fn () => $list('modules', 'duplicate', $ids['module-custom']));

        $renews('renaming an article', static fn () => saveArticle('article', 'MXLAB renamed'), 'MXLAB renamed');
        $renews('unpublishing an article', static fn () => $list('articles', 'unpublish', $ids['article']), 'MXLAB renamed', false);
        $renews('publishing an article', static fn () => $list('articles', 'publish', $ids['article']), 'MXLAB renamed');
        $renews('featuring an article', static fn () => $list('articles', 'featured', $ids['article']));
        $renews('sorting the articles', static fn () => $list('articles', 'saveOrderAjax', $ids['page'], $ids['article']));
        $new = static fn () => saveForm('com_content', 'article.add', 'item-form', ['jform[title]' => 'MXLAB new', 'jform[alias]' => 'mx-new', 'jform[catid]' => $ids['category'], 'jform[state]' => '1', 'task' => 'article.save']);
        $renews('a new article', $new, 'MXLAB new');
        $renews('trashing an article', static fn () => $list('articles', 'trash', (int) value("SELECT id FROM #__content WHERE alias = 'mx-new'")), 'MXLAB new', false);
        visit('/mx-blog/mx-article');
        $renews('changing an alias', static fn () => saveForm('com_content', 'article.edit&id=' . $ids['article'], 'item-form', ['jform[alias]' => 'mx-moved', 'task' => 'article.save']), '/mx-blog/mx-moved');
        check('changing an alias: the old address is not stored', !visit('/mx-blog/mx-article')->isStatic());

        $category = 'category.edit&extension=com_content&id=' . $ids['category'];
        $renews('saving a category', static fn () => saveForm('com_categories', $category, 'item-form', ['jform[title]' => 'MXCATEGORY', 'task' => 'category.save']));
        $renews('sorting the categories', static fn () => $list('categories', 'saveOrderAjax', $ids['category']));
        $renews('unpublishing a category', static fn () => $list('categories', 'unpublish', $ids['category']), 'MXLAB renamed', false);
        $list('categories', 'publish', $ids['category']);

        $renews('renaming a menu item', static fn () => saveForm('com_menus', 'item.edit&id=' . $ids['menu-page'], 'item-form', ['jform[title]' => 'MXMENU', 'task' => 'item.save']), 'MXMENU');
        $renews('sorting a menu', static fn () => $list('items', 'saveOrderAjax', $ids['menu-page']));
        $renews('unpublishing a menu item', static fn () => $list('items', 'unpublish', $ids['menu-page']), 'MXMENU', false);
        $list('items', 'publish', $ids['menu-page']);

        $style = value("SELECT id FROM #__template_styles WHERE home = '1' AND client_id = 0");
        $renews('saving a template style', static fn () => saveForm('com_templates', 'style.edit&id=' . $style, 'style-form', ['task' => 'style.save']));
        $plugin = value("SELECT extension_id FROM #__extensions WHERE type = 'plugin' AND folder = 'content' AND element = 'pagebreak'");
        $renews('saving a plugin', static fn () => saveForm('com_plugins', 'plugin.edit&extension_id=' . $plugin, 'style-form', ['task' => 'plugin.save']));
        $options = static function (string $url, string $form, string $task): string {
            [$fields] = form(admin()->get('/administrator/index.php?option=com_config' . $url, true), $form);
            return messages(admin()->post('/administrator/index.php?option=com_config', ['task' => $task] + $fields));
        };
        $renews('saving the options of a component', static fn () => $options('&view=component&component=com_content', 'component-form', 'component.apply'));
        $renews('saving the global configuration', static fn () => $options('', 'application-form', 'application.apply'));

        // Joomla keeps the same caches for them, or none that visitors can see.
        $keeps('saving a user', static fn () => saveForm('com_users', 'user.edit&id=' . value("SELECT id FROM #__users WHERE username = 'mxlab'"), 'user-form', ['jform[name]' => 'mxlab two', 'task' => 'user.save']));
        $keeps('looking for updates', static fn () => mustConsole('update:extensions:check'));
        $keeps('looking for updates in the administrator', static fn () => task(['option' => 'com_installer', 'view' => 'update', 'task' => 'update.purge']));
        $keeps('emptying the cache of Joomla', static fn () => mustConsole('cache:clean'));

        // Nothing happens in Joomla at the date: the first request that reaches it renews the pages.
        foreach (['publish_up' => false, 'publish_down' => true] as $column => $listed) {
            sql("UPDATE #__content SET title = 'MXLAB scheduled', publish_up = '2026-01-01 00:00:00', $column = UTC_TIMESTAMP() + INTERVAL 6 SECOND WHERE id = {$ids['page']}");
            $date = microtime(true) + 6;
            purge();
            visit($other);
            $page = checkStatic("before $column", $other);
            check("before $column: the article is " . ($listed ? '' : 'not ') . 'listed', str_contains($page->body, 'MXLAB scheduled') === $listed);
            visit('/this-page-does-not-exist');
            checkStatic("before $column, after another visit", $other);
            usleep((int) max(0, ($date - microtime(true) + 1) * 1e6));
            visit('/this-page-does-not-exist');
            check("after $column: the article is " . ($listed ? 'not ' : '') . 'listed', str_contains(visit($other)->body, 'MXLAB scheduled') !== $listed);
            checkStatic("after $column", $other);
        }

        // The routes of YOOtheme, sent by a stranger. Without YOOtheme, Joomla answers 200 to some of them.
        foreach (['with YOOtheme' => $yoothemeState, 'without YOOtheme' => 0] as $case => $enabled) {
            sql('UPDATE #__extensions SET enabled = ' . (int) $enabled . $yoothemePlugin);
            foreach (['/index.php', '/administrator/index.php'] as $client) {
                foreach (['', '&format=json'] as $format) {
                    foreach (['*/*', 'text/html'] as $accept) {
                        $keeps("a stranger $case, $client$format, $accept", static function () use ($client, $format, $accept): void {
                            $stranger = new Browser();
                            $stranger->headers = ['Accept: ' . $accept];
                            $stranger->post($client . '?option=com_ajax&p=customizer' . $format, ['config[version]' => '1']);
                        });
                    }
                }
            }
        }
        sql('UPDATE #__extensions SET enabled = ' . $yoothemeState . $yoothemePlugin);

        if (!value("SELECT COUNT(*) FROM #__extensions WHERE type = 'template' AND element = 'yootheme'")) {
            echo "  Without YOOtheme Pro: it is not installed.\n";
            return;
        }
        preg_match('/"csrf\.token":"([0-9a-f]{32})"/', admin()->get('/administrator/index.php?option=com_content&view=articles', true)->body, $token);
        admin()->headers = ['X-XSRF-Token: ' . $token[1]];
        $yootheme = static fn (string $route, array $fields = []): string => (string) admin()->post('/administrator/index.php?option=com_ajax&p=' . $route, $fields)->code;
        $renews('YOOtheme, a module', static fn () => $yootheme('module', ['id' => $ids['module-custom'], 'data[params][class]' => 'mx']));
        $renews('YOOtheme, the customizer', static fn () => $yootheme('customizer&templateStyle=' . $style, ['config[version]' => (string) json_decode(json_decode((string) value("SELECT params FROM #__template_styles WHERE id = $style"), true)['config'] ?? '{}', true)['version']]));
        $flat = static function (array $values) use (&$flat): array {
            $fields = [];
            foreach ($values as $name => $value) {
                if (is_array($value)) {
                    $value = $flat(array_combine(array_map(static fn ($key): string => $name . '[' . $key . ']', array_keys($value)), $value));
                    $fields += $value;
                } else {
                    $fields[$name] = $value;
                }
            }
            return $fields;
        };
        $layout = array_reduce(['column', 'row', 'section', 'layout'], static fn ($child, $type) => ['type' => $type, 'children' => [$child]], ['type' => 'headline', 'props' => ['content' => 'MXTEMPLATE']]);
        $renews('YOOtheme, a template', static fn () => $yootheme('builder/template', ['tpl[id]' => 'mxlab', 'tpl[name]' => 'mxlab', 'tpl[type]' => 'com_content.article'] + $flat(['tpl[layout]' => $layout])), 'MXTEMPLATE');
        $renews('YOOtheme, its cache', static fn () => $yootheme('cache/clear'));
        admin()->headers = [];
    } finally {
        admin()->headers = [];
        sql('UPDATE #__extensions SET enabled = ' . $yoothemeState . $yoothemePlugin);
        sql("UPDATE #__modules SET published = 0 WHERE id IN ($modules) OR title LIKE 'MXMODULE%'");
        sql("UPDATE #__content SET title = 'MXLAB mx-article v0', alias = 'mx-article', featured = 0 WHERE id = {$ids['article']}");
        sql("UPDATE #__content SET title = 'MXLAB mx-page v0', publish_up = '2026-01-01 00:00:00', publish_down = NULL WHERE id = {$ids['page']}");
        sql("UPDATE #__menu SET title = 'MXLAB mx-page' WHERE id = {$ids['menu-page']}");
    }
};

// The server looks for encoded names; each mode, for a different one.
$groups['accents'] = static function (): void {
    global $ids;
    sql("UPDATE #__content SET alias = 'mx-acció-d’instal·lació' WHERE id = {$ids['article']}");
    sql("UPDATE #__content SET alias = 'mx-contról' WHERE id = {$ids['other']}");
    sql("UPDATE #__menu SET alias = 'què-fem', path = 'què-fem' WHERE id = {$ids['menu-blog']}");
    sql("UPDATE #__menu SET alias = 'pàgina', path = 'què-fem/pàgina' WHERE id = {$ids['menu-page']}");
    $encode = static fn (string $path): string => (string) preg_replace_callback('/[^\x21-\x7e]/', static fn ($byte) => sprintf('%%%02X', ord($byte[0])), $path);

    try {
        foreach (['mod_maxcache' => ['mod_maxcache', '0'], 'apache' => ['apache', '0'], 'gzip' => ['mod_maxcache', '1']] as $case => [$mode, $gzip]) {
            prepare(['server_snippet_mode' => $mode, 'write_gzip' => $gzip], ['unicodeslugs' => 'true']);
            $paths = ['blog' => $encode('/què-fem'), 'article' => $encode('/què-fem/mx-acció-d’instal·lació'),
                'other' => $encode('/què-fem/mx-contról'), 'page' => $encode('/què-fem/pàgina')];
            array_map(visit(...), $paths);
            foreach ($paths as $path) {
                checkStatic($case, $path);
                checkStatic($case, $path, 'iphone');
            }
            checkStatic("$case, codes in lower case", (string) preg_replace_callback('/%../', static fn ($code) => strtolower($code[0]), $paths['article']));
            checkStatic("$case, not encoded", rawurldecode($paths['article']));
            $title = 'MXLAB mx-article v' . nextNumber();
            saveArticle('article', $title);
            check("$case: saving keeps the alias", value("SELECT alias FROM #__content WHERE id = {$ids['article']}") === 'mx-acció-d’instal·lació');
            $page = visit($paths['article'], 'iphone');
            check("$case: the saved article is shown", $page->titles() === $title, $page->served());
            check("$case: the other article is renewed", !visit($paths['other'])->isStatic());
            check("$case: a missing page with accents is a 404", visit('/no-hi-%C3%A9s')->code === 404);

            purge();
            foreach (['stored', 'cached'] as $result) {
                $warm = json_decode(substr($output = mustConsole('maxcache:warm', '--format=json', '--delay-ms=0', '--base-url=' . SITE_URL), (int) strpos($output, '{')), true);
                $row = array_values(array_filter($warm['results'] ?? [], static fn (array $row): bool => str_ends_with($row['url'], $paths['blog'])))[0] ?? [];
                check("$case: maxcache:warm says $result", ($row['result'] ?? '') === $result, json_encode($warm['summary'] ?? $output));
            }
        }
    } finally {
        foreach (['article', 'other'] as $name) {
            sql("UPDATE #__content SET alias = 'mx-$name' WHERE id = {$ids[$name]}");
        }
        sql("UPDATE #__menu SET alias = 'mx-blog', path = 'mx-blog' WHERE id = {$ids['menu-blog']}");
        sql("UPDATE #__menu SET alias = 'mx-page', path = 'mx-blog/mx-page' WHERE id = {$ids['menu-page']}");
    }
};

$groups['yootheme'] = static function (): void {
    global $ids;
    if (!value("SELECT COUNT(*) FROM #__extensions WHERE type = 'template' AND element = 'yootheme'")) {
        echo "  Skipped: YOOtheme Pro is not installed.\n";
        return;
    }
    prepare();
    visit('/mx-blog/mx-other');
    preg_match('/"csrf\.token":"([0-9a-f]{32})"/', admin()->get('/administrator/index.php?option=com_content&view=articles', true)->body, $token);
    try {
        admin()->headers = ['X-XSRF-Token: ' . $token[1]];
        foreach ([1, 2, 3] as $time) {
            $text = 'MXYOO v' . nextNumber();
            $headline = ['type' => 'headline', 'props' => ['content' => $text]];
            $layout = array_reduce(['column', 'row', 'section', 'layout'], static fn ($child, $type) => ['type' => $type, 'children' => [$child]], $headline);
            $answer = admin()->post('/administrator/index.php?option=com_ajax&p=page', ['page' => base64_encode(json_encode(['id' => $ids['article'], 'content' => $layout])), 'overwrite' => 1]);
            check("save $time in the builder", str_contains((string) value("SELECT `fulltext` FROM #__content WHERE id = {$ids['article']}"), $text), (string) $answer->code);
            foreach (['iphone' => false, 'desktop' => true] as $device => $static) {
                $page = visit('/mx-blog/mx-article', $device);
                check("save $time: $device sees it", str_contains($page->body, $text) && $page->isStatic() === $static, $page->served());
            }
        }
    } finally {
        admin()->headers = [];
        sql("UPDATE #__content SET `fulltext` = '' WHERE id = {$ids['article']}");
    }
};

// Nobody visits the site after a purge: it stores its pages again by itself.
$groups['warm'] = static function (): void {
    global $ids;
    $visitAll = static function (array $paths): array {
        array_map(visit(...), $paths);
        return stored();
    };
    $waitFor = static function (string $label, array $pages, int $seconds = 60): void {
        $start = microtime(true);
        while (stored() !== $pages && microtime(true) - $start < $seconds) {
            usleep(250000);
        }
        $now = stored();
        check("$label: every page is stored again", $now === $pages, sprintf('%d of %d after %.0f s, missing %s', count(array_intersect($pages, $now)), count($pages), microtime(true) - $start, implode(' ', array_diff($pages, $now))));
    };
    $due = static fn () => sql("UPDATE #__scheduler_tasks SET next_execution = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, locked = NULL WHERE state = 1 AND type = 'session.gc'");
    $isDue = static fn (): bool => (bool) value("SELECT COUNT(*) FROM #__scheduler_tasks WHERE state = 1 AND type = 'session.gc' AND next_execution < UTC_TIMESTAMP()");
    sql("UPDATE #__content SET alias = 'mx-contról' WHERE id = {$ids['other']}");

    try {
        // Languages, and an address with accents.
        prepare(['warm_pages' => '100', 'site_hosts' => HOST], ['unicodeslugs' => 'true'], true);
        $paths = ['/ca', '/es', '/en/mx-blog', '/en/mx-blog/mx-article', '/en/mx-blog/mx-page', '/en/mx-blog/mx-contr%C3%B3l', '/ca/noticies', '/es/noticias/mx-es'];
        $pages = $visitAll($paths);
        check('the pages are stored before', count($pages) === count($paths), implode(' ', $pages));
        // As if a visitor had asked for the site with another name and port.
        mkdir(CACHE_ROOT . '/192.0.2.1:2087');
        touch(CACHE_ROOT . '/192.0.2.1:2087/index-https.html');
        $due();
        foreach (['first', 'second'] as $time) {
            $title = 'MXLAB mx-article v' . nextNumber();
            saveArticle('article', $title);
            check("the $time save empties the cache", stored() === [], implode(' ', stored()));
            $start = microtime(true);
            admin()->get('/administrator/index.php?option=com_content&view=articles', true);
            check("after the $time save, the administrator does not wait", microtime(true) - $start < 3, sprintf('%.1f s', microtime(true) - $start));
            sleep(4);
        }
        check('it waits until the editor stops', stored() === [], implode(' ', stored()));
        $noted = (string) file_get_contents(CACHE_ROOT . '/.warm');
        check('it notes the pages of the known hosts only', str_contains($noted, HOST . '/ca/') && !str_contains($noted, '2087'), $noted);
        $waitFor('after saving', $pages);
        foreach ($paths as $path) {
            checkStatic('after saving', $path);
            checkStatic('after saving', $path, 'iphone');
        }
        check('after saving: the stored list has the last title', str_contains(visit('/en/mx-blog')->body, $title));
        check('the scheduled task that was due has run', !$isDue());
        $asking = array_filter($pages, static fn (string $page): bool => str_contains((string) file_get_contents(CACHE_ROOT . '/' . $page), 'schedulerunner'));
        check('no stored page asks for scheduled tasks', $asking === [], implode(' ', $asking));
        sleep(1);
        $lock = fopen(CACHE_ROOT . '/.warm-lock', 'c');
        check('the process has ended', flock($lock, LOCK_EX | LOCK_NB) && !file_exists(CACHE_ROOT . '/.warm'));
        fclose($lock);

        // The console has nobody to answer: the next visit that reaches Joomla does it.
        purge();
        visit('/en/mx-blog');
        $waitFor('after a purge from the console and a visit', $pages);

        // Another extension that purges in a scheduled task.
        exec(escapeshellarg((string) getenv('SITE_PHP')) . ' ' . escapeshellarg(__DIR__ . '/event.php') . ' 2>&1', $output);
        $result = json_decode((string) end($output), true);
        check('a purge asked for by another extension in the console works', ($result['files'] ?? 0) >= count($pages) && !isset($result['error']), implode(' ', $output));

        // The same page for a visitor, and without the option nothing happens.
        $page = preg_grep('#mx-contr#', $pages);
        $page = CACHE_ROOT . '/' . end($page);
        visit('/en/mx-blog');
        $waitFor('after that purge and a visit', $pages);
        $clean = static fn (string $body): string => (string) preg_replace('/\b[0-9a-f]{32}\b|(?<="userInteractionCount":)\d+/', '', $body);
        $warmed = $clean((string) file_get_contents($page));
        prepare(['warm_pages' => '0', 'site_hosts' => HOST], ['unicodeslugs' => 'true'], true);
        visit('/en/mx-blog/mx-contr%C3%B3l');
        $visited = $clean((string) file_get_contents($page));
        $from = strspn($visited ^ $warmed, "\0");
        check('a visitor would have stored the same page', $visited === $warmed, substr($visited, max(0, $from - 60), 160) . ' <> ' . substr($warmed, max(0, $from - 60), 160));
        $visitAll($paths);
        saveArticle('article', $title);
        visit('/en/mx-blog');
        sleep(13);
        check('without the option, only visits store pages', count(stored()) === 1, implode(' ', stored()));
    } finally {
        sql("UPDATE #__content SET alias = 'mx-other' WHERE id = {$ids['other']}");
    }
};

// Visitors store pages while an editor saves and somebody purges.
$groups['load'] = static function (): void {
    prepare();
    admin();
    $busy = static function (int $seconds, callable $work): void {
        $end = microtime(true) + $seconds;
        $visitors = [];
        for ($visitor = 0; $visitor < 3; ++$visitor) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    while (microtime(true) < $end) {
                        visit(['/mx-blog/mx-article', '/mx-blog/mx-other', '/mx-blog'][random_int(0, 2)], 'iphone');
                    }
                } finally {
                    posix_kill(posix_getpid(), SIGKILL); // Without closing the shared database connection.
                }
            }
            $visitors[] = $pid;
        }
        while (microtime(true) < $end - 1) {
            $work();
        }
        foreach ($visitors as $pid) {
            pcntl_waitpid($pid, $status);
        }
    };
    $busy(8, static function (): void {
        $title = 'MXLAB mx-article v' . nextNumber();
        saveArticle('article', $title);
        usleep(300000);
        $page = visit('/mx-blog/mx-article');
        check('the saved article is shown while others visit it', $page->titles() === $title, $page->served());
    });
    // Written as the plugin does: the server may deny a script that creates many index files.
    defined('_JEXEC') || define('_JEXEC', 1);
    require_once SITE_ROOT . '/plugins/system/maxcache/src/Support/AtomicFileWriter.php';
    $busy(8, static function (): void {
        for ($page = 0; $page < 500; ++$page) {
            $folder = CACHE_ROOT . '/' . HOST . '/mx-many/' . $page;
            mkdir($folder, 0755, true);
            AtomicFileWriter::write($folder . '/index-https.html', 'x');
        }
        check('there are 500 pages to purge', count(preg_grep('/mx-many/', stored())) === 500);
        [$code, $output] = console('maxcache:purge', '--confirm');
        check('a purge works while others visit the site', $code === 0 && preg_grep('/mx-many/', stored()) === [], $output);
    });
    check('no half-deleted folder is left', glob(CACHE_ROOT . '/.purge-*') === []);
};

$groups['disable'] = static function (): void {
    $id = static fn (): string => (string) value('SELECT extension_id FROM #__extensions WHERE ' . PLUGIN);
    $ways = [
        'the list of plugins' => static fn () => task(['option' => 'com_plugins', 'view' => 'plugins', 'task' => 'plugins.unpublish', 'cid[]' => $id()]),
        'its form' => static fn () => saveForm('com_plugins', 'plugin.edit&extension_id=' . $id(), 'style-form', ['jform[enabled]' => '0', 'task' => 'plugin.save']),
        'the extension manager' => static fn () => task(['option' => 'com_installer', 'view' => 'manage', 'task' => 'manage.unpublish', 'cid[]' => $id()]),
        'the console' => static fn () => mustConsole('extension:disable', $id()),
        'the database' => static fn () => sql('UPDATE #__extensions SET enabled = 0 WHERE ' . PLUGIN),
    ];
    foreach (['0' => $ways, '1' => array_slice($ways, 0, 4)] as $caching => $list) {
        foreach ($list as $way => $disable) {
            $label = 'disabled from ' . $way . ($caching ? ', with the cache of Joomla on' : '');
            prepare([], ['caching' => (string) $caching]);
            mustConsole('cache:clean');
            visit('/');
            checkStatic('before being ' . $label, '/');
            $disable();
            check("$label: it is disabled", (int) value('SELECT enabled FROM #__extensions WHERE ' . PLUGIN) === 0);
            if ($way === 'the database') {
                check("$label: maxcache:diagnose reports the pages", str_contains(console('maxcache:diagnose', '--format=json')[1], 'stored-pages-while-disabled'));
                purge();
            }
            foreach (['desktop', 'iphone'] as $device) {
                $page = visit('/', $device);
                check("$label: Joomla answers to $device", $page->code === 200 && !$page->isStatic(), $page->served());
            }
            visit('/mx-blog');
            check("$label: nothing is stored", stored() === [], implode(' ', stored()));
            check("$label: the server rules stay", str_contains((string) file_get_contents(HTACCESS), '# BEGIN MAx Cache'));
            sql('UPDATE #__extensions SET enabled = 1 WHERE ' . PLUGIN);
            mustConsole('cache:clean');
            visit('/');
            checkStatic("enabled again after being $label", '/');
        }
    }
};

$groups['uninstall'] = static function () use (&$htaccess): void {
    foreach (['the administrator', 'the console', 'the console, with a page that cannot be deleted'] as $way) {
        if (installed() === []) {
            install('package.zip');
        }
        prepare();
        visit('/');
        checkStatic("before uninstalling from $way", '/');
        $locked = CACHE_ROOT . '/' . HOST . '/locked';
        if (str_contains($way, 'cannot')) {
            mkdir($locked);
            file_put_contents($locked . '/index-https.html', 'x');
            chmod($locked, 0500);
        }
        $message = $way === 'the administrator'
            ? task(['option' => 'com_installer', 'view' => 'manage', 'task' => 'manage.remove', 'cid[]' => value("SELECT extension_id FROM #__extensions WHERE type = 'package' AND element = 'pkg_maxcache'")])
            : uninstall();
        clearstatcache();
        check("$way: every extension is uninstalled", installed() === [], implode(', ', installed()));
        check("$way: their folders are deleted", array_filter(['plugins/system/maxcache', 'plugins/console/maxcache', 'plugins/ajax/maxcachefragment',
            'modules/mod_maxcache_fragment'], static fn (string $folder): bool => is_dir(SITE_ROOT . '/' . $folder)) === []);
        check("$way: .htaccess is the one before the server rules", file_get_contents(HTACCESS) === $htaccess);
        if (str_contains($way, 'cannot')) {
            check("$way: it says which folder is left", str_contains(str_replace(' ', '', $message), str_replace(' ', '', 'MAx Cache stored in ' . CACHE_ROOT)), $message);
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CACHE_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
                $item->isDir() && chmod($item->getPathname(), 0700);
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CACHE_ROOT, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir(CACHE_ROOT);
        } else {
            check("$way: the stored pages are deleted", !file_exists(CACHE_ROOT));
        }
        foreach (['desktop', 'iphone'] as $device) {
            $page = visit('/', $device);
            check("$way: Joomla answers to $device", $page->code === 200 && !$page->isStatic(), $page->served());
        }
    }
    install('package.zip');
};

$only = array_filter(explode(',', (string) getenv('ONLY')));
if (array_diff($only, array_keys($groups)) !== []) {
    exit('Groups: ' . implode(', ', array_keys($groups)) . "\n");
}

$logs = [];
foreach ([(string) getenv('SITE_PHP_LOG'), SITE_ROOT . '/error_log', SITE_ROOT . '/administrator/error_log'] as $log) {
    $logs[$log] = is_file($log) ? filesize($log) : 0;
}
unset($logs['']);
$start = microtime(true);
$password = bin2hex(random_bytes(12));
putenv('MXLAB_PASSWORD=' . $password);
mustConsole('user:add', '--username=mxlab', '--name=mxlab', '--password=' . $password, '--email=mxlab@example.invalid', '--usergroup=Super Users');
uninstall();
$htaccess = file_get_contents(HTACCESS) . REWRITE;
file_put_contents(HTACCESS, $htaccess);
exec(escapeshellarg((string) getenv('SITE_PHP')) . ' ' . escapeshellarg(__DIR__ . '/content.php') . ' 2>&1', $output, $code);
$ids = json_decode(implode('', $output), true) ?? exit('The test content was not created: ' . implode("\n", $output) . "\n");
install('package.zip');

foreach ($only !== [] ? array_intersect_key($groups, array_flip($only)) : $groups as $name => $run) {
    [$checksBefore, $failuresBefore, $groupStart] = [$checks, count($failures), microtime(true)];
    echo $name, "\n";
    try {
        $run();
    } catch (Throwable $error) {
        check("$name ends", false, $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')');
    }
    printf("  %d of %d, %.0f s\n", $checks - $checksBefore - (count($failures) - $failuresBefore), $checks - $checksBefore, microtime(true) - $groupStart);
}

clearstatcache();
foreach ($logs as $log => $size) {
    $lines = is_file($log) ? preg_grep('/maxcache/i', explode("\n", (string) file_get_contents($log, false, null, min($size, filesize($log))))) : [];
    check('PHP logs no error of MAxCache in ' . $log, $lines === [], implode("\n", array_slice($lines, 0, 5)));
}

printf("\n%s: %d checks, %d failed, %.0f s\n", $failures === [] ? 'PASSED' : 'FAILED', $checks, count($failures), microtime(true) - $start);
exit($failures === [] ? 0 : 1);
