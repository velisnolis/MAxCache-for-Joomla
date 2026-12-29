<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;

\defined('_JEXEC') or die;

final class JoomlaCacheCleaner
{
    public static function clean(): array
    {
        $results = [];

        if (!\is_callable([Factory::class, 'getCache'])) {
            return $results;
        }

        foreach (self::targets() as $target) {
            [$group, $handler] = $target;

            try {
                $cache = Factory::getCache($group, $handler);
                $cleaned = \is_object($cache) && method_exists($cache, 'clean')
                    ? (bool) $cache->clean()
                    : false;

                $results[] = [
                    'group' => $group,
                    'handler' => $handler,
                    'cleaned' => $cleaned,
                ];
            } catch (\Throwable $exception) {
                $results[] = [
                    'group' => $group,
                    'handler' => $handler,
                    'cleaned' => false,
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Joomla keeps the structured data (JSON-LD) of articles and contacts for a while,
     * even with its cache off, and does not renew it on save. A purged page would be
     * stored again with the old data.
     */
    public static function cleanStructuredData(): void
    {
        try {
            Factory::getContainer()->get(CacheControllerFactoryInterface::class)
                ->createCacheController('callback', ['defaultgroup' => 'schemaorg'])
                ->clean();
        } catch (\Throwable) {
            // It expires by itself; the static pages must be purged anyway.
        }
    }

    private static function targets(): array
    {
        return [
            ['', 'callback'],
            ['page', 'output'],
            ['_system', 'callback'],
            ['com_plugins', 'callback'],
            ['plg_system_maxcache', 'callback'],
        ];
    }
}
