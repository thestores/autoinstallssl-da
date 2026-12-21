<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Acme\AcmeIssuer;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\StoreData;

/**
 * The account's own ACME subscription on DirectAdmin (the server address and EAB keys the certificate seller shows).
 *
 * Unlike cPanel, the plugin does not run the ACME orders itself here: DirectAdmin answers
 * /.well-known/acme-challenge for every website from one folder of root's (/var/www/html, for its own Let's
 * Encrypt), so a user cannot place an http-01 proof. A user who could write there could prove every other user's
 * domains, so the plugin does not try. Instead it puts the subscription into DirectAdmin's own ACME settings of each
 * domain (provider + EAB keys, the same as the customer can do on DirectAdmin's SSL page), and DirectAdmin proves,
 * issues and renews as root, as it does for Let's Encrypt.
 *
 *   - DirectAdmin knows a fixed list of ACME servers (PROVIDERS); a subscription of another server cannot be used.
 *   - One provider per DirectAdmin domain: its subdomains and pointers get their certificates from it too.
 *   - mail. ftp. pop. smtp. of the domain go on DirectAdmin's skip list while the subscription is used, so a name
 *     that is not on the subscription does not make the whole certificate fail; taken off again afterwards.
 *   - A domain a certificate order of the plugin looks after is left alone.
 *   - What the domain had before (provider, keys, skip list) is kept and put back when the subscription is removed
 *     or switched off for the domain.
 *
 * The core's ACME client (AcmeIssuer) only registers the account with the subscription when it is connected: wrong
 * keys and the certificate authority's terms show up on the page, as on cPanel. Files in the account's store folder,
 * 0600: acme.json + acme-state.json (AcmeIssuer), da-acme.json (domains switched off, what each domain had before;
 * changed only under its lock, the page and the background job both change it), da-acme-rows.json (what DirectAdmin
 * last said each domain has, so the background job asks at most hourly).
 */
final class AcmeSubscription
{
    public const STATE = 'da-acme.json';
    public const ROWS  = 'da-acme-rows.json';
    /** the background job compares the settings and reads each domain's certificate at most this often (seconds) */
    public const JOB_EVERY = 3600;
    /** ACME server address => DirectAdmin's provider ID (DirectAdmin 1.716, /api/session/acme-data) */
    public const PROVIDERS = [
        'https://acme.sectigo.com/v2/DV'                          => 'sectigo',
        'https://acme.sectigo.com/v2/OV'                          => 'sectigoov',
        'https://acme.sectigo.com/v2/EV'                          => 'sectigoev',
        'https://one.digicert.com/mpki/api/v1/acme/v2/directory' => 'digicert',
        'https://emea.acme.atlas.globalsign.com/directory'        => 'globalsign',
        'https://dv.acme-v02.api.pki.goog/directory'              => 'googletrust',
        'https://acme.ssl.com/sslcom-dv-ecc'                      => 'sslcomecc',
        'https://acme.ssl.com/sslcom-dv-rsa'                      => 'sslcomrsa',
        'https://acme-api.actalis.com/acme/directory'             => 'actalis',
        'https://acme.zerossl.com/v2/DV90'                        => 'zerossl',
    ];
    /** DirectAdmin renews its ACME certificates this far into their life (acme_cert_lifetime_renew_threshold) */
    private const RENEW_AT = 0.65;
    /** the names DirectAdmin adds to a domain's certificate besides www (letsencrypt_list) */
    private const SERVICE_NAMES = ['mail', 'ftp', 'pop', 'smtp'];

    public function __construct(
        private readonly Api $api,
        private readonly Domains $domains,
        private readonly string $storeFolder,
        public readonly AcmeIssuer $issuer,
    ) {
    }

    public static function provider(string $directory): ?string
    {
        return self::PROVIDERS[rtrim(trim($directory), '/')] ?? null;
    }

    public function connected(): bool
    {
        return $this->issuer->connected() && self::provider((string)$this->issuer->settings()?->directory) !== null;
    }

    /**
     * The domains and what the subscription does for each, in the shape of the core's ACME page.
     *
     * @return array<int,array{website:string,names:string[],on:bool,taken:bool,not_after:int,issued_names:string[],left_out:array<string,string>,problem:string,next_try:int}>
     */
    public function rows(StoreData $data, int $maxAge = 0): array
    {
        $state = $this->state();
        $taken = self::taken($data);
        $cache = new JsonFile($this->storeFolder . '/' . self::ROWS);
        $seen  = $cache->read();
        $fresh = [];
        $rows  = [];
        foreach ($this->domainNames() as $domain) {
            $on   = !in_array($domain, (array)($state['off'] ?? []), true);
            $row  = ['website' => $domain, 'names' => [$domain, 'www.' . $domain], 'on' => $on, 'taken' => isset($taken[$domain]), 'not_after' => 0, 'issued_names' => [], 'left_out' => [], 'problem' => '', 'next_try' => 0, 'switch_at' => 0];
            $since = (int)($state['applied'][$domain] ?? 0);
            if ($on && !$row['taken'] && $since > 0) {
                $hit = is_array($seen[$domain] ?? null) ? $seen[$domain] : null;
                if ($hit !== null && (int)($hit['at'] ?? 0) >= $since && time() - (int)($hit['at'] ?? 0) < $maxAge) {
                    $now  = is_array($hit['now'] ?? null) ? $hit['now'] : null;
                    $last = (string)($hit['last'] ?? '');
                } else {
                    try {
                        $now = $this->issued($domain);
                    } catch (ApiException $e) {
                        $row['problem'] = \SslPlugin\I18n\Lang::t('DirectAdmin did not answer for this domain. Reload the page in a minute.');
                        $rows[]         = $row;
                        continue;
                    }
                    $last           = $this->lastOrder($domain, $since);
                    $fresh[$domain] = ['at' => time(), 'now' => $now, 'last' => $last];
                }
                if ($now !== null) {
                    $row['not_after']    = $now['not_after'];
                    $row['issued_names'] = $now['names'];
                    if ($last !== 'success') {
                        // DirectAdmin keeps a valid certificate and switches the provider at its renewal (a
                        // certificate's start date says little: Sectigo dates them back to midnight)
                        $row['switch_at'] = max(time(), $now['from'] + (int)(($now['not_after'] - $now['from']) * self::RENEW_AT));
                    }
                }
                if ($last === 'failure') {
                    $row['problem'] = \SslPlugin\I18n\Lang::t('The certificate authority refused the last request. DirectAdmin tries again by itself; its SSL page shows the details.');
                }
            }
            $rows[] = $row;
        }
        if ($fresh !== []) {
            $cache->write(array_intersect_key(array_merge($seen, $fresh), array_flip(array_column($rows, 'website'))));
        }

        return $rows;
    }

    /**
     * Puts the subscription into DirectAdmin's ACME settings of every domain it is on for, and takes it out of the
     * others. A setting that is already right is not sent again (DirectAdmin starts an order on every change).
     *
     * @return string[] the domains whose settings changed
     */
    public function apply(StoreData $data): array
    {
        $settings = $this->issuer->settings();
        $provider = $settings === null ? null : self::provider($settings->directory);
        if ($provider === null || !$this->issuer->connected()) {
            return [];
        }
        $taken   = self::taken($data);
        $changed = [];
        $failed  = null;
        foreach ($this->domainNames() as $domain) {
            try {
                // one domain at a time under the state's lock, on the state as it is now: a domain the customer
                // switched off on the page meanwhile is not switched on again here
                $this->locked(function () use ($domain, $provider, $settings, $taken, &$changed): void {
                    $state        = $this->state();
                    $state['kid'] = $settings->kid; // whose keys the subscription's are, for a release after it was removed
                    try {
                        if ($this->applyOne($domain, $provider, $settings, $state, $taken)) {
                            $changed[] = $domain;
                        }
                    } finally {
                        $this->saveState($state);
                    }
                });
            } catch (ApiException $e) {
                // this domain is tried again on the next run; the others still get theirs, and what was done is kept
                $failed ??= $e;
            }
        }
        $this->locked(function () use ($data, $failed): void {
            $state                = $this->state();
            // a domain DirectAdmin did not answer for is tried again in ten minutes, not only in an hour
            $state['applied_at']  = $failed === null ? time() : time() - self::JOB_EVERY + 600;
            $state['fingerprint'] = $this->fingerprint($data);
            $this->saveState($state);
        });
        if ($failed !== null && $changed === []) {
            throw $failed;
        }

        return $changed;
    }

    /**
     * apply() for the background job: only when something it depends on changed (the domains, the orders of the
     * plugin, the keys, the domains switched off) or $every seconds after the last time.
     *
     * @return string[] the domains whose settings changed
     */
    public function applyDue(StoreData $data, int $every = self::JOB_EVERY): array
    {
        $state = $this->state();
        if (time() - (int)($state['applied_at'] ?? 0) < $every && ($state['fingerprint'] ?? '') === $this->fingerprint($data)) {
            return [];
        }

        return $this->apply($data);
    }

    private function fingerprint(StoreData $data): string
    {
        $state = $this->state();

        return sha1((string)json_encode([
            $this->domainNames(),
            array_keys(self::taken($data)),
            $this->issuer->settings()?->kid,
            $this->issuer->settings()?->directory,
            array_values((array)($state['off'] ?? [])),
        ]));
    }

    /**
     * @param array<string,mixed> $state changed in place
     * @param array<string,true> $taken
     */
    private function applyOne(string $domain, string $provider, \SslPlugin\Acme\AcmeSettings $settings, array &$state, array $taken): bool
    {
        if (in_array($domain, (array)($state['off'] ?? []), true) || isset($taken[$domain])) {
            return $this->release($domain, $state);
        }
        $config = $this->config($domain);
        if (!isset($state['before'][$domain])) {
            $state['before'][$domain] = [
                'enabled'  => !empty($config['enabled']),
                'provider' => (string)($config['provider'] ?? ''),
                'kid'      => (string)($config['externalAccountKeyID'] ?? ''),
                'hmac'     => (string)($config['externalAccountHMAC'] ?? ''),
                'skip'     => array_values(array_map('strval', (array)($config['skipDNSNames'] ?? []))),
            ];
        }
        $skip   = array_map('strval', (array)($config['skipDNSNames'] ?? []));
        $wanted = array_values(array_unique(array_merge($skip, array_map(static fn (string $s): string => $s . '.' . $domain, self::SERVICE_NAMES))));
        $right  = !empty($config['enabled']) && ($config['provider'] ?? '') === $provider
            && ($config['externalAccountKeyID'] ?? '') === $settings->kid && ($config['externalAccountHMAC'] ?? '') === $settings->hmacKey()
            && array_diff($wanted, $skip) === [];
        if ($right) {
            // already set this way before (by the customer on DirectAdmin's page): its certificate counts
            $state['applied'][$domain] ??= 1;

            return false;
        }
        $config['enabled']              = true;
        $config['provider']             = $provider;
        $config['externalAccountKeyID'] = $settings->kid;
        $config['externalAccountHMAC']  = $settings->hmacKey();
        $config['skipDNSNames']         = $wanted;
        $this->save($domain, $config);
        $state['applied'][$domain] = time();

        return true;
    }

    /** Switches the subscription on or off for one domain (applied at once when $data is given). */
    public function setOn(string $domain, bool $on, StoreData $data): void
    {
        $this->locked(function () use ($domain, $on): void {
            $state = $this->state();
            $off   = array_values(array_diff((array)($state['off'] ?? []), [$domain]));
            if (!$on) {
                $off[] = $domain;
            }
            $state['off'] = $off;
            $this->saveState($state);
        });
        $this->apply($data);
    }

    /** Takes the subscription out of every domain (their earlier settings come back) and forgets it. */
    public function disconnect(): void
    {
        $this->releaseAll();
        $this->issuer->disconnect();
    }

    /**
     * After the subscription was removed: domains DirectAdmin did not answer for then get their earlier settings
     * now (the background run calls this while no subscription is connected).
     */
    public function leftovers(): void
    {
        if (!$this->issuer->connected() && is_file($this->storeFolder . '/' . self::STATE)) {
            $this->releaseAll();
        }
    }

    private function releaseAll(): void
    {
        $this->locked(function (): void {
            $this->releaseAllLocked();
        });
    }

    private function releaseAllLocked(): void
    {
        $state = $this->state();
        $state['off'] = [];
        foreach (array_keys((array)($state['before'] ?? [])) as $domain) {
            try {
                $this->release((string)$domain, $state);
            } catch (ApiException $e) {
                // DirectAdmin did not answer for it: kept, the next background run tries again
            }
        }
        if (array_filter((array)($state['before'] ?? [])) === []) {
            @unlink($this->storeFolder . '/' . self::STATE);
            @unlink($this->storeFolder . '/' . self::ROWS);
        } else {
            $this->saveState($state);
        }
    }

    /**
     * Puts back what the domain had before the subscription, if the subscription is what it has now.
     *
     * @param array<string,mixed> $state changed in place
     */
    private function release(string $domain, array &$state): bool
    {
        $before = $state['before'][$domain] ?? null;
        if (!is_array($before)) {
            return false;
        }
        $ours   = $this->issuer->settings()?->kid ?? (string)($state['kid'] ?? '');
        $config = $this->config($domain);
        if ($ours !== '' && ($config['externalAccountKeyID'] ?? '') !== $ours) {
            unset($state['before'][$domain], $state['applied'][$domain]);
            $this->saveState($state);

            return false; // someone set other keys since: theirs now
        }
        $added = array_map(static fn (string $s): string => $s . '.' . $domain, self::SERVICE_NAMES);
        $skip  = array_values(array_filter(
            array_map('strval', (array)($config['skipDNSNames'] ?? [])),
            static fn (string $n): bool => !in_array($n, $added, true) || in_array($n, (array)$before['skip'], true)
        ));
        $config['enabled']              = (bool)($before['enabled'] ?? true); // records before 0.17.1 kept no 'enabled'
        $config['provider']             = $before['provider'] !== '' ? $before['provider'] : 'letsencrypt';
        $config['externalAccountKeyID'] = (string)$before['kid'];
        $config['externalAccountHMAC']  = (string)$before['hmac'];
        $config['skipDNSNames']         = $skip;
        $this->save($domain, $config);
        // forgotten only once the earlier settings are back (a failed write is tried again on the next run)
        unset($state['before'][$domain], $state['applied'][$domain]);
        $this->saveState($state);

        return true;
    }

    /** @return string[] DirectAdmin domains of the account (the level ACME settings live on) */
    private function domainNames(): array
    {
        return $this->domains->domainNames();
    }

    /** @return array<string,true> domains a live certificate order of the plugin is installed on */
    private static function taken(StoreData $data): array
    {
        $taken = [];
        foreach ($data->all() as $record) {
            if (Renewal::retired($record) || $record->stage === Snapshot::STAGE_ENDED) {
                continue;
            }
            foreach ((array)($record->installed['sites'] ?? []) as $site) {
                $taken[strtolower((string)$site)] = true;
            }
        }

        return $taken;
    }

    /**
     * The certificate of the domain's own slot now
     *
     * @return array{from:int,not_after:int,names:string[]}|null
     */
    private function issued(string $domain): ?array
    {
        $answer = $this->api->json('GET', '/api/domain-tls/domains/' . rawurlencode($domain) . '/certs/' . rawurlencode($domain) . '/files');
        $pem    = is_array($answer['data']) ? trim((string)($answer['data']['cert'] ?? '')) : '';
        $parsed = $answer['status'] === 200 && $pem !== '' ? openssl_x509_parse($pem) : false;
        if (!is_array($parsed) || !empty($answer['data']['certData']['selfSigned'])) {
            return null;
        }
        $names = [];
        foreach (explode(',', (string)($parsed['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);
            if (str_starts_with($entry, 'DNS:')) {
                $names[] = substr($entry, 4);
            }
        }

        return ['from' => (int)($parsed['validFrom_time_t'] ?? 0), 'not_after' => (int)($parsed['validTo_time_t'] ?? 0), 'names' => $names];
    }

    /**
     * How DirectAdmin's newest ACME order for the domain since the subscription was set ended: 'success', 'failure',
     * '' (none yet, or still running). Newest first in DirectAdmin's list.
     */
    private function lastOrder(string $domain, int $since): string
    {
        try {
            $answer = $this->api->json('GET', '/api/domain-tls/domains/' . rawurlencode($domain) . '/acme-logs');
        } catch (ApiException $e) {
            return '';
        }
        foreach (is_array($answer['data']) ? $answer['data'] : [] as $log) {
            if (!is_array($log)) {
                continue;
            }
            if ((int)strtotime((string)($log['createTime'] ?? '')) < $since - 60) {
                return '';
            }

            return in_array($log['status'] ?? '', ['success', 'failure'], true) ? (string)$log['status'] : '';
        }

        return '';
    }

    /** @return array<string,mixed> */
    private function config(string $domain): array
    {
        $answer = $this->api->json('GET', '/api/domain-tls/domains/' . rawurlencode($domain) . '/acme-config');
        if ($answer['status'] !== 200 || !is_array($answer['data'])) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('The ACME settings of {domain} could not be read.', ['domain' => $domain]));
        }

        return $answer['data'];
    }

    /** @param array<string,mixed> $config */
    private function save(string $domain, array $config): void
    {
        foreach ($config as $field => $value) {
            if ($value === [] && $field !== 'skipDNSNames') {
                $config[$field] = new \stdClass(); // dnsEnvironment is an object; [] would be refused (HTTP 400)
            }
        }
        $answer = $this->api->json('PUT', '/api/domain-tls/domains/' . rawurlencode($domain) . '/acme-config', $config);
        if ($answer['status'] >= 300) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('The ACME settings of {domain} could not be changed.', ['domain' => $domain]));
        }
        // a changed setting alone starts nothing: DirectAdmin's own SSL page asks for the certificates right after
        // saving, and so does the plugin (DirectAdmin runs the orders in the background)
        try {
            $this->api->json('POST', '/api/domain-tls/domains/' . rawurlencode($domain) . '/provision-certs');
        } catch (ApiException $e) {
            // DirectAdmin's own renewal run requests them later
        }
    }

    /** @return array<string,mixed> */
    private function state(): array
    {
        return $this->stateFile()->read();
    }

    /** @param array<string,mixed> $state */
    private function saveState(array $state): void
    {
        $this->stateFile()->write($state);
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        return $this->stateFile()->locked($work);
    }

    private function stateFile(): JsonFile
    {
        return new JsonFile($this->storeFolder . '/' . self::STATE);
    }
}
