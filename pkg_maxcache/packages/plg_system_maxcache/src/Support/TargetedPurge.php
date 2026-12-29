<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

\defined('_JEXEC') or die;

/**
 * Removes the stored pages of specific paths under every known host.
 */
final class TargetedPurge
{
    /**
     * @param string[] $hosts
     * @param string[] $paths     Path endings, as in the menu ("/company/about") or an article
     *                            alias. They match under any language prefix, category path or
     *                            index.php/, with or without .html, and include their children.
     * @param string[] $homePaths Full public paths whose own page is removed, without children.
     */
    public static function purge(string $root, array $hosts, array $paths, array $homePaths = []): void
    {
        $root = rtrim($root, '/');

        if ($root === '' || !is_dir($root)) {
            return;
        }

        // First of all: a page stored after the search below would be missed.
        CacheOperations::renewGeneration($root);
        $endings = [];

        foreach ($paths as $path) {
            foreach (self::storedPaths((string) $path) as $stored) {
                if ($stored !== '') {
                    array_push($endings, $stored, $stored . '.html');
                }
            }
        }

        $stale = [];

        foreach ($hosts as $host) {
            $hostDirectory = $root . '/' . CachePathBuilder::sanitizePathSegment($host);

            foreach (DirectoryOperations::listDirectories($hostDirectory) as $directory) {
                $stored = substr($directory, \strlen($hostDirectory));

                foreach ($endings as $ending) {
                    if (str_ends_with($stored, $ending)) {
                        $stale[] = $directory;
                        break;
                    }
                }
            }

            foreach (array_merge(...array_map(self::storedPaths(...), array_values($homePaths))) as $path) {
                $directory = $hostDirectory . $path;

                foreach (is_dir($directory) ? scandir($directory) : [] as $name) {
                    if (is_file($directory . '/' . $name)) {
                        $stale[] = $directory . '/' . $name;
                    }
                }
            }
        }

        DirectoryOperations::discard($root, $stale);
    }

    /**
     * "/company/about" as the writer stores it in each server mode, or "" for the root path.
     * Both are purged: pages stored before the mode changed would come back with it.
     *
     * @return string[]
     */
    private static function storedPaths(string $path): array
    {
        $segments = array_filter(explode('/', $path), static fn (string $segment): bool => trim($segment) !== '');
        $names = [array_map(CachePathBuilder::sanitizePathSegment(...), $segments)];
        $decoded = array_map(CachePathBuilder::decodePathSegment(...), $segments);

        if (!\in_array(null, $decoded, true)) {
            $names[] = $decoded;
        }

        return array_values(array_unique(array_map(
            static fn (array $names): string => $names === [] ? '' : '/' . implode('/', $names),
            $names
        )));
    }
}
