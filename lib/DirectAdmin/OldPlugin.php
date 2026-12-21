<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;

/**
 * Moves the orders of the earlier version, AutoInstall SSL 2.0 for DirectAdmin (the same ID, autoinstallssl), over
 * to this one.
 *
 * 2.0 keeps no list of orders and no tokens: the customer pasted the token on every visit. What it leaves behind is
 * the private key of an order it sent but did not install yet, as ~/.keys/<TheSSLStore order number>.key in the
 * customer's home (it deletes the key once the certificate is installed). Each such order is moved like this:
 *
 *  1. the order's token is read from the order itself, by its number, with the reseller API credentials saved in
 *     Settings (only an order of this reseller account answers),
 *  2. the token goes onto the list of the customer in whose home the key lies (bin/job.php adopt, run as that
 *     customer: the same checks as a token the customer adds),
 *  3. once the certificate is issued, the plugin finds the key in ~/.keys and installs it; nothing is reissued.
 *
 * A certificate 2.0 has already installed has no file left behind. The customer adds its token on the page and the
 * plugin takes the key from the installed certificate (Keys::findKeyFor).
 *
 * Root only lists the file names; it never opens a key. The token is never shown or logged.
 */
final class OldPlugin
{
    /**
     * What is kept of 2.0. This plugin has 2.0's ID and is installed in its place: scripts/install.sh puts 2.0's
     * setting (admin/config.json, the mode) here and removes 2.0's own files.
     */
    public const KEPT    = Plugin::DATA . '/earlier-2.0';
    public const RESULTS = Plugin::DATA . '/migration.json';
    /** orders moved by one press of "Move all": each takes a few seconds */
    public const BATCH = 15;
    private const PER_USER = 200;

    /** The environment 2.0 worked in (its admin setting LIVE / TEST), '' when it cannot be read */
    public static function environment(string $dir = self::KEPT): string
    {
        $config = is_file($dir . '/config.json') ? json_decode((string)@file_get_contents($dir . '/config.json'), true) : null;
        $mode   = is_array($config) ? strtoupper((string)($config['apiMode'] ?? '')) : '';

        return match ($mode) {
            'TEST'  => Environment::SANDBOX,
            'LIVE'  => Environment::PRODUCTION,
            default => '',
        };
    }

    /**
     * The orders 2.0 left a key for, per user: the order numbers from ~/.keys/<number>.key. Only looks at names.
     *
     * @return array<string,list<string>>
     */
    public static function found(string $usersDir = Plugin::USERS, ?\Closure $home = null): array
    {
        $home ??= static function (string $user): string {
            $account = posix_getpwnam($user);

            return $account === false || (int)$account['uid'] === 0 ? '' : (string)$account['dir'];
        };
        $found = [];
        foreach (glob($usersDir . '/*/user.conf') ?: [] as $file) {
            $user = basename(dirname($file));
            $dir  = Api::validUser($user) ? $home($user) : '';
            if ($dir === '' || !is_dir($dir . '/.keys') || is_link($dir . '/.keys')) {
                continue;
            }
            $orders = [];
            // the folder is the customer's: read name by name, never more than a few thousand of them
            $list   = @opendir($dir . '/.keys');
            $looked = 0;
            while ($list !== false && count($orders) < self::PER_USER && ++$looked <= 5000 && ($entry = readdir($list)) !== false) {
                $key   = $dir . '/.keys/' . $entry;
                $order = str_ends_with($entry, '.key') ? self::orderNumber(substr($entry, 0, -4)) : '';
                if ($order !== '' && !is_link($key) && is_file($key) && filesize($key) > 0) {
                    $orders[] = $order;
                }
            }
            if ($list !== false) {
                closedir($list);
            }
            if ($orders !== []) {
                sort($orders, SORT_NATURAL);
                $found[$user] = $orders;
            }
        }
        ksort($found);

        return $found;
    }

    /** How many orders are not moved yet, over all users */
    public static function waitingCount(array $found, array $results): int
    {
        return array_sum(array_map('count', self::waiting($found, $results)));
    }

    /**
     * What happened to each order so far: user => order => {at, ok, message}
     *
     * @return array<string,array<string,array{at:int,ok:bool,message:string}>>
     */
    public static function results(string $file = self::RESULTS): array
    {
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * Orders that are not moved yet (never tried, or tried without success)
     *
     * @param array<string,list<string>> $found
     * @param array<string,array<string,array<string,mixed>>> $results
     * @return array<string,list<string>>
     */
    public static function waiting(array $found, array $results): array
    {
        $waiting = [];
        foreach ($found as $user => $orders) {
            $left = array_values(array_filter($orders, static fn (string $order): bool => empty($results[$user][$order]['ok'])));
            if ($left !== []) {
                $waiting[$user] = $left;
            }
        }

        return $waiting;
    }

    /**
     * Moves the given orders of one user. Returns what happened to each order (also kept in RESULTS).
     *
     * @param list<string> $orders
     * @param ?\Closure(string,array<string,string>):?array $adopt tests: user + order => token -> order => {ok, message}
     * @param ?\Closure(string,string):array{status:int,body:string} $send tests: url + Authorization header -> answer
     * @return array<string,array{ok:bool,message:string}>
     */
    public static function move(
        string $user,
        array $orders,
        string $mode,
        string $credentialsFile = Plugin::CREDENTIALS,
        string $resultsFile = self::RESULTS,
        ?\Closure $adopt = null,
        ?\Closure $send = null,
        ?array $zones = null,
    ): array {
        $done   = [];
        $tokens = [];
        $zones  = $zones ?? self::zones($user);
        foreach (array_slice(array_unique($orders), 0, self::PER_USER) as $order) {
            // the ownership check happens here, as root: a token that is not the customer's never leaves root
            $token = self::fetchToken((string)$order, $mode, $credentialsFile, $send, $zones);
            if ($token instanceof Token) {
                $tokens[(string)$order] = $token->value();
            } else {
                $done[(string)$order] = ['ok' => false, 'message' => $token];
            }
        }
        if ($tokens !== []) {
            $answer = ($adopt ?? self::adoptAsUser(...))($user, $tokens);
            foreach ($tokens as $order => $token) {
                $one            = is_array($answer[$order] ?? null) ? $answer[$order] : null;
                $done[$order] = $one === null
                    ? ['ok' => false, 'message' => 'The order could not be added to the customer\'s list. See the log.']
                    : ['ok' => (bool)($one['ok'] ?? false), 'message' => substr((string)($one['message'] ?? ''), 0, 300)];
            }
        }
        unset($tokens);
        self::save($user, $done, $resultsFile);
        $moved = count(array_filter($done, static fn (array $one): bool => $one['ok']));
        Plugin::log('earlier plugin: ' . $moved . ' of ' . count($done) . ' order(s) of user ' . $user . ' moved');

        return $done;
    }

    /**
     * The token of an order, read from the order by its number with the reseller API credentials, and given only when
     * all the order's names are within $zones (the customer's domains): the order number comes from a file in the
     * customer's own home, so it may name someone else's order. An issued order lists no names of its own; they are
     * read from its certificate.
     *
     * @param ?\Closure(string,string):array{status:int,body:string} $send
     * @param list<string> $zones
     * @return Token|string the token, or why it is not given
     */
    public static function fetchToken(string $order, string $mode, string $credentialsFile, ?\Closure $send, array $zones): Token|string
    {
        $order = self::orderNumber($order);
        if ($order === '') {
            return 'This is not an order number of TheSSLStore.';
        }
        $header = Credentials::load($credentialsFile)->header($mode);
        if ($header === null) {
            return 'No TheSSLStore API credentials are saved for ' . ($mode === Environment::SANDBOX ? 'Test' : 'Live') . ' mode. Save them in Settings first.';
        }
        $url = (new Environment($mode))->baseFor(Token::VENDOR_TSS) . '/certificates/tls/' . $order;
        try {
            $answer = $send !== null ? $send($url, $header) : self::get($url, $header);
        } catch (TransportException $e) {
            return 'The certificate service did not answer when the order was read. Please try again later.';
        }
        if ($answer['status'] === 401 || $answer['status'] === 403) {
            return 'The saved TheSSLStore API credentials were not accepted. Check them in Settings.';
        }
        $data  = $answer['status'] === 200 ? json_decode($answer['body'], true) : null;
        $item  = is_array($data) && is_array($data['items'][0] ?? null) ? $data['items'][0] : [];
        $token = (string)($item['id'] ?? '') === $order ? self::token((string)($item['token'] ?? '')) : null;
        if ($token !== null) {
            $names = array_values(array_filter(array_map(static fn ($d): string => is_array($d) ? strtolower((string)($d['name'] ?? '')) : '', (array)($item['domains'] ?? []))));
            if ($names === []) {
                try {
                    $files = $send !== null ? $send($url . '/files', $header) : self::get($url . '/files', $header);
                    $names = $files['status'] === 200 ? self::certNames((array)json_decode($files['body'], true)) : [];
                } catch (TransportException $e) {
                    return 'The certificate service did not answer when the order was read. Please try again later.';
                }
            }
            if ($names === []) {
                return 'Not moved: the order has no domain names yet, so it cannot be matched to this customer. The customer can add the token on the AutoInstall SSL page.';
            }
            if (!self::namesWithin($names, $zones)) {
                return 'Not moved: the order is for ' . implode(', ', array_slice($names, 0, 3)) . ', which is not a domain of this customer.';
            }
        }

        return $token ?? 'Order ' . $order . ' could not be read with the saved credentials (it may belong to another reseller account, or to the other mode). The customer can add the token on the AutoInstall SSL page.';
    }

    /** A token as the certificate service gives it, in either of its two forms */
    public static function token(string $saved): ?Token
    {
        $saved = trim($saved);
        if ($saved === '') {
            return null;
        }
        foreach ([$saved, rtrim(base64_encode($saved), '=')] as $candidate) {
            try {
                $token = Token::parse($candidate);
                if ($token->vendor() === Token::VENDOR_TSS) {
                    return $token;
                }
            } catch (InvalidTokenException $e) {
                // try the other form
            }
        }

        return null;
    }

    /**
     * The DNS zones of a user's account (its domains and domain pointers), read by root from DirectAdmin's files.
     * An order is moved only when all its names are one of these or below one: the order number comes from a file
     * in the customer's own home, so it could name an order of another customer of the same reseller account.
     *
     * @return list<string>
     */
    public static function zones(string $user, string $usersDir = Plugin::USERS): array
    {
        if (!Api::validUser($user)) {
            return [];
        }
        $dir   = $usersDir . '/' . $user;
        $zones = [];
        foreach (preg_split('/\R/', (string)@file_get_contents($dir . '/domains.list')) ?: [] as $domain) {
            $domain = strtolower(trim($domain));
            if (!self::plainName($domain)) {
                continue;
            }
            $zones[] = $domain;
            foreach (preg_split('/\R/', (string)@file_get_contents($dir . '/domains/' . $domain . '.pointers')) ?: [] as $line) {
                $pointer = strtolower(trim(explode('=', $line, 2)[0]));
                if (self::plainName($pointer)) {
                    $zones[] = $pointer;
                }
            }
        }

        return array_values(array_unique($zones));
    }

    /** Whether every name is one of the zones or below one (a wildcard counts by its base); false for no names */
    public static function namesWithin(array $names, array $zones): bool
    {
        if ($names === [] || $zones === []) {
            return false;
        }
        foreach ($names as $name) {
            $name = strtolower(trim((string)$name));
            $name = str_starts_with($name, '*.') ? substr($name, 2) : $name;
            $in   = false;
            foreach ($zones as $zone) {
                if ($name === $zone || str_ends_with($name, '.' . $zone)) {
                    $in = true;
                    break;
                }
            }
            if (!$in) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names of the certificate in the Gateway's files answer (an issued TheSSLStore order lists no names of its
     * own any more): the subject alternative names of the first certificate that has any.
     *
     * @param array<string,mixed> $files
     * @return list<string>
     */
    public static function certNames(array $files): array
    {
        foreach ((array)($files['files'] ?? []) as $file) {
            $pem    = is_array($file) ? (string)($file['content'] ?? '') : '';
            $parsed = $pem !== '' ? @openssl_x509_parse($pem) : false;
            if (!is_array($parsed)) {
                continue;
            }
            $names = [];
            foreach (explode(',', (string)($parsed['extensions']['subjectAltName'] ?? '')) as $entry) {
                $entry = trim($entry);
                if (str_starts_with($entry, 'DNS:')) {
                    $names[] = strtolower(substr($entry, 4));
                }
            }
            if ($names !== []) {
                return array_values(array_unique($names));
            }
        }

        return [];
    }

    private static function plainName(string $name): bool
    {
        return $name !== '' && preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $name) === 1;
    }

    public static function orderNumber(string $order): string
    {
        $order = trim($order);

        return preg_match('/^[1-9][0-9]{0,14}$/', $order) === 1 ? $order : '';
    }

    /** @return array{status:int,body:string} */
    private static function get(string $url, string $header): array
    {
        $answer = (new CurlTransport())->send('GET', $url, ['Accept: application/json', 'Authorization: ' . $header, 'User-Agent: autoinstallssl-directadmin/' . Plugin::version()], null, 30);

        return ['status' => $answer->status, 'body' => $answer->body];
    }

    /**
     * Hands the tokens to bin/job.php adopt, run as the user (on stdin, never in the command line or environment).
     *
     * @param array<string,string> $tokens order => token
     * @return array<string,mixed>|null
     */
    private static function adoptAsUser(string $user, array $tokens): ?array
    {
        $account = posix_getpwnam($user);
        $runAs   = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
        if ($account === false || (int)$account['uid'] === 0 || $runAs === '' || !Api::validUser($user)) {
            return null;
        }
        $conf     = (string)@file_get_contents(Plugin::USERS . '/' . $user . '/user.conf');
        $language = preg_match('/^language=([A-Za-z_-]{2,10})$/m', $conf, $m) === 1 ? $m[1] : 'en';
        $process  = proc_open(
            [$runAs, '-u', $user, '--', Plugin::PHP, '-n', Plugin::DIR . '/bin/job.php', 'adopt'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            '/',
            ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => (string)$account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C', 'SSLPLUGIN_LANGUAGE' => $language],
        );
        if (!is_resource($process)) {
            return null;
        }
        fwrite($pipes[0], (string)json_encode(['tokens' => $tokens, 'zones' => self::zones($user)]));
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out      = '';
        $err      = '';
        $deadline = microtime(true) + 60 + 15 * count($tokens);
        while (true) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err .= (string)stream_get_contents($pipes[2], 4096);
            if (!proc_get_status($process)['running']) {
                $out .= (string)stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) >= $deadline || strlen($out) > 262144) {
                proc_terminate($process, 9);
                $out = '';
                break;
            }
            usleep(50000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $answer = json_decode($out, true);
        if (!is_array($answer)) {
            Plugin::log('earlier plugin: user ' . $user . ': no usable answer' . (trim($err) !== '' ? ': ' . substr(trim($err), 0, 300) : ''), 'error');

            return null;
        }

        return $answer;
    }

    /** @param array<string,array{ok:bool,message:string}> $done */
    private static function save(string $user, array $done, string $file): void
    {
        $json = new JsonFile($file);
        $json->locked(static function () use ($json, $user, $done): void {
            $all = $json->read();
            foreach ($done as $order => $one) {
                $all[$user][(string)$order] = ['at' => time()] + $one;
            }
            $json->write($all);
        });
    }
}
