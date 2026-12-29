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
            $path = self::storedPath((string) $path);

            if ($path !== '') {
                array_push($endings, $path, $path . '.html');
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

            foreach ($homePaths as $path) {
                $directory = $hostDirectory . self::storedPath($path);

                foreach (is_dir($directory) ? scandir($directory) : [] as $name) {
                    if (is_file($directory . '/' . $name)) {
                        $stale[] = $directory . '/' . $name;
                    }
                }
            }
        }

        DirectoryOperations::discard($root, $stale);
    }

    /** "/company/about" as the writer stores it, or "" for the root path. */
    private static function storedPath(string $path): string
    {
        $segments = array_filter(explode('/', $path), static fn (string $segment): bool => trim($segment) !== '');

        return implode('', array_map(
            static fn (string $segment): string => '/' . CachePathBuilder::sanitizePathSegment($segment),
            $segments
        ));
    }
}
