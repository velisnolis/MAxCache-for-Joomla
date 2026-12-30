<?php

declare(strict_types=1);

// What the checks use: visitors, an administrator, the console and the state of the site.

const DEVICES = [
    'desktop' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36',
    'iphone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1',
    'android' => 'Mozilla/5.0 (Linux; Android 16; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36',
    'android-tablet' => 'Mozilla/5.0 (Linux; Android 16; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36',
    'ipad' => 'Mozilla/5.0 (iPad; CPU OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1',
    'googlebot' => 'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
];

define('SITE_URL', (string) getenv('SITE_URL'));
define('SITE_ROOT', (string) getenv('SITE_ROOT'));
define('HOST', (string) parse_url(SITE_URL, PHP_URL_HOST));
const CACHE_ROOT = SITE_ROOT . '/maxcache';
const HTACCESS = SITE_ROOT . '/.htaccess';

final class Response
{
    public function __construct(public int $code, public string $body, public array $headers, public string $url)
    {
    }

    /** Apache took it from a file: Joomla always sends the state of MAxCache or a session cookie. */
    public function isStatic(): bool
    {
        return isset($this->headers['accept-ranges']) && !isset($this->headers['x-maxcache-state']) && !isset($this->headers['set-cookie']);
    }

    /** Titles of test articles, for example "MXLAB mx-article v12". */
    public function titles(): string
    {
        preg_match_all('/MXLAB [a-z-]+ v\d+/', $this->body, $found);

        return implode(', ', array_unique($found[0]));
    }

    public function served(): string
    {
        return $this->code . ($this->isStatic() ? ' static' : ' Joomla ' . ($this->headers['x-maxcache-state'][0] ?? '') . ' ' . ($this->headers['x-maxcache-reason'][0] ?? ''))
            . ($this->titles() !== '' ? ' "' . $this->titles() . '"' : '');
    }
}

/** Keeps its cookies. A plain visit uses a new one. */
final class Browser
{
    private array $cookies = [];
    public array $headers = [];

    public function __construct(private string $device = 'desktop')
    {
    }

    public function get(string $path, bool $follow = false): Response
    {
        return $this->request($path, null, $follow);
    }

    public function post(string $path, array $fields): Response
    {
        $pairs = [];
        foreach ($fields as $name => $value) {
            foreach ((array) $value as $one) {
                $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $one);
            }
        }

        return $this->request($path, implode('&', $pairs), true);
    }

    private function request(string $path, ?string $post, bool $follow): Response
    {
        $url = str_starts_with($path, 'http') ? $path : SITE_URL . $path;

        for ($hops = 0; ; ++$hops) {
            $headers = [];
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RESOLVE => [HOST . ':443:' . getenv('SITE_IP'), HOST . ':80:' . getenv('SITE_IP')],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_PATH_AS_IS => true,
                CURLOPT_USERAGENT => DEVICES[$this->device],
                CURLOPT_TIMEOUT => 60,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => $this->headers,
                CURLOPT_COOKIE => implode('; ', array_map(static fn ($name, $value) => $name . '=' . $value, array_keys($this->cookies), $this->cookies)),
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                    if (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $headers[strtolower($name)][] = trim($value);
                    }

                    return strlen($line);
                },
            ]);
            if ($post !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
            }
            $body = curl_exec($curl);
            if ($body === false) {
                throw new RuntimeException($url . ': ' . curl_error($curl));
            }
            foreach ($headers['set-cookie'] ?? [] as $cookie) {
                [$name, $value] = explode('=', explode(';', $cookie)[0], 2);
                $this->cookies[$name] = $value;
            }
            $next = $headers['location'][0] ?? null;
            if (!$follow || $next === null || $hops === 5) {
                return new Response(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body, $headers, $url);
            }
            $url = match (true) {
                str_starts_with($next, 'http') => $next,
                str_starts_with($next, '/') => SITE_URL . $next,
                default => dirname($url) . '/' . $next,
            };
            $post = null;
        }
    }
}

function visit(string $path, string $device = 'desktop'): Response
{
    return (new Browser($device))->get($path);
}

/** @return array{array<string, string|string[]>, string} Fields and action of a form, as a browser would send it. */
function form(Response $page, string $id): array
{
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $page->body);
    $xpath = new DOMXPath($document);
    $form = $xpath->query("//form[@id='$id' or @name='$id']")->item(0)
        ?? throw new RuntimeException("No form $id at {$page->url} ({$page->code}): " . messages($page));
    $fields = [];
    foreach ($xpath->query('.//input|.//select|.//textarea', $form) as $input) {
        $name = $input->getAttribute('name');
        $type = strtolower($input->getAttribute('type'));
        if ($name === '' || $input->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)
            || (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
            continue;
        }
        if ($input->tagName === 'select') {
            $options = $xpath->query('.//option[@selected]', $input);
            $options = $options->length > 0 || $input->hasAttribute('multiple') ? $options : $xpath->query('(.//option)[1]', $input);
            foreach ($options as $option) {
                $fields[$name][] = $option->getAttribute('value');
            }
        } else {
            $value = $input->tagName === 'textarea' ? $input->textContent : $input->getAttribute('value');
            $fields[$name][] = $value === '' && $type === 'checkbox' ? 'on' : $value;
        }
    }

    return [$fields, $form->getAttribute('action')];
}

/** The messages that Joomla shows in the page. */
function messages(Response $page): string
{
    if (preg_match('/"joomla\.messages":(\[.*?\}\])/s', $page->body, $found)) {
        $texts = [];
        $groups = json_decode($found[1], true);
        array_walk_recursive($groups, static function ($text) use (&$texts): void {
            $texts[] = strip_tags((string) $text);
        });

        return implode(' | ', $texts);
    }

    return substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($page->body))), 0, 200);
}

/** The administrator that the checks create; the same session for all of them. */
function admin(): Browser
{
    static $browser;
    if ($browser === null) {
        $browser = new Browser();
        [$fields, $action] = form($browser->get('/administrator/index.php'), 'form-login');
        $page = $browser->post('/administrator/index.php', ['username' => 'mxlab', 'passwd' => getenv('MXLAB_PASSWORD')] + $fields);
        if (str_contains($page->body, 'form-login')) {
            throw new RuntimeException('Could not log in: ' . messages($page));
        }
    }

    return $browser;
}

/** Sends a task of an administrator list or button, with its token. */
function task(array $fields): string
{
    $page = admin()->get('/administrator/index.php?option=' . $fields['option'] . (isset($fields['view']) ? '&view=' . $fields['view'] : ''), true);
    preg_match('/"csrf\.token":"([0-9a-f]{32})"/', $page->body, $token) || throw new RuntimeException('No token: ' . messages($page));

    return messages(admin()->post('/administrator/index.php', $fields + ['boxchecked' => 1, $token[1] => 1]));
}

/** Opens a form of the administrator, changes some fields and saves it. */
function saveForm(string $option, string $edit, string $form, array $changes): string
{
    [$fields, $action] = form(admin()->get("/administrator/index.php?option=$option&task=$edit", true), $form);
    $message = messages(admin()->post($action, $changes + $fields));
    if (!preg_match('/saved/i', $message)) {
        throw new RuntimeException("$edit was not saved: $message");
    }

    return $message;
}

function saveArticle(string $name, string $title): string
{
    global $ids;

    return saveForm('com_content', 'article.edit&id=' . $ids[$name], 'item-form', ['jform[title]' => $title, 'task' => 'article.save']);
}

function saveMenuItem(string $name): string
{
    global $ids;

    return saveForm('com_menus', 'item.edit&id=' . $ids[$name], 'item-form', ['jform[note]' => 'n' . nextNumber(), 'task' => 'item.save']);
}

/** A number that no earlier version of a page has. */
function nextNumber(): int
{
    static $number;

    return $number = ($number ?? time()) + 1;
}

/** @return array{int, string} Exit code and output of a Joomla command. */
function console(string ...$arguments): array
{
    exec(escapeshellarg((string) getenv('SITE_PHP')) . ' ' . escapeshellarg(SITE_ROOT . '/cli/joomla.php') . ' '
        . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' --no-ansi --no-interaction 2>&1', $output, $code);

    return [$code, trim((string) preg_replace('/\s+/', ' ', implode("\n", $output)))];
}

function mustConsole(string ...$arguments): string
{
    [$code, $output] = console(...$arguments);
    if ($code !== 0) {
        throw new RuntimeException(implode(' ', $arguments) . ': ' . $output);
    }

    return $output;
}

function sql(string $query): mysqli_result|bool
{
    static $db, $prefix;
    if ($db === null) {
        require_once SITE_ROOT . '/configuration.php';
        $config = new JConfig();
        $db = new mysqli(explode(':', $config->host)[0], $config->user, $config->password, $config->db);
        $db->set_charset('utf8mb4');
        $prefix = $config->dbprefix;
    }

    return $db->query(str_replace('#__', $prefix, $query));
}

function value(string $query): mixed
{
    return sql($query)->fetch_row()[0] ?? null;
}

const PLUGIN = "type = 'plugin' AND folder = 'system' AND element = 'maxcache'";

/** @return string[] Stored pages, relative to the cache root. */
function stored(string $extension = '.html'): array
{
    clearstatcache();
    if (!is_dir(CACHE_ROOT)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(CACHE_ROOT, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with($file->getFilename(), $extension)) {
            $files[] = substr($file->getPathname(), strlen(CACHE_ROOT) + 1);
        }
    }
    sort($files);

    return $files;
}

/** @return string[] Copies of .htaccess, where this version keeps them or where versions before 0.1.50 did. */
function backupFiles(): array
{
    clearstatcache();

    return glob(SITE_ROOT . '/administrator/{,cache/}maxcache-backups/*', GLOB_BRACE);
}

/** @return array<string, string> Name and checksum of each copy. */
function backups(): array
{
    $files = backupFiles();
    $backups = array_combine(array_map('basename', $files), array_map('md5_file', $files));
    ksort($backups);

    return $backups;
}

function purge(): void
{
    mustConsole('maxcache:purge', '--confirm');
}

/** Changes the global configuration; Apache takes a moment to see the new file. */
function joomla(array $options): void
{
    static $current = [];
    $changed = array_diff_assoc($options, $current);
    if ($changed !== []) {
        mustConsole('config:set', ...array_map(static fn ($name, $value) => $name . '=' . $value, array_keys($changed), $changed));
        $current = $changed + $current;
        sleep(3);
    }
}

function installed(): array
{
    return array_column(sql("SELECT element FROM #__extensions WHERE element LIKE '%maxcache%' ORDER BY element")->fetch_all(), 0);
}

function install(string $package): void
{
    mustConsole('extension:install', '--path=' . __DIR__ . '/' . $package);
}

function uninstall(): string
{
    $id = value("SELECT extension_id FROM #__extensions WHERE type = 'package' AND element = 'pkg_maxcache'");

    return $id === null ? '' : mustConsole('extension:remove', (string) $id);
}

/**
 * Leaves MAxCache enabled with known settings, its server rules applied and nothing stored.
 */
function prepare(array $settings = [], array $configuration = [], bool $languages = false, bool $hidePrefix = false): void
{
    joomla($configuration + ['sef' => 'true', 'sef_rewrite' => 'true', 'sef_suffix' => 'false', 'unicodeslugs' => 'false', 'caching' => '0', 'gzip' => 'false', 'mailonline' => 'false']);
    sql('UPDATE #__languages SET published = ' . (int) $languages . " WHERE lang_code IN ('ca-ES', 'es-ES')");
    sql('UPDATE #__menu SET published = ' . (int) $languages . " WHERE menutype IN ('mxlab-ca', 'mxlab-es')");
    sql('UPDATE #__extensions SET enabled = ' . (int) $languages . ", params = '" . json_encode(['detect_browser' => '0', 'automatic_change' => '1',
        'item_associations' => '0', 'remove_default_prefix' => $hidePrefix ? '1' : '0', 'lang_cookie' => '0', 'alternate_meta' => '0'])
        . "' WHERE type = 'plugin' AND folder = 'system' AND element = 'languagefilter'");
    // The home page of the test site may have a form.
    $settings += ['cache_root' => CACHE_ROOT, 'vary_language' => (int) $languages, 'server_snippet_mode' => 'mod_maxcache', 'cache_form_pages' => '1', 'debug_headers' => '1', 'write_gzip' => '0', 'warm_pages' => '0'];
    sql("UPDATE #__extensions SET enabled = 1, params = JSON_SET(IF(params = '', '{}', params)" . implode('', array_map(
        static fn ($name, $value) => ", '$.$name', '$value'", array_keys($settings), $settings)) . ') WHERE ' . PLUGIN);
    if (status() !== 'applied') {
        $message = task(['option' => 'com_plugins', 'maxcache_action' => 'apply_snippet', 'extension_id' => value('SELECT extension_id FROM #__extensions WHERE ' . PLUGIN)]);
        if (status() !== 'applied') {
            throw new RuntimeException('The server rules were not applied: ' . $message);
        }
    }
    purge();
}

/** State of the server rules. The command fails when it has something to report. */
function status(): string
{
    return preg_match('/snippet state (\S+)/', console('maxcache:status')[1], $found) ? $found[1] : 'unknown';
}

$checks = 0;
$failures = [];

function check(string $label, bool $passes, string $found = ''): void
{
    global $checks, $failures;
    ++$checks;
    if (!$passes) {
        $failures[] = $label;
        echo '  FAILED: ', $label, $found !== '' ? ' — ' . $found : '', "\n";
    }
}

function checkStatic(string $label, string $path, string $device = 'desktop'): Response
{
    $page = visit($path, $device);
    check("$label: $path is static on $device", $page->code === 200 && $page->isStatic(), $page->served());

    return $page;
}
