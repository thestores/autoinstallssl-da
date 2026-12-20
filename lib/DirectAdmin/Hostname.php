<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * The server's own certificate (DirectAdmin's panel on :2222, and the mail and FTP servers): the certificate of the
 * server's host name, which belongs to no user's domain.
 *
 * The server owner buys a token like for any website and orders the certificate from the user level of ONE
 * administrator account, chosen on the administrator's page ("Order it from my account"). That account then sees
 * the host name among its websites; everything else (proof, issue, install, renewal, reissue, alerts) is the
 * usual flow and runs as that account, like every certificate of the plugin.
 *
 *   data/hostname.json   {"user": "admin", "name": "server.example.com"}; root's, 0644 (the user pages read it)
 *   /var/www/html        the folder DirectAdmin's web server answers the host name from (the default website);
 *                        .well-known/pki-validation in it belongs to the chosen account, so its validation files
 *                        can be written there without root
 *   install              DirectAdmin's server TLS API (/api/server-tls/files, administrators only); DirectAdmin's
 *                        own ACME for the host name is switched off, like the skip list does for a domain
 */
final class Hostname
{
    public const FILE   = Plugin::DATA . '/hostname.json';
    public const ROOT   = '/var/www/html';
    public const FOLDER = self::ROOT . '/.well-known/pki-validation';
    public const TYPE   = 'server_hostname';

    /** @var array{user:string,name:string}|null|false false = not read yet */
    private static array|null|false $setting = false;

    /** @return array{user:string,name:string}|null who orders the host name's certificate, null when nobody does */
    public static function setting(): ?array
    {
        if (self::$setting !== false) {
            return self::$setting;
        }
        $data = is_file(self::FILE) && !is_link(self::FILE) ? json_decode((string)@file_get_contents(self::FILE), true) : null;
        $user = is_array($data) ? (string)($data['user'] ?? '') : '';
        $name = is_array($data) ? self::plain((string)($data['name'] ?? '')) : '';

        return self::$setting = Api::validUser($user) && self::validName($name) ? ['user' => $user, 'name' => $name] : null;
    }

    /** The host name when this user is the account that orders its certificate, '' otherwise. */
    public static function forUser(string $user): string
    {
        $setting = self::setting();

        return $setting !== null && $setting['user'] === $user ? $setting['name'] : '';
    }

    /** Root only: the host name DirectAdmin uses (servername= in directadmin.conf, the system's name otherwise). */
    public static function serverName(): string
    {
        $conf = (string)@file_get_contents('/usr/local/directadmin/conf/directadmin.conf');
        $name = preg_match('/^servername=(.+)$/m', $conf, $m) === 1 ? self::plain($m[1]) : self::plain((string)gethostname());

        return self::validName($name) ? $name : '';
    }

    /**
     * Root only: the host name's certificate is ordered from this administrator's account from now on. Writes the
     * setting and gives the validation folder to the account.
     *
     * @throws \RuntimeException with a reason the administrator can read
     */
    public static function enable(string $user): void
    {
        if (!Api::validUser($user) || preg_match('/^usertype=admin$/m', (string)@file_get_contents(Plugin::USERS . '/' . $user . '/user.conf')) !== 1) {
            throw new \RuntimeException('Only an administrator account can order the server certificate.');
        }
        $name = self::serverName();
        if ($name === '') {
            throw new \RuntimeException('The server has no host name a certificate can be issued for (DirectAdmin: Server Manager → Administrator Settings).');
        }
        self::folder($user);
        self::write(['user' => $user, 'name' => $name]);
    }

    /** Root only: nobody orders the host name's certificate any more (the certificate in place stays). */
    /** @return array<string,mixed> DirectAdmin's ACME settings of the host name's certificate */
    public static function acme(Api $api): array
    {
        $answer = $api->json('GET', '/api/server-tls/acme-config');
        if ($answer['status'] !== 200 || !is_array($answer['data'])) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('The ACME settings of the server certificate could not be read.'));
        }

        return $answer['data'];
    }

    /** DirectAdmin's own ACME for the host name on or off (it would replace a certificate it does not manage). */
    public static function setAcme(Api $api, bool $on): void
    {
        $config = self::acme($api);
        if ((bool)($config['enabled'] ?? false) === $on) {
            return;
        }
        $config['enabled'] = $on;
        foreach ($config as $field => $value) {
            if ($value === [] && $field !== 'additionalDomains') {
                $config[$field] = new \stdClass(); // dnsEnvironment is a JSON object (see Sites::setSkipped)
            }
        }
        $answer = $api->json('PUT', '/api/server-tls/acme-config', $config);
        if ($answer['status'] >= 300) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('The ACME settings of the server certificate could not be changed.'));
        }
    }

    /**
     * DirectAdmin renews the host name's certificate itself again, when its ACME was set up before (a provider is
     * chosen): switched on, it replaces the certificate when that is due. False when no provider was ever chosen.
     */
    public static function acmeBack(Api $api): bool
    {
        if ((string)(self::acme($api)['provider'] ?? '') === '') {
            return false;
        }
        self::setAcme($api, true);

        return true;
    }

    public static function disable(): void
    {
        @unlink(self::FILE);
        self::$setting = null;
    }

    /**
     * Root only, every scheduler run: keeps the setting in step with the server (a changed host name, a removed
     * account) and the validation folder with its owner (a web server rebuild may reset /var/www/html).
     */
    public static function refresh(): void
    {
        $setting = self::setting();
        if ($setting === null) {
            return;
        }
        if (!is_file(Plugin::USERS . '/' . $setting['user'] . '/user.conf') || posix_getpwnam($setting['user']) === false) {
            self::disable();
            Plugin::log('server certificate: account ' . $setting['user'] . ' was removed, nobody orders the host name\'s certificate now');

            return;
        }
        $name = self::serverName();
        if ($name !== '' && $name !== $setting['name']) {
            self::write(['user' => $setting['user'], 'name' => $name]);
            Plugin::log('server certificate: the host name is ' . $name . ' now');
        }
        try {
            self::folder($setting['user']);
        } catch (\RuntimeException $e) {
            Plugin::log('server certificate: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * What the server serves now, as the administrator's page shows it (root reads DirectAdmin's own copy).
     *
     * @return array{subject:string,issuer:string,not_after:int,names:string[]}|null
     */
    public static function installed(): ?array
    {
        $info = @openssl_x509_parse((string)@file_get_contents('/usr/local/directadmin/conf/cacert.pem'));
        if (!is_array($info)) {
            return null;
        }
        $names = [];
        foreach (explode(',', (string)($info['extensions']['subjectAltName'] ?? '')) as $entry) {
            if (str_starts_with(trim($entry), 'DNS:')) {
                $names[] = substr(trim($entry), 4);
            }
        }

        return [
            'subject'   => (string)($info['subject']['CN'] ?? ''),
            'issuer'    => (string)($info['issuer']['O'] ?? $info['issuer']['CN'] ?? ''),
            'not_after' => (int)($info['validTo_time_t'] ?? 0),
            'names'     => $names,
        ];
    }

    /** Root only: /var/www/html/.well-known/pki-validation, owned by the account, no links on the way. */
    private static function folder(string $user): void
    {
        $account = posix_getpwnam($user);
        if ($account === false || (int)$account['uid'] === 0) {
            throw new \RuntimeException('The account ' . $user . ' was not found on the server.');
        }
        if (!is_dir(self::ROOT) || is_link(self::ROOT)) {
            throw new \RuntimeException('The folder of the server\'s default website (' . self::ROOT . ') was not found.');
        }
        $known = self::ROOT . '/.well-known';
        foreach ([$known, self::FOLDER] as $dir) {
            if (is_link($dir)) {
                throw new \RuntimeException($dir . ' is a link, so it was left alone.');
            }
            if (!is_dir($dir) && !@mkdir($dir, 0755)) {
                throw new \RuntimeException($dir . ' could not be created.');
            }
        }
        // root gives the last folder away: only safe while nobody else can swap it for a link in between, so the
        // folders above it must be root's and writable by root alone
        clearstatcache();
        if (!is_link($known) && @fileowner($known) === 0) {
            @chmod($known, 0755);
        }
        clearstatcache();
        foreach ([self::ROOT, $known] as $dir) {
            $stat = @lstat($dir);
            if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
                throw new \RuntimeException($dir . ' must belong to root and be writable by root alone; it was left as it is.');
            }
        }
        if (!@lchown(self::FOLDER, (int)$account['uid']) || !@lchgrp(self::FOLDER, (int)$account['gid']) || is_link(self::FOLDER) || !@chmod(self::FOLDER, 0755)) {
            throw new \RuntimeException(self::FOLDER . ' could not be given to ' . $user . '.');
        }
    }

    /** @param array{user:string,name:string} $setting */
    private static function write(array $setting): void
    {
        $temp = self::FILE . '.new';
        @unlink($temp);
        if (@file_put_contents($temp, json_encode($setting, JSON_UNESCAPED_SLASHES) . "\n") === false || !@chmod($temp, 0644) || !@rename($temp, self::FILE)) {
            @unlink($temp);
            throw new \RuntimeException('The setting could not be saved (' . self::FILE . ').');
        }
        self::$setting = $setting;
    }

    public static function validName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $name) === 1;
    }

    private static function plain(string $name): string
    {
        return rtrim(strtolower(trim($name)), '.');
    }
}
