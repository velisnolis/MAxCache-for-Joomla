<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

\defined('_JEXEC') or die;

/**
 * Takes the server block and the stored pages out of a site that is about to lose the plugin.
 */
final class Uninstaller
{
    /**
     * One failure does not stop the rest: Joomla goes on with the uninstall anyway.
     *
     * @return string[] What is left to finish by hand
     */
    public static function run(string $cacheRoot): array
    {
        $lines = 'the lines from "' . HtaccessManager::BEGIN_MARKER . '" to "' . HtaccessManager::END_MARKER . '"';
        $pending = [];

        foreach ([
            // Never "the contents of": a mistaken cache root can be the folder of the site.
            'Delete the pages that MAx Cache stored in ' . $cacheRoot . ': the server may still be answering with them.'
                => static fn () => CacheOperations::remove($cacheRoot, JPATH_ROOT),
            'Delete ' . $lines . ' of ' . HtaccessManager::getHtaccessPath() . '.'
                => static fn () => HtaccessManager::removeManagedBlock(),
            'Delete ' . $lines . ' of the custom rules at the bottom of the Admin Tools .htaccess Maker.'
                => static fn () => AdminToolsManager::forgetSnippet($cacheRoot),
        ] as $byHand => $step) {
            try {
                $step();
            } catch (\Throwable $exception) {
                $pending[] = 'MAx Cache could not be removed completely. ' . $byHand . ' ' . $exception->getMessage();
            }
        }

        return $pending;
    }
}
