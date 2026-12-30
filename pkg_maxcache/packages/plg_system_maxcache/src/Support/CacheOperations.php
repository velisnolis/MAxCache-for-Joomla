<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

\defined('_JEXEC') or die;

final class CacheOperations
{
    private const GENERATION_FILE = '.generation';
    /** Kept by purges. */
    private const OWN_FILES = [
        self::GENERATION_FILE,
        CacheWarmer::QUEUE_FILE,
        CacheWarmer::LOCK_FILE,
        CacheWarmer::QUEUE_LOCK_FILE,
    ];

    /**
     * @return array{exists: bool, files: int, bytes: int}
     */
    public static function stats(string $path): array
    {
        $root = self::normalizeRoot($path);

        if ($root === '' || !is_dir($root) || is_link($root)) {
            return [
                'exists' => false,
                'files' => 0,
                'bytes' => 0,
            ];
        }

        $files = 0;
        $bytes = 0;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $item) {
                // Names with a dot are notes of the plugin or files being written.
                if (!$item->isFile() || $item->isLink() || str_starts_with($item->getFilename(), '.')) {
                    continue;
                }

                ++$files;
                $bytes += max(0, (int) $item->getSize());
            }
        } catch (\UnexpectedValueException $exception) {
            // Return the readable portion instead of making status unusable.
        }

        return [
            'exists' => true,
            'files' => $files,
            'bytes' => $bytes,
        ];
    }

    /**
     * @return array{files: int, samples: list<string>, unreadable: int}
     */
    public static function joomlaFormTokenArtifacts(string $path, int $sampleLimit = 5): array
    {
        $root = self::normalizeRoot($path);
        $result = [
            'files' => 0,
            'samples' => [],
            'unreadable' => 0,
        ];

        if ($root === '' || !is_dir($root) || is_link($root)) {
            return $result;
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $item) {
                if (
                    !$item->isFile()
                    || $item->isLink()
                    || !str_ends_with(strtolower($item->getFilename()), '.html')
                ) {
                    continue;
                }

                $body = @file_get_contents($item->getPathname());

                if ($body === false) {
                    ++$result['unreadable'];
                    continue;
                }

                if (!ResponseSafety::containsJoomlaFormToken($body) && !ResponseSafety::containsScriptOptionToken($body)) {
                    continue;
                }

                ++$result['files'];

                if (\count($result['samples']) < max(0, $sampleLimit)) {
                    $result['samples'][] = ltrim(substr($item->getPathname(), \strlen($root)), '/');
                }
            }
        } catch (\UnexpectedValueException $exception) {
            ++$result['unreadable'];
        }

        return $result;
    }

    /**
     * @return array{root: string, removed: bool, files: int, bytes: int}
     */
    public static function purge(string $path, ?string $siteRoot = null): array
    {
        $root = self::normalizeRoot($path);

        if (!self::isSafeRoot($root, $siteRoot)) {
            throw new \RuntimeException('Refusing to purge unsafe MAx Cache root: ' . ($root !== '' ? $root : '(empty)'));
        }

        if (!is_dir($root)) {
            return [
                'root' => $root,
                'removed' => false,
                'files' => 0,
                'bytes' => 0,
            ];
        }

        self::renewGeneration($root);
        // Apache must be able to enter the root; versions before 0.1.40 could create it closed.
        @chmod($root, 0755);
        $paths = [];

        // The root itself stays, with the leftovers of any interrupted purge removed.
        foreach (new \FilesystemIterator($root, \FilesystemIterator::SKIP_DOTS) as $item) {
            if (!\in_array($item->getFilename(), self::OWN_FILES, true)) {
                $paths[] = $item->getPathname();
            }
        }

        return ['root' => $root, 'removed' => true] + DirectoryOperations::discard($root, $paths);
    }

    /**
     * Purges the root and deletes it too, once nothing is going to be stored any more.
     *
     * @throws \RuntimeException when something is left in it
     */
    public static function remove(string $path, string $siteRoot): void
    {
        $root = self::purge($path, $siteRoot)['root'];

        foreach (self::OWN_FILES as $file) {
            @unlink($root . '/' . $file);
        }

        if (!@rmdir($root) && is_dir($root)) {
            throw new \RuntimeException('That folder could not be deleted.');
        }
    }

    /**
     * Identifies the last purge. A page rendered before it must not be stored after it:
     * it may hold the content that the purge was removing, and stored pages do not expire.
     */
    public static function generation(string $path): string
    {
        return (string) @file_get_contents(self::normalizeRoot($path) . '/' . self::GENERATION_FILE);
    }

    /** Call before removing anything, so that pages being rendered are not stored. */
    public static function renewGeneration(string $path): void
    {
        AtomicFileWriter::write(self::normalizeRoot($path) . '/' . self::GENERATION_FILE, bin2hex(random_bytes(8)), 0600);
    }

    public static function isSafeRoot(string $path, ?string $siteRoot = null): bool
    {
        $root = self::normalizeRoot($path);

        if ($root === '' || !str_starts_with($root, '/') || is_link($root)) {
            return false;
        }

        $resolved = realpath($root);
        $candidate = $resolved !== false && $resolved !== '/' ? rtrim($resolved, '/') : $root;
        $dangerous = [
            '/',
            '/tmp',
            '/var',
            '/etc',
            '/home',
            '/root',
            '/usr',
            '/bin',
            '/sbin',
            '/opt',
            '/boot',
            '/dev',
            '/proc',
            '/sys',
            '/run',
            '/var/log',
        ];

        if (\in_array($candidate, $dangerous, true)) {
            return false;
        }

        if ($siteRoot !== null && $siteRoot !== '') {
            $resolvedSiteRoot = realpath($siteRoot);

            // Neither the site nor a folder that contains it.
            if ($resolvedSiteRoot !== false && str_starts_with(rtrim($resolvedSiteRoot, '/') . '/', $candidate . '/')) {
                return false;
            }
        }

        return true;
    }

    private static function normalizeRoot(string $path): string
    {
        $path = trim($path);

        if ($path === '/') {
            return '/';
        }

        return rtrim($path, '/');
    }
}
