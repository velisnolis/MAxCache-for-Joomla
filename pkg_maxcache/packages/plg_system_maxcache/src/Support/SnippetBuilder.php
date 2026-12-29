<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

\defined('_JEXEC') or die;

final class SnippetBuilder
{
    public static function build(string $mode, array $params): string
    {
        return $mode === 'apache'
            ? self::buildApacheSnippet($params)
            : self::buildModMaxcacheSnippet($params);
    }

    public static function buildApacheSnippet(array $params): string
    {
        $cacheRoot = rtrim((string) ($params['cache_root'] ?? '/var/cache/joomla-maxcache'), '/');
        $cachePublicPath = self::buildCachePublicPath($params);
        $cachePathRegex = self::buildPublicPathRegex($cachePublicPath);
        $cookies = self::buildCookieRegex($params);
        $uriExclusions = self::buildUriExclusions($params);
        // mod_rewrite's parser preserves regex backslashes but does not escape
        // its quote delimiter. Pick an absent delimiter; if neither is safe,
        // disable static serving rather than omit exclusions or emit bad config.
        $quote = str_contains($uriExclusions, '"') ? "'" : '"';
        $exclusionNote = '';
        if (str_contains($uriExclusions, $quote)) {
            $uriExclusions = '^';
            $quote = '"';
            $exclusionNote = '    # Static serving disabled: encode regex quotes as \\x22/\\x27.';
        }
        $uriCondition = $quote . '!(?:' . $uriExclusions . ')' . $quote;
        $hostCondition = self::buildHostCondition($params);
        $trackingParams = self::buildTrackingQueryParams($params);
        // A query made only of tracking keys may receive the canonical page;
        // any other key reaches Joomla. Without tracking keys, keep ^$.
        $queryCondition = $trackingParams === []
            ? '^$'
            : '^(?:(?:' . implode('|', array_map(
                static fn (string $name): string => preg_quote($name, '#'),
                $trackingParams
            )) . ')(?:=[^&]*)?(?:&|$))*$';
        $cookieLine = $cookies !== ''
            ? '    RewriteCond %{HTTP_COOKIE} !(^|;\\s*)(' . $cookies . ')(=|;|$) [NC]'
            : '';
        $rule = static fn (string $file, string $deviceLine = ''): string => <<<HTACCESS
{$hostCondition}
    RewriteCond %{HTTPS} =on [OR]
    RewriteCond %{HTTP:X-Forwarded-Proto} =https [NC]
    RewriteCond %{REQUEST_METHOD} =GET{$deviceLine}
{$exclusionNote}
    RewriteCond %{REQUEST_URI} {$uriCondition} [NC]
    RewriteCond %{REQUEST_URI} !^{$cachePathRegex}(?:/.*|$) [NC]
    RewriteCond %{QUERY_STRING} {$queryCondition}
{$cookieLine}
    RewriteCond {$cacheRoot}/%{HTTP_HOST}%{REQUEST_URI}/{$file} -f
    RewriteRule ^ {$cacheRoot}/%{HTTP_HOST}%{REQUEST_URI}/{$file} [L]
HTACCESS;
        $deviceLine = static fn (string $not): string => "\n    RewriteCond %{HTTP_USER_AGENT} \""
            . $not . CachePathBuilder::MOBILE_USER_AGENTS . '" [NC]';
        $rules = empty($params['vary_mobile'])
            ? $rule('index-https.html')
            : $rule('index-mobile-https.html', $deviceLine('')) . "\n\n" . $rule('index-https.html', $deviceLine('!'));

        return trim(<<<HTACCESS
<IfModule mod_rewrite.c>
    RewriteEngine On

    # MAx Cache for Joomla preview snippet
    # Keep this block above the rules of Joomla for clean URLs, and below your redirects.
    # Adapt paths to your vhost layout before enabling.
{$rules}
</IfModule>
HTACCESS);
    }

    public static function buildModMaxcacheSnippet(array $params): string
    {
        $cacheRoot = self::buildCachePublicPath($params);
        $cachePathRegex = self::buildPublicPathRegex($cacheRoot);
        $cookies = self::buildCookieRegex($params);
        $uriExclusions = self::buildUriExclusions($params);
        $gzipSuffix = !empty($params['write_gzip']) ? '{GZIP_SUFFIX}' : '';
        // mod_maxcache fills {MOBILE_SUFFIX} for every phone and has no fallback to the
        // shared page. Only ask for the variant when the writer creates it.
        $mobileSuffix = !empty($params['vary_mobile']) ? '{MOBILE_SUFFIX}' : '';
        $trackingParams = self::buildTrackingQueryParams($params);

        if ($cachePathRegex !== '') {
            $uriExclusions = $uriExclusions !== ''
                ? $uriExclusions . '|' . $cachePathRegex . '(?:/.*|$)'
                : $cachePathRegex . '(?:/.*|$)';
        }

        $lines = [
            '<IfModule maxcache_module>',
            '    MaxCache On',
            '',
            '    # MAx Cache for Joomla preview snippet',
            '    MaxCachePath ' . $cacheRoot . '/{HTTP_HOST}{REQUEST_URI}{QS_SUFFIX}/index' . $mobileSuffix . '{SSL_SUFFIX}.html' . $gzipSuffix,
        ];

        if ($mobileSuffix !== '') {
            // The writer stores tablets as mobile; the module's default is desktop.
            $lines[] = '    MaxCacheOptions +TabletAsMobile';
        }

        if ($uriExclusions !== '') {
            $lines[] = '    MaxCacheExcludeURI "' . $uriExclusions . '"';
        }

        if ($cookies !== '') {
            $lines[] = '    MaxCacheExcludeCookie "' . $cookies . '"';
        }

        if ($trackingParams !== []) {
            // mod_maxcache only considers a query when an allowed key is present,
            // then strips ignored keys from {QS_SUFFIX}. Listing the same names in
            // both maps tracking-only URLs to the canonical file; any other key
            // keeps a #query suffix the writer never creates, so Joomla serves it.
            $lines[] = '    MaxCacheQSAllowedParams ' . implode(' ', $trackingParams);
            $lines[] = '    MaxCacheQSIgnoredParams ' . implode(' ', $trackingParams);
        }

        if ($gzipSuffix !== '') {
            // mod_maxcache selects the writer's .html_gzip file, but does not
            // reliably declare its MIME type/encoding on every Apache setup.
            $lines[] = '';
            $lines[] = '    <IfModule mod_mime.c>';
            $lines[] = '        AddType text/html .html_gzip';
            $lines[] = '        AddEncoding gzip .html_gzip';
            $lines[] = '    </IfModule>';
        }

        $lines[] = '</IfModule>';

        return implode("\n", $lines);
    }

    private static function buildCachePublicPath(array $params): string
    {
        $cacheRoot = rtrim((string) ($params['cache_root'] ?? '/var/cache/joomla-maxcache'), '/');
        $publicPath = CachePathHelper::buildPublicPath($cacheRoot);

        return $publicPath ?? '/maxcache';
    }

    private static function buildPublicPathRegex(string $path): string
    {
        $path = '/' . trim($path, '/');

        if ($path === '/') {
            return '';
        }

        return preg_quote($path, '#');
    }

    private static function buildCookieRegex(array $params): string
    {
        $sessionCookieNames = $params['joomla_session_cookie_names'] ?? [];
        $sessionCookieNames = \is_array($sessionCookieNames)
            ? BypassCookieNames::normalize($sessionCookieNames)
            : self::normalizeLineList((string) $sessionCookieNames);
        $cookies = BypassCookieNames::mergeWithJoomlaSessionCookies(
            self::normalizeLineList((string) ($params['bypass_cookies'] ?? '')),
            (string) ($params['joomla_secret'] ?? ''),
            (string) ($params['joomla_session_name'] ?? ''),
            $sessionCookieNames
        );

        // Cookie order has no matching semantics. Keep snippet hashes stable
        // across the frontend, administrator and console session contexts.
        sort($cookies, SORT_STRING);

        return implode('|', array_map(static fn (string $cookie): string => preg_quote($cookie, '#'), $cookies));
    }

    private static function buildUriExclusions(array $params): string
    {
        $patterns = array_values(array_unique(array_merge(
            BuiltInExclusions::getSnippetPatterns(),
            RegexPatternMatcher::filterValid(BuiltInExclusions::filterCustomPatterns(
                self::normalizeLineList((string) ($params['exclude'] ?? ''))
            ))
        )));

        return implode('|', $patterns);
    }

    private static function buildTrackingQueryParams(array $params): array
    {
        // Reserved names keep the YOOtheme customizer and route-report probes dynamic.
        $names = array_filter(
            self::normalizeLineList((string) ($params['tracking_query_params'] ?? '')),
            static fn (string $name): bool => preg_match('/^[A-Za-z0-9_.-]+$/', $name) === 1
                && !\in_array($name, ['p', 'maxcache_probe'], true)
        );
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    private static function buildHostCondition(array $params): string
    {
        $hosts = self::normalizeLineList((string) ($params['site_hosts'] ?? ''));

        if ($hosts === []) {
            return '';
        }

        $pattern = implode('|', array_map(
            static fn (string $host): string => preg_quote($host, '#'),
            $hosts
        ));

        return '    RewriteCond %{HTTP_HOST} ^(?:' . $pattern . ')$ [NC]';
    }

    private static function normalizeLineList(string $value): array
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $lines = array_map('trim', explode("\n", $value));

        return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
    }
}
