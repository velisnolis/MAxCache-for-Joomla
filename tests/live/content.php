<?php

declare(strict_types=1);

// Creates the articles, menus and languages of the checks, and prints their ids. The backup
// removes them afterwards.

define('_JEXEC', 1);
define('JPATH_BASE', (string) getenv('SITE_ROOT'));
$_SERVER['HTTP_HOST'] = parse_url((string) getenv('SITE_URL'), PHP_URL_HOST);
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Table\Category;
use Joomla\CMS\Table\Content;
use Joomla\CMS\Table\Module;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Session\SessionInterface;

$container = Factory::getContainer();
foreach (['session', 'JSession', Session::class, \Joomla\Session\Session::class, SessionInterface::class] as $alias) {
    $container->alias($alias, 'session.cli');
}
$app = Factory::$application = $container->get(\Joomla\Console\Application::class);
require_once JPATH_LIBRARIES . '/namespacemap.php';
(new \JNamespacePsr4Map())->load();
$db = $container->get(DatabaseInterface::class);
$value = static fn (string $sql): mixed => $db->setQuery($sql)->loadResult();
$user = (int) $value("SELECT id FROM #__users WHERE username = 'mxlab'");
$component = (int) $value("SELECT extension_id FROM #__extensions WHERE type = 'component' AND element = 'com_content'");

function save(Table $table, array $row): int
{
    $table->bind($row);
    if (!$table->check() || !$table->store()) {
        throw new RuntimeException($table->getError());
    }

    return (int) $table->id;
}

$article = static function (string $alias, string $language) use ($db, $user, &$ids): int {
    $id = save(new Content($db), ['title' => "MXLAB $alias v0", 'alias' => $alias, 'introtext' => "<p>text $alias</p>", 'fulltext' => '',
        'catid' => $ids['category'], 'state' => 1, 'access' => 1, 'language' => $language, 'created_by' => $user,
        'created' => '2026-01-01 00:00:00', 'publish_up' => '2026-01-01 00:00:00',
        'attribs' => '{}', 'metadata' => '{}', 'images' => '{}', 'urls' => '{}']);
    $db->setQuery("INSERT INTO #__workflow_associations (item_id, stage_id, extension) VALUES ($id, 1, 'com_content.article')")->execute();

    return $id;
};
$menuItem = static function (string $menu, string $alias, string $link, string $language, int $parent = 1) use ($app, $component): int {
    $table = $app->bootComponent('com_menus')->getMVCFactory()->createTable('Menu', 'Administrator');
    $table->setLocation($parent, 'last-child');
    $id = save($table, ['menutype' => $menu, 'title' => "MXLAB $alias", 'alias' => $alias, 'link' => $link, 'type' => 'component',
        'component_id' => $component, 'published' => 1, 'access' => 1, 'language' => $language, 'home' => 0, 'client_id' => 0,
        'params' => '{}', 'parent_id' => $parent, 'img' => '', 'template_style_id' => 0]);
    $table->rebuildPath($id);

    return $id;
};

foreach (['mxlab', 'mxlab-ca', 'mxlab-es'] as $menu) {
    $db->setQuery("INSERT INTO #__menu_types (asset_id, menutype, title, description, client_id) VALUES (0, '$menu', '$menu', '', 0)")->execute();
}

// Joomla only looks at the description of the language: the texts stay in English.
foreach (['ca-ES' => ['ca', 'Català'], 'es-ES' => ['es', 'Español']] as $code => [$sef, $name]) {
    if (!$value("SELECT COUNT(*) FROM #__extensions WHERE type = 'language' AND client_id = 0 AND element = '$code'")) {
        mkdir(JPATH_ROOT . '/language/' . $code, 0755);
        file_put_contents(JPATH_ROOT . '/language/' . $code . '/langmetadata.xml', '<?xml version="1.0" encoding="UTF-8"?><metafile client="site"><name>'
            . $name . '</name><metadata><name>' . $name . '</name><nativeName>' . $name . '</nativeName><tag>' . $code
            . '</tag><rtl>0</rtl><locale>' . $sef . '</locale><firstDay>1</firstDay><weekEnd>0,6</weekEnd><calendar>gregorian</calendar></metadata></metafile>');
        $db->setQuery("INSERT INTO #__extensions (package_id, name, type, element, folder, client_id, enabled, access, protected, locked, manifest_cache, params, custom_data)"
            . " VALUES (0, '$name', 'language', '$code', '', 0, 1, 1, 0, 0, '{}', '{}', '')")->execute();
    }
    if (!$value("SELECT COUNT(*) FROM #__languages WHERE lang_code = '$code'")) {
        $db->setQuery("INSERT INTO #__languages (asset_id, lang_code, title, title_native, sef, image, description, metadesc, sitename, published, access, ordering)"
            . " VALUES (0, '$code', '$name', '$name', '$sef', '', '', '', '', 0, 1, 5)")->execute();
    }
}

$category = new Category($db);
$category->setLocation(1, 'last-child');
$ids = ['category' => save($category, ['title' => 'MXLAB category', 'alias' => 'mx-category', 'extension' => 'com_content', 'published' => 1,
    'access' => 1, 'language' => '*', 'params' => '{}', 'metadata' => '{}', 'created_user_id' => $user, 'parent_id' => 1])];
$category->rebuildPath($ids['category']);

foreach (['front' => '*', 'article' => '*', 'page' => '*', 'other' => '*', 'ca' => 'ca-ES', 'es' => 'es-ES', 'home-ca' => 'ca-ES', 'home-es' => 'es-ES'] as $name => $language) {
    $ids[$name] = $article('mx-' . $name, $language);
}

$blog = 'index.php?option=com_content&view=category&layout=blog&id=' . $ids['category'];
$single = static fn (string $name): string => 'index.php?option=com_content&view=article&id=' . $ids[$name];
$ids['menu-blog'] = $menuItem('mxlab', 'mx-blog', $blog, '*');
$ids['menu-page'] = $menuItem('mxlab', 'mx-page', $single('page'), '*', $ids['menu-blog']);
foreach (['ca' => ['inici-ca', 'noticies'], 'es' => ['inicio-es', 'noticias']] as $sef => [$home, $news]) {
    $code = $sef . '-ES';
    $id = $menuItem('mxlab-' . $sef, $home, $single('home-' . $sef), $code);
    $db->setQuery("UPDATE #__menu SET home = 1 WHERE id = $id")->execute();
    $menuItem('mxlab-' . $sef, $news, $blog, $code);
}
$ids['menu-home'] = (int) $value("SELECT id FROM #__menu WHERE home = 1 AND client_id = 0 AND language = '*'");
$db->setQuery('UPDATE #__menu SET link = ' . $db->quote($single('front')) . ", params = '{}', type = 'component', component_id = $component WHERE id = {$ids['menu-home']}")->execute();

// In every page, for the checks that publish them: a text, the latest articles and a menu.
$position = $value("SELECT template FROM #__template_styles WHERE home = '1' AND client_id = 0") === 'yootheme' ? 'bottom' : 'bottom-a';
foreach (['custom' => '{}', 'articles_latest' => json_encode(['catid' => [$ids['category']], 'count' => 20, 'user_id' => '0']), 'menu' => json_encode(['menutype' => 'mxlab'])] as $type => $params) {
    $ids['module-' . $type] = save(new Module($db), ['title' => 'MXLAB ' . $type, 'module' => 'mod_' . $type, 'position' => $position, 'published' => 0,
        'content' => '', 'access' => 1, 'showtitle' => 1, 'client_id' => 0, 'language' => '*', 'params' => $params, 'ordering' => 1]);
    $db->setQuery("INSERT INTO #__modules_menu (moduleid, menuid) VALUES ({$ids['module-' . $type]}, 0)")->execute();
}

echo json_encode($ids);
