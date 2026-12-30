<?php

/**
 * @package     Joomla.Package
 * @subpackage  pkg_maxcache
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerScript;
use Joomla\Database\DatabaseInterface;
use Vendor\Plugin\System\Maxcache\Support\BackupDirectory;
use Vendor\Plugin\System\Maxcache\Support\CacheOperations;
use Vendor\Plugin\System\Maxcache\Support\Uninstaller;

final class Pkg_MaxcacheInstallerScript extends InstallerScript
{
    private const MOD_MAXCACHE_MODULE_PATHS = [
        '/etc/apache2/modules/mod_maxcache.so',
        '/usr/lib64/apache2/modules/mod_maxcache.so',
        '/usr/lib64/httpd/modules/mod_maxcache.so',
    ];

    public function postflight(string $type, $parent): bool
    {
        $this->applyDetectedLanguageDefaults($type);
        $this->removeUnservedPages($type);
        $this->rescueBackups($type);
        $this->enableCompanionPlugins($type);
        $this->moveMaxcachePluginToLast();
        $this->invalidatePluginMetadataCache($type);

        return true;
    }

    private function invalidatePluginMetadataCache(string $type): void
    {
        if (!\in_array($type, ['install', 'update'], true)) {
            return;
        }

        try {
            Factory::getCache('com_plugins', 'callback')->clean();
        } catch (\Throwable $exception) {
            // Keep installation resilient if Joomla's plugin metadata cache cannot be cleaned.
        }
    }

    private function enableCompanionPlugins(string $type): void
    {
        if (!\in_array($type, ['install', 'update'], true)) {
            return;
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            foreach (
                [
                    ['folder' => 'console', 'element' => 'maxcache'],
                    ['folder' => 'ajax', 'element' => 'maxcachefragment'],
                ] as $plugin
            ) {
                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('enabled') . ' = 1')
                    ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                    ->where($db->quoteName('folder') . ' = ' . $db->quote($plugin['folder']))
                    ->where($db->quoteName('element') . ' = ' . $db->quote($plugin['element']));

                $db->setQuery($query);
                $db->execute();
            }
        } catch (\Throwable $exception) {
            // Keep installation resilient if companion plugins cannot be enabled automatically.
        }
    }

    public function uninstall($parent): bool
    {
        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $plugin = $this->loadSystemPlugin($db);
            $params = json_decode((string) ($plugin->params ?? ''), true);

            // From here on no visit stores a page, not even one that is being rendered now.
            $db->setQuery($db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('enabled') . ' = 0')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache')));
            $db->execute();

            $pending = Uninstaller::run((string) ($params['cache_root'] ?? $this->recommendedCacheRoot()));
        } catch (\Throwable $exception) {
            $pending = ['MAx Cache could not remove its server rules and stored pages: ' . $exception->getMessage()];
        }

        foreach ($pending as $message) {
            Factory::getApplication()->enqueueMessage($message, 'warning');
        }

        return true;
    }

    private function loadSystemPlugin(DatabaseInterface $db): ?object
    {
        $db->setQuery($db->getQuery(true)
            ->select([$db->quoteName('enabled'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache')));

        return $db->loadObject();
    }

    private function applyDetectedLanguageDefaults(string $type): void
    {
        if (!\in_array($type, ['install', 'update'], true)) {
            return;
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->getQuery(true)
                ->select([$db->quoteName('extension_id'), $db->quoteName('params'), $db->quoteName('enabled')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache'));

            $db->setQuery($query);
            $plugin = $db->loadObject();

            if (!$plugin || empty($plugin->extension_id)) {
                return;
            }

            $params = json_decode((string) ($plugin->params ?? '{}'), true);

            if (!\is_array($params)) {
                $params = [];
            }

            $shouldSave = $this->normalizeEscapedTextareaDefaults($params);

            if ($this->shouldApplyDetectedDefaults($type, $plugin, $params)) {
                $detected = $this->detectLanguageRoutingProfile($db);
                $params['cache_root'] = $this->recommendedCacheRoot();
                $params['path_mode'] = $detected['recommended_path_mode'];
                $params['vary_language'] = $detected['recommended_vary_language'];
                $params['autodetected_language_routing'] = $detected['state'];
                $params['server_snippet_mode'] = $this->detectModMaxcacheAvailability() ? 'mod_maxcache' : 'apache';
                $shouldSave = true;
            }

            if (!$shouldSave) {
                return;
            }

            $plugin->params = json_encode($params, JSON_UNESCAPED_SLASHES);
            $db->updateObject('#__extensions', $plugin, 'extension_id');
        } catch (\Throwable $exception) {
            // Keep installation resilient if defaults could not be inferred.
        }
    }

    /**
     * Pages of earlier versions that the server must not find or never looks for. All of them if
     * the plugin is disabled: before 0.1.47, disabling it left them being served.
     */
    private function removeUnservedPages(string $type): void
    {
        if ($type !== 'update') {
            return;
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $plugin = $this->loadSystemPlugin($db);
            $params = json_decode((string) ($plugin->params ?? ''), true);
            $cacheRoot = (string) ($params['cache_root'] ?? '');

            if ($plugin !== null && (int) $plugin->enabled !== 1 && is_dir($cacheRoot)) {
                CacheOperations::purge($cacheRoot, JPATH_ROOT);

                return;
            }

            self::deleteUnservedPages($cacheRoot);
        } catch (\Throwable $exception) {
            Factory::getApplication()->enqueueMessage(
                'MAx Cache could not remove the pages stored by an earlier version. Purge the whole cache: ' . $exception->getMessage(),
                'warning'
            );
        }
    }

    private function rescueBackups(string $type): void
    {
        if ($type !== 'update') {
            return;
        }

        try {
            BackupDirectory::rescue();
        } catch (\Throwable $exception) {
            Factory::getApplication()->enqueueMessage(
                'MAx Cache could not move all its copies of .htaccess out of the cache of Joomla, which deletes them when it is cleared. '
                    . 'Move them by hand. ' . $exception->getMessage(),
                'warning'
            );
        }
    }

    /**
     * - The home page of /index.php, stored before 0.1.45: the server gave it to visitors of
     *   every URL without a stored page. Pages below /index.php/ belong to sites without URL
     *   rewriting and are correct.
     * - Names with percent codes in upper case, or for signs that browsers do not encode,
     *   stored before 0.1.46: no server looks for them, and purges no longer cover them.
     */
    public static function deleteUnservedPages(string $cacheRoot): int
    {
        $deleted = 0;

        if ($cacheRoot === '' || !is_dir($cacheRoot)) {
            return $deleted;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($cacheRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );

        foreach ($items as $item) {
            $path = $item->getPathname();
            $oldName = preg_match('/%(?:[0-9][A-F]|[A-F][0-9A-F]|2[146-9]|40)/', substr($path, \strlen($cacheRoot))) === 1;

            if ($item->isDir() && !$item->isLink()) {
                if ($oldName) {
                    @rmdir($path);
                }

                continue;
            }

            if (preg_match('#/index[^/]*\.html(?:_gzip)?$#', $path) !== 1
                || (!$oldName && basename(\dirname($path)) !== 'index.php')) {
                continue;
            }

            if (!@unlink($path) && is_file($path)) {
                throw new \RuntimeException('Could not delete ' . $path);
            }

            $deleted++;
        }

        return $deleted;
    }

    private function normalizeEscapedTextareaDefaults(array &$params): bool
    {
        $changed = false;

        foreach (['bypass_cookies', 'site_hosts', 'allowed_query_params', 'tracking_query_params', 'exclude'] as $key) {
            if (!isset($params[$key]) || !\is_string($params[$key])) {
                continue;
            }

            if (!str_contains($params[$key], '\n')) {
                continue;
            }

            $params[$key] = str_replace('\n', "\n", $params[$key]);
            $changed = true;
        }

        return $changed;
    }

    private function shouldApplyDetectedDefaults(string $type, object $plugin, array $params): bool
    {
        if ($type === 'install') {
            return true;
        }

        $cacheRoot = (string) ($params['cache_root'] ?? '/var/cache/joomla-maxcache');
        $pathMode = (string) ($params['path_mode'] ?? 'host-sef');
        $varyLanguage = (int) ($params['vary_language'] ?? 0);
        $snippetMode = (string) ($params['server_snippet_mode'] ?? 'apache');
        $siteHosts = trim((string) ($params['site_hosts'] ?? ''));
        $exclude = trim((string) ($params['exclude'] ?? ''));
        $excludeMenuItems = $params['exclude_menu_items'] ?? [];
        $enabled = (int) ($plugin->enabled ?? 0) === 1;

        if ($enabled) {
            return false;
        }

        if (!\in_array($cacheRoot, ['/var/cache/joomla-maxcache', $this->recommendedCacheRoot()], true)) {
            return false;
        }

        if ($pathMode !== 'host-sef' || $varyLanguage !== 0 || $snippetMode !== 'apache') {
            return false;
        }

        if ($siteHosts !== '' || $exclude !== '') {
            return false;
        }

        return empty($excludeMenuItems);
    }

    private function recommendedCacheRoot(): string
    {
        return rtrim(JPATH_ROOT, '/') . '/maxcache';
    }

    private function detectLanguageRoutingProfile(DatabaseInterface $db): array
    {
        $query = $db->getQuery(true)
            ->select([$db->quoteName('enabled'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('languagefilter'));
        $db->setQuery($query);
        $languageFilter = $db->loadAssoc() ?: [];
        $languageFilterEnabled = (int) ($languageFilter['enabled'] ?? 0) === 1;
        $languageFilterParams = json_decode((string) ($languageFilter['params'] ?? '{}'), true) ?: [];

        $query = $db->getQuery(true)
            ->select([$db->quoteName('lang_code'), $db->quoteName('sef')])
            ->from($db->quoteName('#__languages'))
            ->where($db->quoteName('published') . ' = 1')
            ->order($db->quoteName('lang_id') . ' ASC');
        $db->setQuery($query);
        $languages = (array) $db->loadAssocList();

        $profileClass = '\\Vendor\\Plugin\\System\\Maxcache\\Support\\LanguageRoutingProfile';
        $profilePath = JPATH_ROOT . '/plugins/system/maxcache/src/Support/LanguageRoutingProfile.php';

        if (!class_exists($profileClass) && is_file($profilePath)) {
            require_once $profilePath;
        }

        return class_exists($profileClass)
            ? $profileClass::detect($languageFilterEnabled, $languageFilterParams, $languages)
            : $this->fallbackLanguageRoutingProfile($languageFilterEnabled, $languageFilterParams, $languages);
    }

    private function fallbackLanguageRoutingProfile(bool $languageFilterEnabled, array $languageFilterParams, array $languages): array
    {
        $removeDefaultPrefix = (int) ($languageFilterParams['remove_default_prefix'] ?? 0) === 1;
        $languageSefs = array_values(array_unique(array_filter(array_map(
            static fn (array $language): string => strtolower(trim((string) ($language['sef'] ?? ''))),
            $languages
        ))));
        $publishedLanguages = count($languageSefs);

        if ($languageFilterEnabled && $publishedLanguages >= 1 && !$removeDefaultPrefix) {
            return [
                'state' => 'prefixed',
                'recommended_path_mode' => 'host-language-sef',
                'recommended_vary_language' => 1,
                'language_sefs' => $languageSefs,
            ];
        }

        if ($languageFilterEnabled && $publishedLanguages > 1 && $removeDefaultPrefix) {
            return [
                'state' => 'partially_prefixed',
                'recommended_path_mode' => 'host-language-sef',
                'recommended_vary_language' => 1,
                'language_sefs' => $languageSefs,
            ];
        }

        return [
            'state' => 'single_language',
            'recommended_path_mode' => 'host-sef',
            'recommended_vary_language' => 0,
            'language_sefs' => $languageSefs,
        ];
    }

    private function moveMaxcachePluginToLast(): void
    {
        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->getQuery(true)
                ->select([$db->quoteName('extension_id'), $db->quoteName('ordering')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache'));

            $db->setQuery($query);
            $plugin = $db->loadObject();

            if (!$plugin || empty($plugin->extension_id)) {
                return;
            }

            $query = $db->getQuery(true)
                ->select('MAX(' . $db->quoteName('ordering') . ')')
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('extension_id') . ' <> ' . (int) $plugin->extension_id);

            $db->setQuery($query);
            $maxOrdering = (int) $db->loadResult();

            $plugin->ordering = $maxOrdering + 1;
            $db->updateObject('#__extensions', $plugin, 'extension_id');
        } catch (\Throwable $exception) {
            // Leave install/update successful even if ordering could not be adjusted.
        }
    }

    private function detectModMaxcacheAvailability(): bool
    {
        foreach (self::MOD_MAXCACHE_MODULE_PATHS as $path) {
            if (is_readable($path)) {
                return true;
            }
        }

        return false;
    }
}
