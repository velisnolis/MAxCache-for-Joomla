<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

use Joomla\CMS\Http\HttpFactory;

\defined('_JEXEC') or die;

/**
 * Stores the purged pages again, one at a time, in a process that nobody is waiting for.
 *
 * The purge leaves the list of pages in the cache root. Any request can take over the list after
 * answering, so a purge from the console or a process that the server stops is finished later.
 */
final class CacheWarmer
{
    public const QUEUE_FILE = '.warm';
    /** Held by the process that stores the pages. */
    public const LOCK_FILE = '.warm-lock';
    /** Held for a moment, to write the list or to delete it. */
    public const QUEUE_LOCK_FILE = '.warm-queue-lock';
    public const USER_AGENT = 'MAxCache-Warm/1';

    /** Editors save several times in a row: start once nothing has changed for this long. */
    private const QUIET_SECONDS = 10;
    private const MAX_SECONDS = 600;
    private const MAX_AGE = 3600;
    private const MIN_PAUSE = 200000;
    private const MAX_REFUSALS = 3;
    private const MAX_TASKS = 10;

    /**
     * Notes the pages that a purge is going to remove. Call it before.
     *
     * @param string[] $hosts Hosts in the settings. Without them, a visitor can have a page stored under
     *                        any name and port, and this server would ask itself for it.
     */
    public static function queue(string $root, int $limit, array $hosts): void
    {
        if ($limit < 1 || !is_dir($root) || !CacheOperations::isSafeRoot($root, JPATH_ROOT)) {
            return;
        }

        // A process that is finishing stores pages that this list may miss: it cannot delete its own yet.
        $lock = self::lockQueue($root);
        $pages = [];

        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            foreach ($files as $file) {
                $path = substr($file->getPathname(), \strlen($root) + 1);

                // A pagecache plugin can add a variant to the name; the address is the same.
                if (preg_match('#^([^.].*/index(?:-mobile)?(?:-https)?)(?:-v-[^/]+)?\.html$#', $path, $match) === 1) {
                    $pages[$match[1] . '.html'] = true;
                }
            }
        } catch (\UnexpectedValueException $exception) {
            // Another purge is running; it has already noted the pages.
        }

        // Read after the files: a purge writes the list before it removes them.
        $folders = array_map(static fn (string $host): string => CachePathBuilder::sanitizePathSegment(strtolower($host)), $hosts);
        $pages = array_filter(
            array_keys($pages + array_fill_keys(self::pending($root), true)),
            static fn (string $page): bool => \in_array(strstr($page, '/', true), $folders, true)
        );

        if ($pages === []) {
            return;
        }

        // Home pages and sections first.
        usort($pages, static fn (string $a, string $b): int => [substr_count($a, '/'), $a] <=> [substr_count($b, '/'), $b]);
        AtomicFileWriter::write($root . '/' . self::QUEUE_FILE, implode("\n", \array_slice($pages, 0, $limit)), 0600);
        // A process that is finishing deletes its list unless the generation is another one. The purge
        // renews it too, but later.
        CacheOperations::renewGeneration($root);
    }

    /** @return resource|false Open file: the lock ends when it is closed or forgotten. */
    private static function lockQueue(string $root)
    {
        $lock = @fopen($root . '/' . self::QUEUE_LOCK_FILE, 'c');

        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }

        return $lock;
    }

    /** @return string[] Pages to store, relative to the cache root. */
    public static function pending(string $root): array
    {
        $file = $root . '/' . self::QUEUE_FILE;
        clearstatcache(true, $file);

        // An old list is of no use: what it could not store then will not be stored now.
        return is_file($file) && (int) @filemtime($file) > time() - self::MAX_AGE
            ? array_values(array_filter(explode("\n", (string) @file_get_contents($file))))
            : [];
    }

    public static function forget(string $root): void
    {
        @unlink($root . '/' . self::QUEUE_FILE);
    }

    /**
     * @param callable(string, bool): array{int, string, string} $request URL and whether it is the mobile
     *                                                           page. Returns status, Location and body.
     * @param string $sitePath Folder of the site in its domain, without the final slash.
     */
    public static function run(string $root, callable $request, string $sitePath = '', int $quietSeconds = self::QUIET_SECONDS): void
    {
        $lock = @fopen($root . '/' . self::LOCK_FILE, 'c');

        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }

        $end = time() + self::MAX_SECONDS;
        $refusals = 0;
        $tasks = self::MAX_TASKS;

        while (time() < $end) {
            $generation = CacheOperations::generation($root);
            $pages = self::pending($root);

            if ($pages === []) {
                return;
            }

            for ($second = 0; $second < $quietSeconds; ++$second) {
                sleep(1);

                if (CacheOperations::generation($root) !== $generation) {
                    continue 2;
                }
            }

            foreach ($pages as $page) {
                // Another purge has written its own list, with what was left of this one.
                if (CacheOperations::generation($root) !== $generation) {
                    continue 2;
                }

                if (time() >= $end) {
                    return;
                }

                clearstatcache();

                if (is_file($root . '/' . $page)) {
                    continue;
                }

                $start = microtime(true);
                $refusals = self::store($root, $page, $request, $sitePath, $tasks) ? 0 : $refusals + 1;

                if ($refusals === self::MAX_REFUSALS) {
                    break;
                }

                // Never more than half of the time working, and less if the server is slow.
                usleep(max(self::MIN_PAUSE, (int) ((microtime(true) - $start) * 1e6)));
            }

            // The list can be of a purge that came with the last page.
            $queueLock = self::lockQueue($root);

            if (CacheOperations::generation($root) === $generation) {
                self::forget($root);

                return;
            }

            unset($queueLock);
        }
    }

    /** @return bool False when the server does not want or cannot answer. */
    private static function store(string $root, string $page, callable $request, string $sitePath, int &$tasks): bool
    {
        $segments = explode('/', $page);
        $file = array_pop($segments);
        $site = (str_contains($file, '-https') ? 'https' : 'http') . '://' . array_shift($segments);
        $path = '/' . implode('/', array_map(CachePathBuilder::sanitizePathSegment(...), $segments));
        $mobile = str_contains($file, '-mobile');

        do {
            [$status, $location, $body] = $request($site . $path, $mobile);
            $again = false;

            if ($status >= 300 && $status < 400 && !str_ends_with($path, '/') && str_ends_with(strtolower($location), strtolower($path) . '/')) {
                // The folder does not tell whether the address ends with a slash.
                $path .= '/';
                $again = true;
            } elseif ($status === 200 && $tasks > 0 && str_contains($body, 'plg_system_schedulerunner')) {
                // Joomla has a scheduled task due and asks browsers to run it. Stored, the page would
                // ask every visitor. Do it here, as the first visitor would, and render it again.
                // Without nolangfilter, sites with languages answer with a redirect.
                --$tasks;
                $request($site . $sitePath . '/index.php?option=com_ajax&format=raw&plugin=RunSchedulerLazy&group=system&nolangfilter=1', false);
                @unlink($root . '/' . $page);
                $again = true;
            }
        } while ($again);

        return $status > 0 && $status < 500 && !\in_array($status, [403, 429], true);
    }

    /**
     * Asks this same server, so that no CDN or firewall in between takes it for a robot. If it does not
     * answer there, asks the public address.
     *
     * @param string[] $hosts Hosts in the settings, in lower case. It asks for no others.
     */
    public static function client(string $serverAddress, array $hosts): \Closure
    {
        $direct = $serverAddress !== '' && \defined('CURLOPT_RESOLVE');
        $answered = false;

        return static function (string $url, bool $mobile) use ($serverAddress, $hosts, &$direct, &$answered): array {
            $parts = parse_url($url);
            $host = (string) $parts['host'];
            $port = $parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80);
            $address = str_contains($serverAddress, ':') ? '[' . $serverAddress . ']' : $serverAddress;

            if (!\in_array($host . (isset($parts['port']) ? ':' . $port : ''), $hosts, true)) {
                return [0, '', ''];
            }

            for (;;) {
                try {
                    // Only the status and the stored file matter: the certificate of this server can be
                    // one that only the CDN knows.
                    $response = HttpFactory::getHttp([
                        'follow_location' => false,
                        'userAgent' => self::USER_AGENT . ($mobile ? ' (Mobile)' : ''),
                        'transport.curl' => $direct ? [
                            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $address],
                            CURLOPT_PROXY => '',
                            CURLOPT_SSL_VERIFYPEER => false,
                            CURLOPT_SSL_VERIFYHOST => 0,
                        ] : [],
                    ], $direct ? 'curl' : null)->get($url, ['Accept' => 'text/html,application/xhtml+xml,image/avif,image/webp,*/*;q=0.8'], 30);
                    $result = [$response->getStatusCode(), $response->getHeaderLine('Location'), (string) $response->getBody()];
                } catch (\Throwable $exception) {
                    $result = [0, '', ''];
                }

                $answered = $answered || \in_array($result[0], [200, 301, 302, 303, 307, 308, 404], true);

                if ($answered || !$direct) {
                    return $result;
                }

                $direct = false;
            }
        };
    }
}
