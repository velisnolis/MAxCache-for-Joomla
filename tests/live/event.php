<?php

declare(strict_types=1);

// Purges as another extension does, from the console application of Joomla, and prints the result.

const _JEXEC = 1;
$_SERVER['HTTP_HOST'] = parse_url((string) getenv('SITE_URL'), PHP_URL_HOST);
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';
define('JPATH_BASE', (string) getenv('SITE_ROOT'));
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;

$container = Factory::getContainer();
$container->alias('session', 'session.cli')
    ->alias('JSession', 'session.cli')
    ->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
$app = $container->get(ConsoleApplication::class);
Factory::$application = $app;
$app->createExtensionNamespaceMap();
PluginHelper::importPlugin('system', 'maxcache');
$event = new Event('onMaxcachePurgeAll', ['result' => null]);
$container->get(DispatcherInterface::class)->dispatch('onMaxcachePurgeAll', $event);
echo json_encode($event->getArgument('result')), "\n";
