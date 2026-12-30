<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Extension;

use Joomla\CMS\Event\Application\AfterRenderEvent;
use Joomla\CMS\Event\Application\AfterRouteEvent;
use Joomla\CMS\Event\Application\BeforeRespondEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\PageCache\GetKeyEvent;
use Joomla\CMS\Event\PageCache\IsExcludedEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Router\SiteRouter;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Table\Extension as ExtensionTable;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherAwareInterface;
use Joomla\Event\DispatcherAwareTrait;
use Joomla\Event\Event;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;
use Vendor\Plugin\System\Maxcache\Support\AdminPurgeButton;
use Vendor\Plugin\System\Maxcache\Support\AdminToolsManager;
use Vendor\Plugin\System\Maxcache\Support\AtomicFileWriter;
use Vendor\Plugin\System\Maxcache\Support\BuiltInExclusions;
use Vendor\Plugin\System\Maxcache\Support\BypassCookieNames;
use Vendor\Plugin\System\Maxcache\Support\CachePathBuilder;
use Vendor\Plugin\System\Maxcache\Support\CacheOperations;
use Vendor\Plugin\System\Maxcache\Support\CacheWarmer;
use Vendor\Plugin\System\Maxcache\Support\DirectoryOperations;
use Vendor\Plugin\System\Maxcache\Support\HtaccessManager;
use Vendor\Plugin\System\Maxcache\Support\JoomlaCacheCleaner;
use Vendor\Plugin\System\Maxcache\Support\LanguageRoutingDetector;
use Vendor\Plugin\System\Maxcache\Support\RegexPatternMatcher;
use Vendor\Plugin\System\Maxcache\Support\RegularLabsCacheCleanerConfigurator;
use Vendor\Plugin\System\Maxcache\Support\RegularLabsCacheCleanerDetector;
use Vendor\Plugin\System\Maxcache\Support\ResponseSafety;
use Vendor\Plugin\System\Maxcache\Support\ScheduledChanges;
use Vendor\Plugin\System\Maxcache\Support\SiteHostDetector;
use Vendor\Plugin\System\Maxcache\Support\SnippetApplier;
use Vendor\Plugin\System\Maxcache\Support\SnippetParams;
use Vendor\Plugin\System\Maxcache\Support\SystemCacheStatus;
use Vendor\Plugin\System\Maxcache\Support\SystemCacheSettings;

\defined('_JEXEC') or die;

final class Maxcache extends CMSPlugin implements SubscriberInterface, DispatcherAwareInterface
{
    use DispatcherAwareTrait;

    private const SNIPPET_STATUS_CACHE_KEY = 'plg_system_maxcache.snippet_status_cache';
    private const SNIPPET_STATUS_CACHE_TTL = 300;

    /** The parts of Joomla whose changes visitors can see. Others clean their caches in the background. */
    private const PUBLIC_COMPONENTS = [
        'com_banners', 'com_categories', 'com_config', 'com_contact', 'com_content', 'com_fields', 'com_languages',
        'com_menus', 'com_modules', 'com_newsfeeds', 'com_plugins', 'com_tags', 'com_templates',
    ];

    /** Saved by YOOtheme without any event. Clearing its cache deletes images that stored pages show. */
    private const YOOTHEME_CHANGES = [
        'customizer', 'module', 'builder/template', 'builder/template/reorder', 'theme/style', 'import', 'cache/clear',
    ];

    private ?SiteRouter $router;
    private bool $eligible = false;
    private ?string $targetPath = null;
    private ?string $gzipPath = null;
    private string $purgeGeneration = '';
    private ?string $rejectionReason = null;
    private bool $warming = false;

    public function __construct(array $config, ?SiteRouter $router = null)
    {
        parent::__construct($config);

        $this->router = $router;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterInitialise' => 'onAfterInitialise',
            'onAfterRoute' => 'onAfterRoute',
            'onAfterRender' => 'onAfterRender',
            // Run after other onBeforeRespond listeners, so the stored artifact and
            // the privacy check see the final body and headers.
            'onBeforeRespond' => ['onBeforeRespond', Priority::MIN],
            // YOOtheme saves its templates in this event.
            'onAfterRespond' => ['onAfterRespond', Priority::MIN],
            // Custom fields are saved in this event too.
            'onContentAfterSave' => ['onContentChange', Priority::MIN],
            'onContentChangeState' => 'onContentChange',
            'onContentAfterDelete' => 'onContentChange',
            'onContentCleanCache' => 'onContentCleanCache',
            'onApplicationAfterSave' => 'onApplicationAfterSave',
            'onExtensionAfterSave' => 'onExtensionAfterSave',
            'onMaxcachePurgeAll' => 'onMaxcachePurgeAll',
            'onTableAfterStore' => 'onExtensionTableChange',
            'onTableAfterPublish' => 'onExtensionTableChange',
        ];
    }

    /**
     * Joomla says nothing when a start or end date comes: the first request after it purges. Here
     * and not in onAfterRoute, which Joomla does not reach when the address does not exist.
     */
    public function onAfterInitialise(Event $event): void
    {
        try {
            if ($this->isScheduledChangeDue()) {
                $this->purgeAll();
            }
        } catch (\Throwable $exception) {
            // Never answer a visitor with an error page for this; the next request tries again.
        }
    }

    /** Also notes the next date, if nobody has done it since the last purge. */
    private function isScheduledChangeDue(): bool
    {
        try {
            return $this->purgesOnChange()
                && ScheduledChanges::isDue(rtrim((string) $this->params->get('cache_root', '/var/cache/joomla-maxcache'), '/'));
        } catch (\Throwable $exception) {
            return false;
        }
    }

    public function onAfterRoute(AfterRouteEvent $event): void
    {
        $this->warnIfPluginOrderingIsNotLast();

        if ($this->handleAdminHtaccessAction()) {
            return;
        }

        $this->handleScheduledFullRegeneration();

        $this->resetRequestState();
        $this->importPagecachePlugins();

        if (!$this->appStateSupportsCaching()) {
            $this->markRejected('app-state');
            return;
        }

        if (!$this->isHtmlRequest()) {
            $this->markRejected('non-html');
            return;
        }

        if ($this->isExcludedMenuItem()) {
            $this->markRejected('excluded-menu-item');
            return;
        }

        if ($this->isExcludedUrl()) {
            $this->markRejected('excluded-url');
            return;
        }

        if ($this->isExcludedByPagecachePlugins()) {
            $this->markRejected('pagecache-plugin');
            return;
        }

        if ($this->hasBypassCookie()) {
            $this->markRejected('bypass-cookie');
            return;
        }

        if ($this->hasReservedBypassQuery()) {
            $this->markRejected('reserved-query');
            return;
        }

        if (!$this->hasNoQueryString()) {
            $this->markRejected('query-params');
            return;
        }

        $this->targetPath = $this->buildTargetPath();

        if ($this->targetPath === null) {
            $this->markRejected('path-build');
            return;
        }

        $this->gzipPath = $this->params->get('write_gzip', 0) ? $this->targetPath . '_gzip' : null;
        $this->purgeGeneration = CacheOperations::generation((string) $this->params->get('cache_root', '/var/cache/joomla-maxcache'));
        // This request may have purged. Note the next date before rendering: the next visit may come after it.
        $this->isScheduledChangeDue();
        $this->eligible = true;
        $this->emitDebugHeaders('eligible');
    }

    public function onAfterRender(AfterRenderEvent $event): void
    {
        if ($this->shouldRenderAdminPurgeButton()) {
            $this->injectAdminPurgeButton();
        }

        if (!$this->eligible) {
            return;
        }

        // Store a single canonical representation and let the server decide whether
        // to return the plain or precompressed artifact.
        $this->getApplication()->set('gzip', false);
    }

    public function onBeforeRespond(BeforeRespondEvent $event): void
    {
        if (!$this->eligible) {
            return;
        }

        $app = $this->getApplication();

        // Inspect explicit response policy before Joomla adds its generic browser
        // cache headers inside respond(). Never turn a private response into a
        // public static artifact, and send safety/debug headers before the body.
        if (ResponseSafety::hasPrivateCacheControl($app->getHeaders())) {
            $this->rejectResponse('private-response');
            return;
        }

        if (!$this->appStateSupportsCaching() || !$this->responseSupportsStaticWrite()) {
            $this->rejectResponse('response-state');
            return;
        }

        // Ask the pagecache plugins again now that the page is rendered. Listeners
        // such as RSForm! Pro's only know they must exclude the page once their
        // form has been displayed, which is after onAfterRoute.
        $deferFormTokens = (bool) (int) $this->params->get('cache_form_pages', 0);

        if ($this->isExcludedByPagecachePlugins() && !($deferFormTokens && $this->isExcludedOnlyByRsformForm())) {
            $this->rejectResponse('pagecache-plugin');
            return;
        }

        $body = (string) $app->getBody();

        if ($body === '') {
            return;
        }

        if (!$deferFormTokens && ResponseSafety::containsJoomlaFormToken($body)) {
            $this->rejectResponse('csrf-token-in-response');
            return;
        }

        // A page stored now would be served for good.
        if ($this->isDisabled()) {
            $this->emitDebugHeaders('disabled');
            return;
        }

        $directory = \dirname($this->targetPath);

        if (!DirectoryOperations::ensurePublicCache($directory)) {
            $this->emitDebugHeaders('mkdir-failed');
            return;
        }

        $artifact = $this->buildArtifactBody($body, $deferFormTokens, $rejection);

        if ($artifact === null) {
            $this->rejectResponse($rejection);
            return;
        }

        // The first page of a new cache root has just created it: the date could not be noted before.
        $this->isScheduledChangeDue();

        // The content was read before the purge: storing it would bring the old page back.
        if (CacheOperations::generation((string) $this->params->get('cache_root', '/var/cache/joomla-maxcache')) !== $this->purgeGeneration) {
            $this->emitDebugHeaders('purged-meanwhile');
            return;
        }

        if (!AtomicFileWriter::write($this->targetPath, $artifact)) {
            $this->emitDebugHeaders('write-failed');
            return;
        }

        if ($this->gzipPath !== null) {
            $gzip = gzencode($artifact, 6);

            if ($gzip !== false && !AtomicFileWriter::write($this->gzipPath, $gzip)) {
                $this->emitDebugHeaders('gzip-write-failed');
                return;
            }
        }

        $this->emitDebugHeaders('stored');
    }

    private function buildArtifactBody(string $body, bool $deferFormTokens, ?string &$rejection = null): ?string
    {
        // The live response keeps the visitor's own token. A shared artifact must
        // not hand one guest session's token to every visitor: blank it and let the
        // browser fetch a fresh token only when a request actually needs one.
        $artifact = ResponseSafety::removeScriptOptionToken($body, $removed);
        $deferred = 0;

        if ($deferFormTokens) {
            $artifact = ResponseSafety::deferFormTokens($artifact, $deferred);

            // The token is also used outside its hidden input, where it cannot be
            // replaced safely.
            if ($artifact === null || ResponseSafety::containsJoomlaFormToken($artifact)) {
                $rejection = 'csrf-token-in-response';

                return null;
            }
        }

        if ($removed === 0 && $deferred === 0) {
            return $artifact;
        }

        $loader = $this->buildTokenRefreshScriptTag();
        $position = stripos($artifact, '</head>');

        if ($loader === '' || $position === false) {
            $rejection = 'csrf-refresh-unavailable';

            return null;
        }

        return substr_replace($artifact, $loader . "\n", $position, 0);
    }

    private function buildTokenRefreshScriptTag(): string
    {
        $file = JPATH_ROOT . '/media/plg_system_maxcache/js/csrf-refresh.js';

        if (!is_file($file) || !is_readable($file) || !PluginHelper::isEnabled('ajax', 'maxcachefragment')) {
            return '';
        }

        $root = rtrim(Uri::root(true), '/');
        $src = $root . '/media/plg_system_maxcache/js/csrf-refresh.js?' . substr((string) md5_file($file), 0, 8);
        $endpoint = $root . '/index.php?option=com_ajax&plugin=maxcachefragment&format=raw&maxcache_task=token';

        return '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" defer'
            . ' data-maxcache-token-endpoint="' . htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8') . '"></script>';
    }

    private function rejectResponse(string $reason): void
    {
        $this->eligible = false;
        $this->removeCurrentArtifacts();
        $this->getApplication()->allowCache(false);
        $this->getApplication()->setHeader('Cache-Control', 'private, no-store, no-cache, must-revalidate', true);
        $this->markRejected($reason);
    }

    private function removeCurrentArtifacts(): void
    {
        // An old gzip artifact can remain after write_gzip has been switched off.
        $gzipPath = $this->targetPath !== null ? $this->targetPath . '_gzip' : null;

        foreach ([$this->targetPath, $gzipPath] as $path) {
            if ($path === null || !is_file($path)) {
                continue;
            }

            @unlink($path);
        }
    }

    private function warnIfPluginOrderingIsNotLast(): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        if (
            !$app->isClient('administrator')
            || $input->getCmd('option') !== 'com_plugins'
            || !\in_array($input->getCmd('view'), ['plugin', 'plugins'], true)
            || $input->getInt('extension_id') <= 0
        ) {
            return;
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->getQuery(true)
                ->select($db->quoteName('extension_id'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache'));

            $db->setQuery($query);
            $maxcacheExtensionId = (int) $db->loadResult();

            if ($maxcacheExtensionId <= 0 || $input->getInt('extension_id') !== $maxcacheExtensionId) {
                return;
            }

            $query = $db->getQuery(true)
                ->select([$db->quoteName('extension_id'), $db->quoteName('name'), $db->quoteName('ordering')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('enabled') . ' = 1')
                ->order($db->quoteName('ordering') . ' DESC, ' . $db->quoteName('extension_id') . ' DESC');

            $db->setQuery($query, 0, 1);
            $last = $db->loadObject();

            if (!$last || (int) $last->extension_id === $maxcacheExtensionId) {
                return;
            }

            $app->enqueueMessage(
                'MAx Cache should usually be the last enabled system plugin. Set Ordering to - Last - so it sees the final response before writing static output.',
                'warning'
            );
        } catch (\Throwable $exception) {
            // Ignore admin hint failures.
        }
    }

    public function onContentChange(Event $event): void
    {
        $this->purgeAfterChange((string) $event->getArgument('context', ''));
    }

    /**
     * Every model of Joomla cleans its caches after a change, also when it only sorts a list or
     * duplicates a module, which have no event of their own.
     */
    public function onContentCleanCache(Event $event): void
    {
        // On the site it can be a visitor who rates an article.
        if (!$this->getApplication()->isClient('site')) {
            $this->purgeAfterChange((string) $event->getArgument('defaultgroup', ''));
        }
    }

    public function onApplicationAfterSave(Event $event): void
    {
        $this->purgeAfterChange('com_config');
    }

    /** YOOtheme asks for the same permission. A refusal can be a redirect or the login form, with no error code. */
    public function onAfterRespond(Event $event): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        if (
            $input->getCmd('option') === 'com_ajax'
            && \in_array($input->getMethod(), ['POST', 'DELETE'], true)
            && \in_array(trim($input->getString('p', ''), '/'), self::YOOTHEME_CHANGES, true)
            && $app->getResponse()->getStatusCode() < 400
            && $app->getIdentity()?->authorise('core.edit', 'com_templates')
        ) {
            $this->purgeAfterChange('com_templates');
        }

        $this->warmAfterResponse();
    }

    public function onExtensionAfterSave(AfterSaveEvent $event): void
    {
        $context = $event->getContext();
        $item = $event->getItem();
        $this->purgeAfterChange($context);

        if (!\is_object($item) || !$this->isOwnPluginSave($context, $item)) {
            return;
        }

        $this->clearSnippetStatusCache();
        $this->cleanJoomlaCaches();

        $savedParams = new Registry((string) ($item->params ?? '{}'));
        $invalidPatterns = RegexPatternMatcher::findInvalid(SystemCacheSettings::mergeUrlPatterns(
            BuiltInExclusions::filterCustomPatterns(
                $this->normalizeLineList((string) $savedParams->get('exclude', ''))
            )
        ));

        if ($invalidPatterns !== []) {
            $this->getApplication()->enqueueMessage(
                'MAx Cache ignored invalid exclusion regex patterns: ' . implode(', ', $invalidPatterns),
                'warning'
            );
        }
    }

    /**
     * Full purge requested by another extension in the same request, for example Miras Backups after
     * restoring files. It is not reachable over HTTP: only code already running inside Joomla can
     * dispatch it, so it needs no ACL or token of its own.
     *
     * The outcome is set on the event argument "result": the purge statistics plus
     * "joomla_caches_cleaned", or ["error" => message]. Callers that find no result know the
     * installed MAx Cache predates this event.
     */
    public function onMaxcachePurgeAll(Event $event): void
    {
        try {
            $result = $this->purgeAll();
            $result['joomla_caches_cleaned'] = $this->cleanJoomlaCaches();
            $this->clearSnippetStatusCache();
        } catch (\Throwable $exception) {
            $result = ['error' => $exception->getMessage()];
        }

        $event->setArgument('result', $result);
    }

    /**
     * Every way of disabling the plugin in Joomla ends in the extensions table: its form, the list
     * of plugins, the extension manager and the console. The server would go on answering with the
     * stored pages, and nobody would renew them.
     */
    public function onExtensionTableChange(Event $event): void
    {
        if (!$event->getArgument('subject') instanceof ExtensionTable || !$this->isDisabled()) {
            return;
        }

        $root = (string) $this->params->get('cache_root', '/var/cache/joomla-maxcache');

        try {
            CacheOperations::purge($root, JPATH_ROOT);
            CacheWarmer::forget($root);
        } catch (\Throwable $exception) {
            $this->getApplication()->enqueueMessage(
                'MAx Cache is disabled, but visitors may still get its stored pages. Delete the pages that MAx Cache stored in '
                    . $root . '. ' . $exception->getMessage(),
                'error'
            );

            return;
        }

        $this->getApplication()->enqueueMessage(
            'MAx Cache is disabled and its stored pages are deleted. The server rules stay for when you enable it again.',
            'message'
        );
    }

    /** Joomla may keep running the plugin after disabling it, while its list of plugins is cached. */
    private function isDisabled(): bool
    {
        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $db->setQuery($db->getQuery(true)
                ->select($db->quoteName('enabled'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache')));

            return (int) $db->loadResult() !== 1;
        } catch (\Throwable $exception) {
            return true;
        }
    }

    /**
     * A category, a module or a menu can be in any page, and so can an article: in blogs, in modules
     * and in the dynamic content of a page builder. Every change purges the whole cache.
     *
     * @param string $source An event context ("com_content.article") or a cache group ("mod_menu").
     */
    private function purgeAfterChange(string $source): void
    {
        $extension = explode('.', $source)[0];

        if (
            (!\in_array($extension, self::PUBLIC_COMPONENTS, true) && !str_starts_with($extension, 'mod_'))
            || !$this->purgesOnChange()
        ) {
            return;
        }

        try {
            $this->purgeAll();
        } catch (\Throwable $exception) {
            // The change is already saved: say that visitors may still get the old pages.
            $this->getApplication()->enqueueMessage(
                'MAx Cache could not remove the stored pages after this change: ' . $exception->getMessage(),
                'warning'
            );
        }
    }

    private function purgesOnChange(): bool
    {
        return (string) $this->params->get('purge_strategy', 'targeted') !== 'full'
            || ((bool) (int) $this->params->get('full_regenerate_on_save', 1) && !$this->usesRegularLabsAutomation());
    }

    private function resetRequestState(): void
    {
        $this->eligible = false;
        $this->targetPath = null;
        $this->gzipPath = null;
        $this->rejectionReason = null;
    }

    private function handleAdminHtaccessAction(): bool
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        if (
            !$app->isClient('administrator')
            || !\in_array($input->getCmd('maxcache_action'), ['apply_snippet', 'purge_cache', 'enable_regularlabs', 'disable_regularlabs'], true)
        ) {
            return false;
        }

        $action = $input->getCmd('maxcache_action');

        if (!$this->canRunAdminAction($action)) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $hasValidToken = \in_array($action, ['enable_regularlabs', 'disable_regularlabs'], true)
            ? (Session::checkToken('post') || Session::checkToken('get'))
            : Session::checkToken('post');

        if (!$hasValidToken) {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'));
        }

        if ($action === 'purge_cache') {
            $this->purgeAll();
            $cleanedCaches = $this->cleanJoomlaCaches();
            $this->clearSnippetStatusCache();

            $message = 'MAx Cache static cache was fully purged.';
            if ($cleanedCaches > 0) {
                $message .= ' Joomla cache clean was also requested.';
            }
            $app->setUserState('plg_system_maxcache.last_purge_result', [
                'message' => $message,
                'type' => 'success',
                'time' => time(),
            ]);
            $app->enqueueMessage($message, 'message');
            $app->redirect($this->getAdminReturnUrl());
            $app->close();

            return true;
        }

        if (\in_array($action, ['enable_regularlabs', 'disable_regularlabs'], true)) {
            $status = RegularLabsCacheCleanerDetector::detect(
                (string) $this->params->get('cache_root', '/var/cache/joomla-maxcache')
            );

            if ($action === 'enable_regularlabs') {
                if (($status['state'] ?? 'unknown') !== 'active' || !($status['cache_root_is_public'] ?? false)) {
                    $app->enqueueMessage(
                        'Regular Labs integration can only be enabled when Cache Cleaner is active and the static cache root is inside the public web root.',
                        'warning'
                    );
                } else {
                    RegularLabsCacheCleanerConfigurator::configure(
                        Factory::getContainer()->get(DatabaseInterface::class),
                        $status,
                        $this->params
                    );
                    $this->updatePluginParams([
                        'purge_automation_driver' => 'regularlabs',
                        'full_regenerate_on_save' => 0,
                        'full_regenerate_on_interval' => 0,
                    ]);
                    $app->enqueueMessage(
                        'MAx Cache now delegates full regeneration to Regular Labs Cache Cleaner. The MAx Cache folder was added to Cache Cleaner custom folders and the current MAx Cache save/interval settings were copied over.',
                        'message'
                    );
                }
            } else {
                $this->updatePluginParams([
                    'purge_automation_driver' => 'maxcache',
                ]);
                $app->enqueueMessage(
                    'MAx Cache full regeneration is managed by MAx Cache again.',
                    'message'
                );
            }

            $app->redirect(Route::_('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $input->getInt('extension_id'), false));
            $app->close();

            return true;
        }

        if ($input->getCmd('option') !== 'com_plugins') {
            return false;
        }

        try {
            $message = SnippetApplier::apply(
                $this->buildCurrentSnippet(),
                (string) $this->params->get('cache_root', '/var/cache/joomla-maxcache'),
                static fn (string $warning) => $app->enqueueMessage($warning, 'warning')
            );

            $this->clearSnippetStatusCache();

            $app->setUserState('plg_system_maxcache.last_apply_result', [
                'message' => $message,
                'type' => 'success',
                'time' => time(),
            ]);
            $app->enqueueMessage($message, 'message');

            $guestSessionWarning = $this->getGuestSessionTrackingWarning();

            if ($guestSessionWarning !== null) {
                $app->enqueueMessage($guestSessionWarning, 'warning');
            }
        } catch (\Throwable $exception) {
            $message = 'Could not apply the MAx Cache snippet: ' . $exception->getMessage();
            $app->setUserState('plg_system_maxcache.last_apply_result', [
                'message' => $message,
                'type' => 'error',
                'time' => time(),
            ]);
            $app->enqueueMessage($message, 'error');
        }

        $app->redirect(Route::_('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $input->getInt('extension_id'), false));
        $app->close();

        return true;
    }

    private function canRunAdminAction(string $action): bool
    {
        $identity = $this->getApplication()->getIdentity();

        if (!$identity || $identity->guest || !$identity->authorise('core.login.admin')) {
            return false;
        }

        // Purging follows Joomla's cache-management ACL. Server rules and plugin
        // integration settings require global administration privileges.
        return $action === 'purge_cache'
            ? $identity->authorise('core.manage', 'com_cache')
            : $identity->authorise('core.admin');
    }

    private function shouldRenderAdminPurgeButton(): bool
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        if (!$app->isClient('administrator')) {
            return false;
        }

        if (!$this->canRunAdminAction('purge_cache')) {
            return false;
        }

        if ($input->getCmd('option') === 'com_login') {
            return false;
        }

        $body = (string) $app->getBody();

        if ($body === '' || stripos($body, '</body>') === false) {
            return false;
        }

        $detector = RegularLabsCacheCleanerDetector::detect(
            (string) $this->params->get('cache_root', '/var/cache/joomla-maxcache')
        );

        if (($detector['state'] ?? 'unknown') === 'active') {
            return false;
        }

        return true;
    }

    private function injectAdminPurgeButton(): void
    {
        $app = $this->getApplication();

        $app->setBody(AdminPurgeButton::inject(
            (string) $app->getBody(),
            Session::getFormToken(),
            Route::_('index.php', false),
            $this->getAdminPurgeWarnings()
        ));
    }

    private function getAdminPurgeWarnings(): array
    {
        $warnings = [];
        $snippetWarning = $this->getSnippetApplyWarning();
        $systemCacheWarning = $this->getSystemCacheConflictWarning();

        if ($snippetWarning !== null) {
            $warnings[] = $snippetWarning;
        }

        if ($systemCacheWarning !== null) {
            $warnings[] = $systemCacheWarning;
        }

        return $warnings;
    }

    private function getSnippetApplyWarning(): ?string
    {
        try {
            $snippet = $this->buildCurrentSnippet();
            $status = $this->getCachedSnippetStatus($snippet);
            $state = (string) ($status['state'] ?? 'unknown');

            return match ($state) {
                'applied' => null,
                'outdated' => 'MAx Cache server snippet is applied but outdated. Purge clears files, but update the snippet so Apache serves the current rules.',
                'not_applied' => 'MAx Cache server snippet is not applied. Purge clears files, but Apache will not serve MAx Cache until you apply the snippet.',
                default => 'MAx Cache server snippet status could not be verified. Purge clears files, but verify server integration before relying on static delivery.',
            };
        } catch (\Throwable $exception) {
            return 'MAx Cache server snippet status could not be verified. Purge clears files, but verify server integration before relying on static delivery.';
        }
    }

    private function getSystemCacheConflictWarning(): ?string
    {
        return SystemCacheStatus::isEnabled()
            ? 'Joomla System - Cache is enabled and may serve pages before MAx Cache runs. Disable it; MAx Cache still inherits its saved exclusions.'
            : null;
    }

    private function getCachedSnippetStatus(string $snippet): array
    {
        $expectedHash = HtaccessManager::buildHash($snippet);
        $target = AdminToolsManager::isAvailable() ? 'admintools' : 'htaccess';
        $cache = $this->getApplication()->getUserState(self::SNIPPET_STATUS_CACHE_KEY);

        if (
            \is_array($cache)
            && (string) ($cache['expected_hash'] ?? '') === $expectedHash
            && (string) ($cache['target'] ?? '') === $target
            && (time() - (int) ($cache['time'] ?? 0)) <= self::SNIPPET_STATUS_CACHE_TTL
            && \is_array($cache['status'] ?? null)
        ) {
            return $cache['status'];
        }

        $status = $target === 'admintools'
            ? AdminToolsManager::getStatus($snippet)
            : HtaccessManager::getStatus($snippet);

        $this->getApplication()->setUserState(self::SNIPPET_STATUS_CACHE_KEY, [
            'expected_hash' => $expectedHash,
            'target' => $target,
            'time' => time(),
            'status' => $status,
        ]);

        return $status;
    }

    private function clearSnippetStatusCache(): void
    {
        // The console has no session.
        if (!$this->getApplication()->isClient('cli')) {
            $this->getApplication()->setUserState(self::SNIPPET_STATUS_CACHE_KEY, null);
        }
    }

    private function buildCurrentSnippet(): string
    {
        $settings = [];

        foreach (SnippetParams::SETTING_KEYS as $key) {
            $settings[$key] = $this->params->get($key);
        }

        return SnippetParams::buildSnippet($settings);
    }

    private function getAdminReturnUrl(): string
    {
        $referer = (string) $this->getApplication()->getInput()->server->getString('HTTP_REFERER', '');

        if ($referer !== '' && str_starts_with($referer, Uri::root())) {
            return $referer;
        }

        return Route::_('index.php', false);
    }

    private function appStateSupportsCaching(): bool
    {
        static $isSite = null;
        static $isGet = null;

        $app = $this->getApplication();

        if ($isSite === null) {
            $isSite = $app->isClient('site');
            $isGet = $app->getInput()->getMethod() === 'GET';
        }

        return $isSite
            && $isGet
            && $app->getIdentity()->guest
            && empty($app->getMessageQueue());
    }

    private function isHtmlRequest(): bool
    {
        $input = $this->getApplication()->getInput();

        if ($input->getCmd('format', 'html') !== 'html') {
            return false;
        }

        return !str_starts_with(Uri::getInstance()->getPath(), '/api/');
    }

    private function isExcludedMenuItem(): bool
    {
        $excludedMenuItems = SystemCacheSettings::mergeMenuItems((array) $this->params->get('exclude_menu_items', []));

        if ($excludedMenuItems === []) {
            return false;
        }

        $active = $this->getApplication()->getMenu()->getActive();

        return $active && $active->id && \in_array((int) $active->id, $excludedMenuItems, true);
    }

    private function isExcludedUrl(): bool
    {
        $exclusions = array_values(array_unique(array_merge(
            BuiltInExclusions::getRuntimePatterns(),
            $this->getEffectiveCustomExcludePatterns()
        )));

        $externalUrl = Uri::getInstance()->toString();
        $internalUrl = '/index.php';

        if ($this->router !== null) {
            $internalUrl .= '?' . Uri::buildQuery($this->router->getVars());
        }

        // Match anchored patterns against real individual subjects, including
        // the public path used by the server snippet. Keep the old combined
        // subject as a compatibility fallback for existing non-anchored rules.
        return RegexPatternMatcher::matchesAny($exclusions, $externalUrl)
            || RegexPatternMatcher::matchesAny($exclusions, Uri::getInstance()->getPath())
            || RegexPatternMatcher::matchesAny($exclusions, $internalUrl)
            || RegexPatternMatcher::matchesAny($exclusions, $externalUrl . ' ' . $internalUrl);
    }

    private function hasBypassCookie(): bool
    {
        $cookies = $this->getApplication()->getInput()->cookie;
        $configured = $this->normalizeLineList((string) $this->params->get('bypass_cookies', ''));
        $sessionName = $this->getApplication()->getSession()->getName();

        if ($sessionName !== '') {
            $configured[] = $sessionName;
        }

        foreach (BypassCookieNames::mergeWithFactoryConfig($configured) as $cookieName) {
            if ($cookies->get($cookieName, null) !== null) {
                return true;
            }
        }

        return false;
    }

    private function hasNoQueryString(): bool
    {
        // The writer currently has no query-specific cache key. An allowlisted
        // query must not overwrite the canonical URL's artifact. Check the raw
        // request as well, since routing may have modified the current Uri.
        $requestUri = (string) $this->getApplication()->getInput()->server->getString('REQUEST_URI', '');

        return (string) parse_url($requestUri, PHP_URL_QUERY) === ''
            && Uri::getInstance()->getQuery(true) === [];
    }

    private function hasReservedBypassQuery(): bool
    {
        $query = Uri::getInstance()->getQuery(true);

        if ($query === []) {
            return false;
        }

        return strtolower((string) ($query['p'] ?? '')) === 'customizer';
    }

    private function buildTargetPath(): ?string
    {
        $uri = Uri::getInstance();
        $server = $this->getApplication()->getInput()->server;
        $host = strtolower((string) ($server->getString('HTTP_HOST', '') ?: $uri->getHost() ?: 'site'));

        $knownHosts = $this->getKnownHosts();

        if ($knownHosts !== ['site'] && !\in_array($host, $knownHosts, true)) {
            return null;
        }

        $requestUri = (string) $server->getString('REQUEST_URI', '');
        $requestPath = (string) (parse_url($requestUri, PHP_URL_PATH) ?: $uri->getPath());

        return CachePathBuilder::build([
            'cache_root' => $this->params->get('cache_root', '/var/cache/joomla-maxcache'),
            'host' => $host,
            'request_path' => $requestPath,
            'scheme' => $uri->getScheme(),
            'vary_language' => (int) $this->params->get('vary_language', 1),
            'vary_mobile' => (int) $this->params->get('vary_mobile', 0),
            'is_mobile' => $this->isMobileRequest(),
            'variant_suffix' => $this->getPagecacheVariantSuffix(),
            'language_sefs' => LanguageRoutingDetector::getPublishedLanguageSefs(),
            'snippet_mode' => (string) $this->params->get('server_snippet_mode', 'mod_maxcache'),
        ]);
    }

    private function getEffectiveCustomExcludePatterns(): array
    {
        return SnippetParams::effectiveExclusions((string) $this->params->get('exclude', ''));
    }

    private function isMobileRequest(): bool
    {
        $userAgent = (string) $this->getApplication()->getInput()->server->getString('HTTP_USER_AGENT', '');

        return (bool) preg_match('#' . CachePathBuilder::MOBILE_USER_AGENTS . '#i', $userAgent);
    }

    private function responseSupportsStaticWrite(): bool
    {
        $app = $this->getApplication();
        $headers = $app->getHeaders();
        $hasLocation = false;
        $status = '200';
        $contentType = 'text/html';

        foreach ($headers as $header) {
            $name = strtolower((string) ($header['name'] ?? ''));
            $value = (string) ($header['value'] ?? '');

            if ($name === 'location' && $value !== '') {
                $hasLocation = true;
            }

            if ($name === 'status' && $value !== '') {
                $status = $value;
            }

            if ($name === 'content-type' && $value !== '') {
                $contentType = $value;
            }
        }

        return $app->getResponse()->getStatusCode() === 200
            && !$hasLocation
            && str_starts_with($status, '200')
            && str_contains(strtolower($contentType), 'text/html');
    }

    private function importPagecachePlugins(): void
    {
        PluginHelper::importPlugin('pagecache', null, true, $this->getDispatcher());
    }

    private function isExcludedByPagecachePlugins(): bool
    {
        $results = $this->getDispatcher()
            ->dispatch('onPageCacheIsExcluded', new IsExcludedEvent('onPageCacheIsExcluded'))
            ->getArgument('result', []);

        return \in_array(true, $results, true);
    }

    /**
     * RSForm! Pro's pagecache plugin excludes any page that displayed a form, by
     * returning its RSFormProHelper::$formShown flag. With "Cache Pages with Forms"
     * on that is exactly the page the site owner asked to store, and an RSForm
     * update re-enables the plugin, so disabling it would not last. Ask the
     * listeners again with the flag lowered: if nothing else objects, the form was
     * the only reason.
     */
    private function isExcludedOnlyByRsformForm(): bool
    {
        if (!class_exists('RSFormProHelper', false) || !property_exists('RSFormProHelper', 'formShown')) {
            return false;
        }

        if (\RSFormProHelper::$formShown !== true) {
            return false;
        }

        \RSFormProHelper::$formShown = false;

        try {
            return !$this->isExcludedByPagecachePlugins();
        } finally {
            \RSFormProHelper::$formShown = true;
        }
    }

    private function getPagecacheVariantSuffix(): string
    {
        $parts = $this->getDispatcher()
            ->dispatch('onPageCacheGetKey', new GetKeyEvent('onPageCacheGetKey'))
            ->getArgument('result', []);

        if ($parts === []) {
            return '';
        }

        return substr(md5(serialize($parts)), 0, 10);
    }

    /**
     * @return array{root: string, removed: bool, files: int, bytes: int, skipped?: string}
     */
    private function purgeAll(): array
    {
        $root = rtrim((string) $this->params->get('cache_root', '/var/cache/joomla-maxcache'), '/');
        $result = ['root' => $root, 'removed' => false, 'files' => 0, 'bytes' => 0, 'skipped' => 'unsafe_root'];

        if ($root !== '' && CacheOperations::isSafeRoot($root, \defined('JPATH_ROOT') ? JPATH_ROOT : null)) {
            JoomlaCacheCleaner::cleanStructuredData();
            CacheWarmer::queue(
                $root,
                (int) $this->params->get('warm_pages', 0),
                SiteHostDetector::normalizeLineList((string) $this->params->get('site_hosts', ''))
            );
            $result = CacheOperations::purge($root, \defined('JPATH_ROOT') ? JPATH_ROOT : null);
            $this->warmAfterResponse();
        }

        $this->touchFullPurgeMarker();

        return $result;
    }

    /**
     * Stores the purged pages again once this request is answered. Any request that reaches Joomla
     * can do it: the purge may come from the console, or the process that was doing it, be stopped.
     */
    private function warmAfterResponse(): void
    {
        $root = rtrim((string) $this->params->get('cache_root', '/var/cache/joomla-maxcache'), '/');
        $server = $this->getApplication()->getInput()->server;
        $finish = array_values(array_filter(['fastcgi_finish_request', 'litespeed_finish_request'], 'function_exists'))[0] ?? null;

        if (
            $this->warming
            || $finish === null
            || (int) $this->params->get('warm_pages', 0) < 1
            // The pages it asks for must not start another one.
            || str_starts_with($server->getString('HTTP_USER_AGENT', ''), CacheWarmer::USER_AGENT)
            || CacheWarmer::pending($root) === []
        ) {
            return;
        }

        $this->warming = true;
        $request = CacheWarmer::client(
            $server->getString('SERVER_ADDR', ''),
            SiteHostDetector::normalizeLineList((string) $this->params->get('site_hosts', ''))
        );
        $sitePath = rtrim(Uri::root(true), '/');
        $warm = static function () use ($finish, $root, $request, $sitePath): void {
            try {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }

                $finish();
                ignore_user_abort(true);
                \function_exists('set_time_limit') && set_time_limit(0);
                Factory::getContainer()->get(DatabaseInterface::class)->disconnect();
                CacheWarmer::run($root, $request, $sitePath);
            } catch (\Throwable $exception) {
                // Nobody is waiting: visitors store the pages that are left.
            }
        };

        // Registered while the request ends, it runs after everything that others have registered.
        register_shutdown_function(static fn () => register_shutdown_function($warm));
    }

    private function handleScheduledFullRegeneration(): void
    {
        if ((string) $this->params->get('purge_strategy', 'targeted') !== 'full') {
            return;
        }

        if ($this->usesRegularLabsAutomation()) {
            return;
        }

        if (!(int) $this->params->get('full_regenerate_on_interval', 0)) {
            return;
        }

        $interval = max(60, (int) $this->params->get('full_regenerate_interval_seconds', 3600));
        $markerPath = $this->getFullPurgeMarkerPath();
        $lastRun = is_file($markerPath) ? (int) @file_get_contents($markerPath) : 0;

        if ($lastRun <= 0) {
            $this->touchFullPurgeMarker(time());
            return;
        }

        if ((time() - $lastRun) < $interval) {
            return;
        }

        try {
            $this->purgeAll();
        } catch (\Throwable $exception) {
            // Never answer a visitor with an error page for this; retry after the interval.
            $this->touchFullPurgeMarker();
        }
    }

    private function usesRegularLabsAutomation(): bool
    {
        if ((string) $this->params->get('purge_automation_driver', 'maxcache') !== 'regularlabs') {
            return false;
        }

        $status = RegularLabsCacheCleanerDetector::detect(
            (string) $this->params->get('cache_root', '/var/cache/joomla-maxcache')
        );

        return ($status['state'] ?? 'unknown') === 'active' && (bool) ($status['cache_root_is_public'] ?? false);
    }

    private function getFullPurgeMarkerPath(): string
    {
        return rtrim((string) JPATH_CACHE, '/') . '/plg_system_maxcache_full_purge.timestamp';
    }

    private function touchFullPurgeMarker(?int $timestamp = null): void
    {
        $timestamp ??= time();
        AtomicFileWriter::write($this->getFullPurgeMarkerPath(), (string) $timestamp);
    }

    private function cleanJoomlaCaches(): int
    {
        $results = JoomlaCacheCleaner::clean();

        return \count(array_filter(
            $results,
            static fn (array $result): bool => (bool) ($result['cleaned'] ?? false)
        ));
    }

    private function updatePluginParams(array $overrides): void
    {
        /** @var DatabaseInterface $db */
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $extensionId = $this->getOwnExtensionId($db);

        if ($extensionId <= 0) {
            throw new \RuntimeException('Could not determine the MAx Cache extension id.');
        }

        $registry = new Registry($this->params->toArray());

        foreach ($overrides as $key => $value) {
            $registry->set((string) $key, $value);
        }

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote((string) $registry))
            ->where($db->quoteName('extension_id') . ' = ' . (int) $extensionId);

        $db->setQuery($query);
        $db->execute();
        $this->params = $registry;
        $this->clearSnippetStatusCache();
        $this->cleanJoomlaCaches();
    }

    private function isOwnPluginSave(string $context, object $item): bool
    {
        if ($context !== 'com_plugins.plugin') {
            return false;
        }

        if (
            (string) ($item->type ?? '') === 'plugin'
            && (string) ($item->folder ?? '') === 'system'
            && (string) ($item->element ?? '') === 'maxcache'
        ) {
            return true;
        }

        $extensionId = (int) ($item->extension_id ?? $item->id ?? 0);

        if ($extensionId <= 0) {
            return false;
        }

        try {
            /** @var DatabaseInterface $db */
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            return $extensionId === $this->getOwnExtensionId($db);
        } catch (\Throwable $exception) {
            return false;
        }
    }

    private function getOwnExtensionId(DatabaseInterface $db): int
    {
        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('maxcache'));

        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    private function getKnownHosts(): array
    {
        $detected = SiteHostDetector::detect((string) $this->params->get('site_hosts', ''));

        return $detected !== [] ? $detected : ['site'];
    }

    private function normalizeLineList(string $value): array
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $lines = array_map('trim', explode("\n", $value));

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }

    private function getGuestSessionTrackingWarning(): ?string
    {
        try {
            if (!(int) Factory::getConfig()->get('session_metadata_for_guest', 0)) {
                return null;
            }

            $sessionName = (string) $this->getApplication()->getSession()->getName();
            $cookieLabel = $sessionName !== '' ? ' (' . $sessionName . ')' : '';

            return 'Guest Session Tracking is enabled in Joomla Global Configuration. Anonymous visitors may receive the Joomla session cookie'
                . $cookieLabel
                . ', and MAx Cache will bypass those requests until guest session tracking is disabled.';
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function markRejected(string $reason): void
    {
        $this->rejectionReason = $reason;
        $this->emitDebugHeaders('bypass');
    }

    private function emitDebugHeaders(string $state): void
    {
        if (!(int) $this->params->get('debug_headers', 0)) {
            return;
        }

        $app = $this->getApplication();

        $app->setHeader('X-MAxCache-State', $state, true);

        if ($this->rejectionReason !== null) {
            $app->setHeader('X-MAxCache-Reason', $this->rejectionReason, true);
        }

        if ($this->targetPath !== null) {
            $app->setHeader('X-MAxCache-Path', $this->targetPath, true);
        }
    }
}
