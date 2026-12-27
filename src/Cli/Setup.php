<?php

declare(strict_types=1);

namespace Rookery\Cli;

use PDO;

/**
 * The checks and the config file behind `php bin/rookery setup` (the questions themselves are in
 * bin/rookery). Kept separate so they can be tested.
 */
final class Setup
{
    public const PHP_MIN = '8.4.0';
    public const EXTENSIONS = ['pdo_mysql', 'sodium', 'openssl', 'mbstring', 'ctype', 'json', 'zlib'];

    /**
     * What this server is missing, in plain words. Empty = ready.
     * @return list<string>
     */
    public static function problems(string $appDir): array
    {
        $out = [];
        if (version_compare(PHP_VERSION, self::PHP_MIN, '<')) {
            $out[] = 'RookeryList needs PHP ' . self::PHP_MIN . ' or newer; this is ' . PHP_VERSION
                . '. Most hosting control panels let you choose the PHP version (pick 8.4).';
        }
        foreach (self::EXTENSIONS as $ext) {
            if (!extension_loaded($ext)) {
                $out[] = "PHP is missing the \"$ext\" extension. Turn it on in your hosting control panel (PHP settings / extensions).";
            }
        }
        foreach (['storage/uploads', 'storage/logs', 'config'] as $d) {
            if (!is_dir("$appDir/$d") || !is_writable("$appDir/$d")) {
                $out[] = "The folder $appDir/$d must exist and be writable.";
            }
        }
        return $out;
    }

    /**
     * "lists.example.com" or "https://lists.example.com/" → ["https://lists.example.com", "lists.example.com"], or an error.
     * @return array{0: string, 1: string}|string
     */
    public static function webAddress(string $input): array|string
    {
        $s = trim($input);
        if ($s === '') {
            return 'Please type the web address, for example https://lists.example.com';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $s)) {
            $s = "https://$s";
        }
        $p = parse_url($s);
        if ($p === false || !isset($p['host']) || isset($p['query']) || isset($p['fragment']) || isset($p['user'])) {
            return "That doesn't look like a web address. Example: https://lists.example.com";
        }
        $host = strtolower($p['host']);
        $local = in_array($host, ['localhost', '127.0.0.1'], true);
        if (($p['scheme'] ?? '') !== 'https' && !$local) {
            return 'The address must start with https:// (passkeys only work on secure sites). Most hosts turn on '
                . 'HTTPS for free with one click ("Let\'s Encrypt").';
        }
        if (isset($p['path']) && trim($p['path'], '/') !== '') {
            return 'RookeryList needs its own address (like https://lists.example.com), not a folder of another site '
                . '(like https://example.com/lists). Most hosts let you add a subdomain for free.';
        }
        if (!$local && !str_contains($host, '.')) {
            return "\"$host\" isn't a full web address. Example: https://lists.example.com";
        }
        $url = $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '');
        return [$url, $host];
    }

    /**
     * Can we reach the database, and is it MySQL 8? Returns null when fine, else a plain-words problem.
     */
    public static function databaseProblem(string $dsn, string $user, string $password): ?string
    {
        try {
            $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        } catch (\PDOException $e) {
            $m = $e->getMessage();
            return match (true) {
                str_contains($m, 'Access denied') => 'The database refused that user name or password. Check them in your control panel (and that the user was added to the database).',
                str_contains($m, 'Unknown database') => "That database doesn't exist. Create it in your control panel first, or check the name.",
                str_contains($m, 'getaddrinfo'), str_contains($m, 'Connection refused'), str_contains($m, 'No such file') =>
                    'Couldn\'t reach the database server. "localhost" is right for most hosts; your control panel shows the right one if not.',
                default => 'Couldn\'t connect to the database: ' . $m,
            };
        }
        return self::versionProblem($version);
    }

    /** Oldest MariaDB that knows MySQL 8's utf8mb4_0900_ai_ci collation (matching proven identical, 2026-12-27). */
    public const MARIADB_MIN = '11.4.5';

    /**
     * A plain reason this database server is too old or unsupported, or null when it is fine.
     * $version is SELECT VERSION(): "8.4.3", "11.4.14-MariaDB-ubu2404", "5.5.5-10.11.19-MariaDB"…
     */
    public static function versionProblem(string $version): ?string
    {
        $isMaria = stripos($version, 'mariadb') !== false;
        $plain = (string) preg_replace('/^5\.5\.5-/', '', $version);   // old MariaDB prefix
        $number = (string) preg_replace('/[^0-9.].*$/', '', $plain) ?: '0';
        if ($isMaria) {
            return version_compare($number, self::MARIADB_MIN, '<')
                ? "This database is MariaDB $number. RookeryList needs MariaDB " . self::MARIADB_MIN . ' or newer (or MySQL 8.0 or newer). '
                  . 'Ask your host for a newer version.'
                : null;
        }
        return version_compare($number, '8.0.0', '<') ? "This database is MySQL $number. RookeryList needs MySQL 8.0 or newer (or MariaDB "
            . self::MARIADB_MIN . ' or newer).' : null;
    }

    /**
     * The config file text. Values are written with var_export, so quotes or backslashes in a password are safe.
     * @param array{url: string, host: string, dsn: string, user: string, password: string, web_folder: ?string} $a
     */
    public static function configFile(array $a): string
    {
        $v = static fn (mixed $x): string => var_export($x, true);
        $web = $a['web_folder'] === null ? 'null' : $v($a['web_folder']);
        return <<<PHP
        <?php
        // RookeryList settings, written by `php bin/rookery setup` on {$v(gmdate('Y-m-d'))}.
        // Keep this file private (it holds the database password and the app key). See config.example.php
        // for every option. Losing app_key turns off everyone's authenticator-app codes (passkeys keep working).
        return [
            'app_url' => {$v($a['url'])},
            'app_name' => 'RookeryList',
            'rp_id' => {$v($a['host'])},
            'app_key' => {$v(base64_encode(random_bytes(32)))},
            'db' => [
                'dsn' => {$v($a['dsn'])},
                'user' => {$v($a['user'])},
                'password' => {$v($a['password'])},
            ],
            // Where a copy of the public files goes, for hosts whose website folder can't point at public/.
            // `php bin/rookery upgrade` refreshes it. null = the website folder IS RookeryList's public/ folder.
            'web_folder' => $web,
            'trust_proxy' => false,
            'debug' => false,
        ];

        PHP;
    }

    /** mysql DSN from the answers ("localhost" / "127.0.0.1:3307" / a socket path). */
    public static function dsn(string $server, string $database): string
    {
        $server = trim($server) === '' ? 'localhost' : trim($server);
        if (str_starts_with($server, '/')) {
            return "mysql:unix_socket=$server;dbname=$database;charset=utf8mb4";
        }
        if (preg_match('/^(.+):(\d+)$/', $server, $m)) {
            return "mysql:host={$m[1]};port={$m[2]};dbname=$database;charset=utf8mb4";
        }
        return "mysql:host=$server;dbname=$database;charset=utf8mb4";
    }
}
