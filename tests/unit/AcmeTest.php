<?php

declare(strict_types=1);

use SslPlugin\Acme\AcmeIssuer;
use SslPlugin\Acme\AcmeSettings;
use SslPlugin\DirectAdmin\AcmeSubscription;
use SslPlugin\DirectAdmin\Domains;
use SslPlugin\DirectAdmin\ProofFiles;
use SslPlugin\DirectAdmin\Sites;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Store\StoreData;

/**
 * The subscription connected (keys + account) in a fresh store folder, DirectAdmin's ACME settings per domain kept
 * in $configs (every domain starts with DirectAdmin's own Let's Encrypt).
 *
 * @return array{0:AcmeSubscription,1:FakeDa,2:string}
 */
$connected = static function (): array {
    $store = tempDir();
    (new AcmeSettings('https://acme.sectigo.com/v2/DV', 'kid_123', str_repeat('h', 32)))->save($store . '/' . AcmeIssuer::SETTINGS);
    file_put_contents($store . '/' . AcmeIssuer::STATE, json_encode(['account_url' => 'https://acme.example/acct/1']));
    $configs = [];
    $da      = FakeDa::account();
    $da->routes = [
        'GET /api/domain-tls/domains/*/acme-config' => static function (string $path) use (&$configs): array {
            $domain = rawurldecode(explode('/', $path)[4]);

            return [200, $configs[$domain] ?? ['enabled' => true, 'provider' => 'letsencrypt', 'skipDNSNames' => []]];
        },
        'PUT /api/domain-tls/domains/*/acme-config' => static function (string $path, ?string $body) use (&$configs): array {
            $configs[rawurldecode(explode('/', $path)[4])] = json_decode((string)$body, true);

            return [200, []];
        },
        'POST /api/domain-tls/domains/*' => [200, []],
        'GET /api/domain-tls/domains/*/files' => [200, ['cert' => '']],
        'GET /api/domain-tls/domains/*/acme-logs' => [200, []],
    ] + $da->routes;
    $api     = $da->api();
    $domains = new Domains($api, '/home/u1');
    $issuer  = new AcmeIssuer($store, new CurlTransport(), $domains, new Sites($api, $domains), new ProofFiles($store));

    return [new AcmeSubscription($api, $domains, $store, $issuer), $da, $store];
};

return [
    'acme: the background job applies the settings once, then only when something changed' => static function () use ($connected): void {
        [$acme, $da] = $connected();
        check($acme->connected(), 'connected');
        $data = new StoreData('test');
        same(['example.tld', 'second.tld'], $acme->applyDue($data));
        same(2, $da->count('PUT', '/api/domain-tls/domains/'));
        same([], $acme->applyDue($data), 'nothing changed');
        same(2, $da->count('PUT', '/api/domain-tls/domains/'), 'no call when nothing changed');
        $acme->setOn('second.tld', false, $data);
        same(3, $da->count('PUT', '/api/domain-tls/domains/'), 'switched off: given back at once');
        $calls = count($da->calls);
        same([], $acme->applyDue($data), 'the switch is part of what was applied');
        same($calls, count($da->calls), 'nothing asked of DirectAdmin (the domain list is known)');
    },
    'acme: the background job reads each domain\'s certificate at most hourly, the page always' => static function () use ($connected): void {
        [$acme, $da] = $connected();
        $data = new StoreData('test');
        $acme->apply($data);
        $acme->rows($data, AcmeSubscription::JOB_EVERY);
        $files = $da->count('GET', '/api/domain-tls/domains/example.tld/certs/');
        same(1, $files, 'read once');
        $acme->rows($data, AcmeSubscription::JOB_EVERY);
        same($files, $da->count('GET', '/api/domain-tls/domains/example.tld/certs/'), 'cached for the job');
        $acme->rows($data);
        same($files + 1, $da->count('GET', '/api/domain-tls/domains/example.tld/certs/'), 'the page reads it fresh');
    },
    'acme: a domain the page switched off is not switched on again by a job that read the state before' => static function () use ($connected): void {
        [$acme, , $store] = $connected();
        $data = new StoreData('test');
        $acme->apply($data);
        // the page, another process, switches example.tld off while the job runs
        together(1, '$s = json_decode(file_get_contents(' . var_export($store . '/' . AcmeSubscription::STATE, true) . '), true); $s["off"][] = "example.tld"; file_put_contents(' . var_export($store . '/' . AcmeSubscription::STATE, true) . ', json_encode($s));');
        $acme->apply($data);
        $state = json_decode((string)file_get_contents($store . '/' . AcmeSubscription::STATE), true);
        same(['example.tld'], $state['off'], 'kept');
        check(!isset($state['applied']['example.tld']), 'given back, not applied');
    },
];
