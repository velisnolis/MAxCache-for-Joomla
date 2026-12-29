<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

\defined('_JEXEC') or die;

final class DirectoryOperations
{
    /** Directories inside the cache root waiting to be deleted; never served. */
    public const TRASH_PREFIX = '.purge-';

    public static function ensure(string $path, int $permissions = 0750): bool
    {
        return is_dir($path) || (@mkdir($path, $permissions, true) && is_dir($path));
    }

    public static function ensurePublicCache(string $path): bool
    {
        // Apache may read as a different user from PHP. A restrictive PHP umask
        // must not remove traversal permissions from new public cache paths.
        $originalUmask = umask(0);

        try {
            return self::ensure($path, 0755);
        } finally {
            umask($originalUmask);
        }
    }

    /**
     * @return list<string>
     */
    public static function listDirectories(string $root): array
    {
        if (!is_dir($root) || is_link($root)) {
            return [];
        }

        $directories = [];

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    $directories[] = $item->getPathname();
                }
            }
        } catch (\UnexpectedValueException $exception) {
            return $directories;
        }

        return $directories;
    }

    /**
     * Takes files and directories out of the cache at once, then deletes them.
     *
     * Deleting a tree in place fails when a visitor stores a page in it meanwhile, and
     * leaves a half-purged cache being served. After the rename nobody writes in it.
     *
     * @param string[] $paths Existing paths below $root; children of another one are allowed.
     *
     * @return array{files: int, bytes: int}
     *
     * @throws \RuntimeException when a path could not be taken out and is still served
     */
    public static function discard(string $root, array $paths): array
    {
        $removed = ['files' => 0, 'bytes' => 0];

        if ($paths === []) {
            return $removed;
        }

        $trash = rtrim($root, '/') . '/' . self::TRASH_PREFIX . bin2hex(random_bytes(6));

        if (!@mkdir($trash, 0700)) {
            throw new \RuntimeException('Could not write in the MAx Cache directory: ' . $root);
        }

        $failed = null;

        foreach (array_values($paths) as $index => $path) {
            if (!@rename($path, $trash . '/' . $index)) {
                clearstatcache(true, $path);
                // Gone already: inside a parent moved before, or taken by another purge.
                $failed ??= file_exists($path) || is_link($path) ? $path : null;
            }
        }

        try {
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($trash, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($item->getPathname());
                    continue;
                }

                $size = $item->isLink() ? 0 : (int) @$item->getSize();

                if (@unlink($item->getPathname())) {
                    ++$removed['files'];
                    $removed['bytes'] += $size;
                }
            }
        } catch (\RuntimeException $exception) {
            // Another purge took over this directory; it is no longer served either way.
        }

        @rmdir($trash);

        if ($failed !== null) {
            throw new \RuntimeException('Could not remove from MAx Cache: ' . $failed);
        }

        return $removed;
    }

    public static function delete(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }

        if (!is_dir($path)) {
            return true;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $item) {
                $itemPath = $item->getPathname();

                if ($item->isLink() || $item->isFile()) {
                    if (!@unlink($itemPath)) {
                        return false;
                    }

                    continue;
                }

                if (!@rmdir($itemPath)) {
                    return false;
                }
            }
        } catch (\UnexpectedValueException $exception) {
            return false;
        }

        return @rmdir($path);
    }
}
