<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.maxcache
 */

namespace Vendor\Plugin\System\Maxcache\Support;

use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;

\defined('_JEXEC') or die;

final class HtaccessManager
{
    public const BEGIN_MARKER = '# BEGIN MAx Cache for Joomla';
    public const END_MARKER = '# END MAx Cache for Joomla';

    /** The rule of Joomla for clean URLs, not those that forbid or redirect. */
    private const CLEAN_URLS_RULE = '~^RewriteRule\s+\S+\s+"?/?index\.php(?=["\s]|$)'
        . '(?!.*\[[^]]*\b(?:F|G|R|forbidden|gone|redirect)\b)~i';

    public static function getHtaccessPath(): string
    {
        return JPATH_ROOT . '/.htaccess';
    }

    public static function buildManagedBlock(string $snippet): string
    {
        return self::BEGIN_MARKER . "\n"
            . '# hash: ' . self::buildHash($snippet) . "\n"
            . trim($snippet) . "\n"
            . self::END_MARKER;
    }

    public static function buildHash(string $snippet): string
    {
        return hash('sha256', trim($snippet));
    }

    public static function readCurrentContents(): string
    {
        $path = self::getHtaccessPath();

        if (!is_file($path)) {
            return '';
        }

        return (string) file_get_contents($path);
    }

    public static function getManagedBlock(string $contents): ?string
    {
        if (!preg_match('/' . preg_quote(self::BEGIN_MARKER, '/') . '(.*?)' . preg_quote(self::END_MARKER, '/') . '/s', $contents, $matches)) {
            return null;
        }

        return trim(self::BEGIN_MARKER . $matches[1] . self::END_MARKER);
    }

    public static function getManagedHash(string $contents): ?string
    {
        if (!preg_match('/^\# hash:\s*([a-f0-9]{64})$/mi', $contents, $matches)) {
            return null;
        }

        return strtolower($matches[1]);
    }

    public static function detectAkeebaManagedHtaccess(string $contents): bool
    {
        $needles = [
            'Akeeba Admin Tools',
            '### AKEEBA',
            '.htaccess Maker',
            'admintools',
        ];

        $haystack = strtolower($contents);

        foreach ($needles as $needle) {
            if (str_contains($haystack, strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    public static function getStatus(string $snippet): array
    {
        $contents = self::readCurrentContents();
        $status = self::getStatusFromContents($snippet, $contents);

        // Without clean URLs that rule changes no address, and the place does not matter.
        if ($status['state'] === 'applied' && self::isBelowCleanUrls($contents) && Factory::getApplication()->get('sef_rewrite')) {
            $status['state'] = 'outdated';
        }

        return $status;
    }

    /** The rules for Apache depend on their place in the file; those of mod_maxcache do not. */
    public static function dependsOnPlace(string $snippet): bool
    {
        return str_contains($snippet, 'RewriteRule');
    }

    /** There, the rules for Apache never see the address that the visitor asked for. */
    private static function isBelowCleanUrls(string $contents): bool
    {
        $rule = self::findCleanUrlsRule($contents);

        return $rule !== null
            && strpos($contents, self::BEGIN_MARKER) > $rule
            && self::dependsOnPlace((string) self::getManagedBlock($contents));
    }

    /**
     * Where the rule of Joomla for clean URLs starts, with its conditions and the comments right
     * above them. The last one: the redirects of the site may be between it and the others.
     */
    private static function findCleanUrlsRule(string $contents): ?int
    {
        $rule = $start = null;
        $conditions = $continues = false;
        $offset = 0;

        foreach (explode("\n", $contents) as $line) {
            $text = trim($line);

            if ($continues) {
                // Part of the line before.
            } elseif (preg_match('/^RewriteCond\b/i', $text)) {
                $start ??= $offset;
                $conditions = true;
            } elseif ($text === '' || $text[0] === '#') {
                if (!$conditions) {
                    // The closing comment of another block stays with it.
                    $start = $text === '' || preg_match('/\bEND\b/i', $text) ? null : $start ?? $offset;
                }
            } else {
                $rule = preg_match(self::CLEAN_URLS_RULE, $text) ? $start ?? $offset : $rule;
                $start = null;
                $conditions = false;
            }

            $continues = str_ends_with(rtrim($line, "\r"), '\\');
            $offset += \strlen($line) + 1;
        }

        return $rule;
    }

    private static function insertManagedBlock(string $contents, string $block): string
    {
        $existing = self::getManagedBlock($contents);

        if ($existing !== null) {
            $updated = str_replace($existing, $block, $contents);

            if (!self::isBelowCleanUrls($updated)) {
                return $updated;
            }

            $contents = (string) self::removeManagedBlockFromContents($contents);
        }

        if ($contents === '') {
            return $block . "\n";
        }

        $rule = self::dependsOnPlace($block) ? self::findCleanUrlsRule($contents) : null;

        if ($rule === null) {
            return rtrim($contents) . "\n\n" . $block . "\n";
        }

        if ($rule === 0) {
            return $block . "\n\n" . $contents;
        }

        // removeManagedBlockFromContents() takes out exactly this.
        $newLine = $contents[$rule - 2] === "\r" ? "\r\n" : "\n";

        return substr($contents, 0, $rule) . $newLine . $block . $newLine . substr($contents, $rule);
    }

    public static function getStatusFromContents(string $snippet, string $contents): array
    {
        $block = self::getManagedBlock($contents);
        $expectedHash = self::buildHash($snippet);
        $appliedHash = $block !== null ? self::getManagedHash($block) : null;
        $akeebaDetected = self::detectAkeebaManagedHtaccess($contents);

        if ($block === null) {
            return [
                'state' => 'not_applied',
                'expected_hash' => $expectedHash,
                'applied_hash' => null,
                'akeeba_detected' => $akeebaDetected,
            ];
        }

        return [
            'state' => $appliedHash === $expectedHash ? 'applied' : 'outdated',
            'expected_hash' => $expectedHash,
            'applied_hash' => $appliedHash,
            'akeeba_detected' => $akeebaDetected,
        ];
    }

    public static function buildBackupPath(): string
    {
        $date = (new Date())->format('Ymd-His');

        return self::getBackupDirectory() . '/htaccess.' . $date . '.bak';
    }

    private static function getBackupDirectory(): string
    {
        $dir = JPATH_ROOT . '/administrator/cache/maxcache-backups';

        if (!DirectoryOperations::ensure($dir)) {
            throw new \RuntimeException('Could not create backup directory: ' . $dir);
        }

        return $dir;
    }

    public static function applySnippet(string $snippet): array
    {
        $path = self::getHtaccessPath();
        $managedBlock = self::buildManagedBlock($snippet);
        $current = self::readCurrentContents();
        $backupPath = null;

        if ($current !== '') {
            $backupPath = self::buildBackupPath();
            if (!@copy($path, $backupPath)) {
                throw new \RuntimeException('Could not create .htaccess backup at ' . $backupPath . '.');
            }
        }

        if (!AtomicFileWriter::write($path, self::insertManagedBlock($current, $managedBlock))) {
            throw new \RuntimeException('Could not write the managed MAx Cache block to ' . $path . '. Check file ownership and permissions.');
        }

        $written = self::readCurrentContents();

        if (self::getManagedHash((string) self::getManagedBlock($written)) !== self::buildHash($snippet)) {
            throw new \RuntimeException('The managed MAx Cache block could not be verified after writing ' . $path . '.');
        }

        return [
            'path' => $path,
            'backup_path' => $backupPath,
            'hash' => self::buildHash($snippet),
        ];
    }

    public static function removeManagedBlock(): ?string
    {
        $path = self::getHtaccessPath();
        $current = self::readCurrentContents();
        $updated = self::removeManagedBlockFromContents($current);

        if ($updated === null) {
            return null;
        }

        $backupPath = null;

        if ($current !== '') {
            $backupPath = self::buildBackupPath();
            if (!@copy($path, $backupPath)) {
                throw new \RuntimeException('Could not create .htaccess backup at ' . $backupPath . '.');
            }
        }

        if (!AtomicFileWriter::write($path, $updated)) {
            throw new \RuntimeException('Could not remove the managed MAx Cache block from ' . $path . '. Check file ownership and permissions.');
        }

        return $backupPath;
    }

    /** Returns the contents as they were before the block was applied, or null without a block. */
    public static function removeManagedBlockFromContents(string $contents): ?string
    {
        $block = preg_quote(self::BEGIN_MARKER, '/') . '.*?' . preg_quote(self::END_MARKER, '/');
        $updated = preg_replace(
            '/\A' . $block . '(?:\r?\n)*|(?:\r?\n){0,2}' . $block . '/s',
            '',
            $contents,
            -1,
            $count
        );

        return $count > 0 ? (string) $updated : null;
    }
}
