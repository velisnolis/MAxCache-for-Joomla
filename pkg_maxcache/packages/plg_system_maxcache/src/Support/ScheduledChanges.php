<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * Knows when the next start or end date of the site's content comes.
 *
 * The date is kept in the cache root and every purge deletes it. Saving content purges, so the
 * date is looked up again after any change to it.
 */
final class ScheduledChanges
{
    private const FILE = '/.next-change';

    /** Column with the state of each table, and its date columns. */
    private const TABLES = [
        '#__content' => ['state', 'publish_up', 'publish_down'],
        '#__content_frontpage' => [null, 'featured_up', 'featured_down'],
        '#__modules' => ['published', 'publish_up', 'publish_down'],
        '#__menu' => ['published', 'publish_up', 'publish_down'],
        '#__banners' => ['state', 'publish_up', 'publish_down'],
    ];

    public static function isDue(string $root): bool
    {
        $next = @file_get_contents($root . self::FILE);

        if ($next !== false) {
            return $next !== '' && time() >= (int) $next;
        }

        if (is_dir($root) && is_writable($root) && CacheOperations::isSafeRoot($root, JPATH_ROOT)) {
            AtomicFileWriter::write($root . self::FILE, (string) self::next(), 0600);
        }

        return false;
    }

    private static function next(): ?int
    {
        /** @var DatabaseInterface $db */
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $now = $db->quote(gmdate('Y-m-d H:i:s'));
        $dates = [];

        foreach (self::TABLES as $table => [$state, $start, $end]) {
            foreach ([$start, $end] as $column) {
                $query = $db->getQuery(true)
                    ->select('MIN(' . $db->quoteName($column) . ')')
                    ->from($db->quoteName($table))
                    ->where($db->quoteName($column) . ' > ' . $now);

                if ($state !== null) {
                    $query->where($db->quoteName($state) . ' = 1');
                }

                $db->setQuery($query);
                $dates[] = $db->loadResult();
            }
        }

        $dates = array_filter($dates);

        return $dates === [] ? null : (int) strtotime(min($dates) . ' UTC');
    }
}
