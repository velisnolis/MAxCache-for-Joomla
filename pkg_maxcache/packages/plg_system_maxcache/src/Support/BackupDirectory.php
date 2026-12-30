<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

\defined('_JEXEC') or die;

/** Copies of .htaccess and of the Admin Tools settings, made before each change. */
final class BackupDirectory
{
    private const PATH = '/administrator/maxcache-backups';

    /** Until 0.1.49. Clearing the cache of Joomla, all of it or what has expired, deletes the files there. */
    private const OLD_PATH = '/administrator/cache/maxcache-backups';

    /** An <If> with Require in the .htaccess of the site wins over the first line, but not over the last rule. */
    private const DENY = <<<'APACHE'
        Require all denied
        <IfModule mod_rewrite.c>
            RewriteEngine On
            RewriteRule ^ - [F]
        </IfModule>

        APACHE;

    public static function ensure(): string
    {
        $dir = JPATH_ROOT . self::PATH;

        if (!DirectoryOperations::ensure($dir)) {
            throw new \RuntimeException('Could not create backup directory: ' . $dir);
        }

        // Where Apache runs as the same user as PHP, the permissions of the folder do not stop visitors.
        $deny = $dir . '/.htaccess';

        if (!is_file($deny) && @file_put_contents($deny, self::DENY) === false) {
            throw new \RuntimeException('Could not protect backup directory: ' . $dir);
        }

        return $dir;
    }

    /**
     * Moves the copies of earlier versions, and whatever else somebody kept with them.
     *
     * @throws \RuntimeException when some of them stay in the cache of Joomla
     */
    public static function rescue(): void
    {
        $old = JPATH_ROOT . self::OLD_PATH;

        if (!is_dir($old)) {
            return;
        }

        $left = 0;

        foreach (new \FilesystemIterator($old, \FilesystemIterator::SKIP_DOTS) as $item) {
            $target = self::ensure() . '/' . $item->getFilename();

            if (file_exists($target) || !@rename($item->getPathname(), $target)) {
                ++$left;
            }
        }

        if ($left > 0) {
            throw new \RuntimeException($left . ' could not be moved from ' . $old . ' to ' . JPATH_ROOT . self::PATH . '.');
        }

        @rmdir($old);
    }
}
