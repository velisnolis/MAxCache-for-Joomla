<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

\defined('_JEXEC') or die;

/**
 * Maps a changed article or menu item to the ends of the public paths that show it.
 *
 * The administrator has no site router, and rebuilding one there would also have to
 * repeat the Language Filter rules. The end of the path is the same in every language
 * and URL configuration, so TargetedPurge looks for it among the stored pages.
 */
final class PurgePathResolver
{
    /**
     * @return array{paths: string[], home: bool} "home" when a home menu item shows the article.
     */
    public static function resolve(string $context, object $item): array
    {
        if ($context === 'com_menus.item') {
            return ['paths' => self::nonEmpty([$item->path ?? '']), 'home' => false];
        }

        $id = (int) ($item->id ?? 0);
        $alias = trim((string) ($item->alias ?? ''));
        $menuItems = self::menuItemsForArticle($id);

        return [
            // Article URLs end in the alias, or in "id-alias" when ids are kept in URLs.
            'paths' => self::nonEmpty([
                $alias,
                $alias !== '' && $id > 0 ? $id . '-' . $alias : '',
                ...array_map(static fn (object $menuItem): string => (string) $menuItem->path, $menuItems),
            ]),
            'home' => array_filter($menuItems, static fn (object $menuItem): bool => (int) $menuItem->home === 1) !== [],
        ];
    }

    /**
     * Every public path of a home page: one per language, with and without index.php.
     *
     * @return string[]
     */
    public static function homePaths(): array
    {
        $base = rtrim(Uri::root(true), '/');
        $paths = [];

        foreach (['', ...LanguageRoutingDetector::getPublishedLanguageSefs()] as $sef) {
            $paths[] = $base . '/' . $sef;
            $paths[] = $base . '/index.php/' . $sef;
        }

        return $paths;
    }

    /**
     * @return string[]
     */
    private static function nonEmpty(array $paths): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn ($path): string => trim((string) $path, "/ \t\n\r"), $paths),
            static fn (string $path): bool => $path !== ''
        )));
    }

    /**
     * Rows for a state change, which only carries primary keys.
     *
     * @return object[]
     */
    public static function loadItemsByIds(string $context, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            if ($context === 'com_content.article') {
                $query = $db->getQuery(true)
                    ->select([
                        $db->quoteName('id'),
                        $db->quoteName('catid'),
                        $db->quoteName('alias'),
                        $db->quoteName('language'),
                    ])
                    ->from($db->quoteName('#__content'))
                    ->where($db->quoteName('id') . ' IN (' . implode(',', $ids) . ')');
            } else {
                $query = $db->getQuery(true)
                    ->select([
                        $db->quoteName('id'),
                        $db->quoteName('path'),
                        $db->quoteName('alias'),
                        $db->quoteName('home'),
                        $db->quoteName('link'),
                        $db->quoteName('language'),
                    ])
                    ->from($db->quoteName('#__menu'))
                    ->where($db->quoteName('id') . ' IN (' . implode(',', $ids) . ')');
            }

            $db->setQuery($query);

            return (array) $db->loadObjectList();
        } catch (\Throwable $exception) {
            return [];
        }
    }

    /**
     * @return object[]
     */
    private static function menuItemsForArticle(int $articleId): array
    {
        if ($articleId <= 0) {
            return [];
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->getQuery(true)
                ->select([$db->quoteName('path'), $db->quoteName('home')])
                ->from($db->quoteName('#__menu'))
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('path') . ' <> ' . $db->quote(''))
                ->where('('
                    . $db->quoteName('link') . ' LIKE ' . $db->quote('%view=article%&id=' . $articleId)
                    . ' OR '
                    . $db->quoteName('link') . ' LIKE ' . $db->quote('%view=article%&id=' . $articleId . '&%')
                    . ')');

            $db->setQuery($query);

            return (array) $db->loadObjectList();
        } catch (\Throwable $exception) {
            return [];
        }
    }
}
