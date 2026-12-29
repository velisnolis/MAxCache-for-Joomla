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
 * The date is kept in the cache root with the generation of the cache. Saving content purges and
 * renews the generation, so the date is looked up again after any change to it, even if a visit
 * read the old one just before and writes it later.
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
        '#__contact_details' => ['published', 'publish_up', 'publish_down'],
        '#__newsfeeds' => ['published', 'publish_up', 'publish_down'],
        '#__tags' => ['published', 'publish_up', 'publish_down'],
    ];

    public static function isDue(string $root): bool
    {
        $generation = CacheOperations::generation($root);
        [$writtenIn, $next] = explode(' ', (string) @file_get_contents($root . self::FILE), 2) + ['', null];

        if ($next !== null && $writtenIn === $generation) {
            // Joomla still shows what ends in this very second.
            return $next !== '' && self::now() > (int) $next;
        }

        if (is_dir($root) && is_writable($root) && CacheOperations::isSafeRoot($root, JPATH_ROOT)) {
            AtomicFileWriter::write($root . self::FILE, $generation . ' ' . self::next(), 0600);
        }

        return false;
    }

    private static function next(): ?int
    {
        /** @var DatabaseInterface $db */
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $now = $db->quote(gmdate('Y-m-d H:i:s', self::now()));
        $dates = [];

        foreach (self::TABLES as $table => [$state, $start, $end]) {
            foreach ([$start, $end] as $column) {
                $query = $db->getQuery(true)
                    ->select('MIN(' . $db->quoteName($column) . ')')
                    ->from($db->quoteName($table))
                    ->where($db->quoteName($column) . ' >= ' . $now);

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

    /** The start of the request: a date that comes while the page is rendered is still to come. */
    private static function now(): int
    {
        return (int) ($_SERVER['REQUEST_TIME'] ?? time());
    }
}
