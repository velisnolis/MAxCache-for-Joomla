<?php

declare(strict_types=1);

// Runs on the test account, outside the web folder: backs the site up, runs the checks and
// always puts everything back. Started by run.sh.

const FILES = ['.htaccess', 'configuration.php'];
const LANGUAGE_FILES = '{,administrator/}language/*/{plg_*_,mod_}maxcache*.ini';
// What the checks change: restored exactly, without anything added meanwhile.
const FOLDERS = [
    'api/.htaccess',
    'maxcache',
    'plugins/system/maxcache',
    'plugins/console/maxcache',
    'plugins/ajax/maxcachefragment',
    'modules/mod_maxcache_fragment',
    'media/plg_system_maxcache',
    'media/mod_maxcache_fragment',
    'administrator/manifests/packages',
    'administrator/maxcache-backups',
    'administrator/cache', // With the class map of Joomla: without it, a restored plugin is not found.
    'cache',
    'language/ca-ES',
    'language/es-ES',
];

// Errors to the screen: this site may send them to a log.
define('PHP', escapeshellarg((string) getenv('SITE_PHP')) . ' -d display_errors=stderr -d log_errors=0 -d html_errors=0');

$root = (string) getenv('SITE_ROOT');
$live = getenv('HOME') . '/maxcache-live';
$backup = $live . '/backup';

function stop(string $message): never
{
    echo $message, "\n";
    exit(3);
}

function run(string $command): void
{
    // exec() uses sh, which may not have pipefail.
    exec('bash -c ' . escapeshellarg('set -o pipefail; { ' . $command . '; } 2>&1'), $output, $code);
    if ($code !== 0) {
        throw new RuntimeException($command . ': ' . implode("\n", $output));
    }
}

function removeTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        chmod($path, 0700);
        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $item) {
            removeTree($item->getPathname());
        }
        rmdir($path);
    } elseif (is_file($path) || is_link($path)) {
        unlink($path);
    }
}

/** A command of the MariaDB client on the database of the site; the password goes in the environment. */
function client(string $command): string
{
    database();
    $config = new JConfig();

    return $command . ' --no-defaults --default-character-set=utf8mb4 -h ' . escapeshellarg(explode(':', $config->host)[0])
        . ' -u ' . escapeshellarg($config->user) . ' ' . escapeshellarg($config->db);
}

function database(): mysqli
{
    global $root;
    static $config;
    if ($config === null) {
        require $root . '/configuration.php';
        $config = new JConfig();
        putenv('MYSQL_PWD=' . $config->password);
    }

    return new mysqli(explode(':', $config->host)[0], $config->user, $config->password, $config->db);
}

/** @return array<string, string> Checksum of each table; sessions change on their own. */
function tables(): array
{
    $db = database();
    $names = array_column($db->query('SHOW TABLES')->fetch_all(), 0);
    $sums = [];
    foreach ($db->query('CHECKSUM TABLE `' . implode('`, `', $names) . '`')->fetch_all() as [$name, $sum]) {
        $sums[explode('.', $name, 2)[1]] = (string) $sum;
    }

    return array_filter($sums, static fn (string $name): bool => !str_ends_with($name, '_session'), ARRAY_FILTER_USE_KEY);
}

/** @return array<string, string> Size and date of each file, without caches and logs. */
function files(string $root): array
{
    $files = [];
    $skip = '#^(cache|tmp|administrator/logs)(/|$)|^administrator/cache/(?!maxcache-backups|autoload_psr4)|(^|/)error_log$#';
    $tree = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => !preg_match($skip, substr($file->getPathname(), strlen($root) + 1))
    ));
    foreach ($tree as $file) {
        $files[substr($file->getPathname(), strlen($root) + 1)] = $file->getSize() . ' ' . $file->getMTime();
    }

    return $files;
}

function answer(string $path): int
{
    $curl = curl_init(getenv('SITE_URL') . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_RESOLVE => [parse_url((string) getenv('SITE_URL'), PHP_URL_HOST) . ':443:' . getenv('SITE_IP')]]);
    curl_exec($curl);

    return curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
}

/** How the site and its console answer; the query keeps the pages from being stored. */
function health(string $root): array
{
    $health = [];
    foreach (['/?maxcache-live=1', '/administrator/index.php'] as $path) {
        $health[$path] = answer($path);
    }
    exec(PHP . ' ' . escapeshellarg($root . '/cli/joomla.php') . ' list 2>&1', $output, $health['console']);

    return $health;
}

function backUp(string $root, string $backup): void
{
    mkdir($backup . '.new', 0700);
    run(client('mariadb-dump') . ' --single-transaction --quick --routines --triggers | gzip -4 > ' . $backup . '.new/db.sql.gz');
    run('zcat ' . $backup . '.new/db.sql.gz | tail -1 | grep -q "Dump completed"');
    chdir($root);
    $paths = array_filter([...FILES, ...glob(LANGUAGE_FILES, GLOB_BRACE), ...FOLDERS], file_exists(...));
    run('tar czpf ' . $backup . '.new/files.tar.gz -C ' . escapeshellarg($root) . ' ' . implode(' ', $paths));
    file_put_contents($backup . '.new/state.json', json_encode(['health' => health($root), 'tables' => tables(), 'files' => files($root)], JSON_THROW_ON_ERROR));
    run('cd ' . $backup . '.new && sha256sum db.sql.gz files.tar.gz state.json > SHA256SUMS');
    rename($backup . '.new', $backup);
}

/** @return string[] What is different from the backup. */
function restore(string $root, string $backup): array
{
    run('cd ' . $backup . ' && sha256sum -c SHA256SUMS');
    $before = json_decode((string) file_get_contents($backup . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
    $db = database();
    foreach (array_column($db->query('SHOW TABLES')->fetch_all(), 0) as $table) {
        if (!isset($before['tables'][$table]) && !str_ends_with($table, '_session')) {
            $db->query('DROP TABLE `' . $table . '`');
        }
    }
    run('zcat ' . $backup . '/db.sql.gz | ' . client('mariadb'));
    chdir($root);
    array_map(removeTree(...), [...glob(LANGUAGE_FILES, GLOB_BRACE), ...FOLDERS]);
    run('tar xzpf ' . $backup . '/files.tar.gz -C ' . escapeshellarg($root));

    $different = [];
    foreach (['tables' => tables(), 'files' => files($root)] as $kind => $now) {
        foreach (array_keys($now + $before[$kind]) as $name) {
            if (($now[$name] ?? null) !== ($before[$kind][$name] ?? null)) {
                $different[] = rtrim($kind, 's') . ' ' . $name;
            }
        }
    }
    sleep(3); // PHP keeps the previous version of each file for a moment.
    foreach (health($root) as $what => $answer) {
        if ($answer !== $before['health'][$what]) {
            $different[] = $what . ' answers ' . $answer . ' instead of ' . $before['health'][$what];
        }
    }

    return $different;
}

error_reporting(E_ALL);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (posix_geteuid() === 0) {
    stop('Refusing to run as root.');
}
// A wrong setting must not point the checks, which rewrite the site, to a real one.
$mark = getenv('HOME') . '/.maxcache-test-site';
if (!is_file($mark) || trim((string) file_get_contents($mark)) !== $root) {
    stop('This is not marked as a test site. To mark it, write ' . $root . ' in ' . $mark . '.');
}

$code = 0;

if ($argv[1] === 'run') {
    if (is_dir($backup)) {
        stop('An earlier run did not restore the site. Look at it and use run.sh --restore.');
    }
    $db = database();
    $prefix = (new JConfig())->dbprefix;
    $active = $db->query("SELECT COUNT(*) FROM {$prefix}session WHERE client_id = 1 AND userid > 0 AND time > UNIX_TIMESTAMP() - 900")->fetch_row()[0];
    if ($active > 0) {
        stop('Somebody has used the administrator of the test site in the last 15 minutes. Their changes would be lost.');
    }
    if (health($root) !== ['/?maxcache-live=1' => 200, '/administrator/index.php' => 200, 'console' => 0]) {
        stop('The test site does not work: ' . json_encode(health($root), JSON_UNESCAPED_SLASHES));
    }
    removeTree($backup . '.new');
    $start = microtime(true);
    try {
        backUp($root, $backup);
    } catch (Throwable $error) {
        stop('The site was not touched. The backup failed: ' . $error->getMessage());
    }
    printf("Backup: %.1f s\n\n", microtime(true) - $start);
    // A remote manager that updates extensions or empties the cache now would spoil the checks,
    // and restoring the site would undo half of its work.
    file_put_contents($root . '/api/.htaccess', "ErrorDocument 503 \"Checks running\"\nRewriteEngine On\nRewriteRule ^ - [R=503,L]\n");
    chmod($root . '/api/.htaccess', 0644); // Or the server ignores it.
    if (answer('/api/index.php/v1/content/articles') === 503) {
        passthru('timeout 1500 ' . PHP . ' ' . escapeshellarg(__DIR__ . '/checks.php') . ' 2>&1', $code);
    } else {
        echo "The checks did not run: the Joomla API of the site is still open.\n";
        $code = 1;
    }
} elseif (!is_dir($backup)) {
    stop('There is nothing to restore.');
}

$start = microtime(true);
$different = restore($root, $backup);
if ($different === []) {
    removeTree($live . '/last-backup');
    rename($backup, $live . '/last-backup');
    printf("\nSite restored: %.1f s\n", microtime(true) - $start);
} else {
    echo "\nThe site is restored except for:\n  ", implode("\n  ", array_slice($different, 0, 40)), "\nThe backup stays in ", $backup, "\n";
    $code = 1;
}
foreach (glob($live . '/work.*') as $work) {
    removeTree($work);
}
exit($code);
