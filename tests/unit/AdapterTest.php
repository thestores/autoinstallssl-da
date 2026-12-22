<?php

declare(strict_types=1);

use SslPlugin\Panel\ProofException;
use SslPlugin\DirectAdmin\Domains;
use SslPlugin\DirectAdmin\Handover;
use SslPlugin\DirectAdmin\JobRunner;
use SslPlugin\DirectAdmin\ProofFiles;
use SslPlugin\DirectAdmin\ProofZones;
use SslPlugin\DirectAdmin\Sites;
use SslPlugin\DirectAdmin\SkipLedger;
use SslPlugin\Order\CertBundle;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * DirectAdmin with the account of FakeDa::account() and certificate slots: $slots = slot => [certificate PEM,
 * on the skip list]. Records every acme-config change.
 */
$withSlots = static function (array $slots, bool $broken = false): FakeDa {
    $da    = FakeDa::account($broken);
    $skips = [];
    foreach ($slots as $slot => [, $skipped]) {
        if ($skipped) {
            $skips[] = $slot;
        }
    }
    $da->routes = [
        'GET /api/domain-tls/domains/*/acme-config' => static function () use (&$skips): array {
            return [200, ['enabled' => true, 'skipDNSNames' => $skips]];
        },
        'PUT /api/domain-tls/domains/*/acme-config' => static function (string $path, ?string $body) use (&$skips): array {
            $skips = (array)(json_decode((string)$body, true)['skipDNSNames'] ?? []);

            return [200, []];
        },
        'GET /api/domain-tls/domains/*' => static function (string $path) use ($slots): array {
            $slot = rawurldecode(explode('/', $path)[6] ?? '');

            return isset($slots[$slot]) ? [200, ['cert' => $slots[$slot][0], 'key' => 'k', 'chain' => []]] : [404, []];
        },
        'POST /api/domain-tls/domains/*' => [200, []],
        'GET /CMD_API_ADDITIONAL_DOMAINS*' => [200, []],
    ] + $da->routes;

    return $da;
};

$record = static function (array $sites, string $print, string $stage = 'issued'): Record {
    $record            = Record::create();
    $record->stage     = $stage;
    $record->installed = ['fingerprint' => $print, 'sites' => $sites];

    return $record;
};

$store = static function (Record ...$records): StoreData {
    $data = new StoreData('test');
    foreach ($records as $record) {
        $data->put($record);
    }

    return $data;
};

return [
    'domains: the list is complete when DirectAdmin answered for every domain' => static function (): void {
        $domains = new Domains(FakeDa::account()->api(), '/home/u1');
        same(['example.tld', 'blog.second.tld', 'second.tld', 'shop.example.tld'], $domains->names(), 'main domain first, then by name');
        check($domains->complete(), 'complete');
        same(['example.tld', 'second.tld'], $domains->domainNames(), 'domains alone, not the other user');
    },
    'domains: a subdomain list DirectAdmin did not give makes the list incomplete' => static function (): void {
        $domains = new Domains(FakeDa::account(true)->api(), '/home/u1');
        check(!in_array('blog.second.tld', $domains->names(), true), 'left out');
        check(!$domains->complete(), 'incomplete');
    },
    'domains: domainNames() asks DirectAdmin once and nothing about subdomains' => static function (): void {
        $da      = FakeDa::account();
        $domains = new Domains($da->api(), '/home/u1');
        $domains->domainNames();
        $domains->domainNames();
        same(1, $da->count('GET', '/api/domain-tls/domains'));
        same(0, $da->count('GET', '/CMD_SUBDOMAIN'));
    },
    'handover: a slot no live certificate needs is given back' => static function () use ($withSlots, $record, $store): void {
        $pem    = certificate('shop.example.tld');
        $print  = CertBundle::fingerprintOf($pem);
        $da     = $withSlots(['shop.example.tld' => [$pem, true]]);
        $ledger = new SkipLedger(tempDir() . '/da-skipped.json');
        $ledger->record('shop.example.tld', $print);
        $api     = $da->api();
        $domains = new Domains($api, '/home/u1');
        $handed  = (new Handover($domains, new Sites($api, $domains, $ledger), $ledger))->run($store($record(['shop.example.tld'], $print, 'ended')));
        same(['shop.example.tld'], $handed);
        same(1, $da->count('POST', '/api/domain-tls/domains/example.tld/provision-certs'));
    },
    'handover: nothing is given back while DirectAdmin did not list every website' => static function () use ($withSlots, $record, $store): void {
        $pem    = certificate('shop.example.tld');
        $print  = CertBundle::fingerprintOf($pem);
        $da     = $withSlots(['shop.example.tld' => [$pem, true]], true);
        $ledger = new SkipLedger(tempDir() . '/da-skipped.json');
        $ledger->record('shop.example.tld', $print);
        $api     = $da->api();
        $domains = new Domains($api, '/home/u1');
        same([], (new Handover($domains, new Sites($api, $domains, $ledger), $ledger))->run($store($record(['shop.example.tld'], $print, 'ended'))));
        same(0, $da->count('POST', '/api/domain-tls/domains'));
        same([$print], array_values($ledger->all()), 'still the plugin\'s');
    },
    'handover: a certificate installed meanwhile keeps its slot' => static function () use ($withSlots, $record, $store): void {
        $pem    = certificate('shop.example.tld');
        $print  = CertBundle::fingerprintOf($pem);
        $da     = $withSlots(['shop.example.tld' => [$pem, true]]);
        $ledger = new SkipLedger(tempDir() . '/da-skipped.json');
        $ledger->record('shop.example.tld', $print);
        $api     = $da->api();
        $domains = new Domains($api, '/home/u1');
        $fresh   = static fn (): StoreData => $store($record(['shop.example.tld'], $print));
        same([], (new Handover($domains, new Sites($api, $domains, $ledger), $ledger))->run($store($record(['shop.example.tld'], $print, 'ended')), $fresh));
        same(0, $da->count('POST', '/api/domain-tls/domains'));
    },
    'handover: no ledger, no call to DirectAdmin' => static function () use ($store): void {
        $da      = FakeDa::account();
        $ledger  = new SkipLedger(tempDir() . '/da-skipped.json');
        $domains = new Domains($da->api(), '/home/u1');
        same([], (new Handover($domains, new Sites($da->api(), $domains, $ledger), $ledger))->run($store()));
        same([], $da->calls);
    },
    'skip ledger: two processes recording at once lose nothing' => static function (): void {
        $file = tempDir() . '/da-skipped.json';
        together(6, '$l = new SslPlugin\DirectAdmin\SkipLedger(' . var_export($file, true) . '); for ($i = 0; $i < 10; $i++) { $l->record("s" . $argv[1] . "-" . $i . ".tld", "f"); }');
        same(60, count((new SkipLedger($file))->all()));
    },
    'skip ledger: forget works on the file as it is now, not on an old read' => static function (): void {
        $file = tempDir() . '/da-skipped.json';
        $old  = new SkipLedger($file);
        $old->all();
        (new SkipLedger($file))->record('a.tld', 'f1');
        $old->forget('b.tld');
        same(['a.tld' => 'f1'], (new SkipLedger($file))->all());
    },
    'proof files: only .txt names of a validation file, short content' => static function (): void {
        foreach (['ABC123.txt', 'fileauth.txt', '0a-b_c.txt'] as $ok) {
            check(ProofFiles::validName($ok), $ok);
        }
        foreach (['x.php', 'x.txt.php', '.htaccess', 'a/b.txt', '-a.txt', 'x.TXT', 'x.phtml', '', str_repeat('a', 120) . '.txt'] as $bad) {
            check(!ProofFiles::validName($bad), $bad);
        }
        $files = new ProofFiles(tempDir());
        throws(ProofException::class, static fn () => $files->place('/tmp', 'x.php', 'a'));
        throws(ProofException::class, static fn () => $files->place('/tmp', 'x.txt', str_repeat('a', ProofFiles::MAX_CONTENT + 1)));
        throws(ProofException::class, static fn () => $files->place('/tmp', 'x.txt', "<?php\x00"));
    },
    'proof files: a validation file is written in the website folder' => static function (): void {
        $home = tempDir();
        mkdir($home . '/public_html', 0755);
        $path = (new ProofFiles($home))->place($home . '/public_html', 'ABC.txt', "line1\r\nline2\tx");
        same("line1\r\nline2\tx", file_get_contents($path));
    },
    'proof records: names of websites and mail policies are never touched' => static function (): void {
        $da    = FakeDa::account();
        $da->routes += [
            'GET /CMD_API_DNS_CONTROL*'  => [200, ['records' => []]],
            'POST /CMD_API_DNS_CONTROL'  => [200, ['success' => 'ok']],
        ];
        $api   = $da->api();
        $zones = new ProofZones($api, new Domains($api, '/home/u1'));
        foreach ([
            ['example.tld', 'example.tld', 'CNAME', 'dcv.ca.tld'],
            ['example.tld', 'www.example.tld', 'CNAME', 'dcv.ca.tld'],
            ['example.tld', 'example.tld', 'TXT', 'v=spf1 -all'],
            ['example.tld', '_dmarc.example.tld', 'TXT', 'V=DMARC1; p=none'],
        ] as [$zone, $host, $type, $value]) {
            throws(ProofException::class, static fn () => $zones->place($zone, $host, $type, $value), $type . ' ' . $host . ' ' . $value);
        }
        same(0, $da->count('POST', '/CMD_API_DNS_CONTROL'), 'nothing written');
        $zones->place('example.tld', '_abc.example.tld', 'CNAME', 'dcv.ca.tld');
        $zones->place('example.tld', 'example.tld', 'TXT', 'token-123');
        $zones->place('example.tld', '_acme-challenge.example.tld', 'TXT', 'abc');
        same(3, $da->count('POST', '/CMD_API_DNS_CONTROL'), 'validation records written');
    },
    'job runner: a job past its deadline is stopped with everything it started' => static function (): void {
        if (posix_geteuid() !== 0) {
            throw new SkipTest('needs root (runuser)');
        }
        $marker = tempDir() . '/child-alive';
        chmod(dirname($marker), 0777);
        $start  = microtime(true);
        $result = JobRunner::run('nobody', ['/bin/sh', '-c', '(sleep 3; touch ' . escapeshellarg($marker) . ') & sleep 30'], ['PATH' => '/usr/bin:/bin'], microtime(true) + 1);
        same('timeout', $result['status']);
        check(microtime(true) - $start < 5, 'stopped at the deadline');
        sleep(3);
        check(!file_exists($marker), 'the job\'s own children were stopped too');
    },
    'job runner: output, exit code, stdin and the size limit' => static function (): void {
        if (posix_geteuid() !== 0) {
            throw new SkipTest('needs root (runuser)');
        }
        $ok = JobRunner::run('nobody', ['/bin/sh', '-c', 'cat; echo err >&2; exit 3'], ['PATH' => '/usr/bin:/bin'], microtime(true) + 10, 'hello');
        same(['done', 'hello', "err\n", 3], [$ok['status'], $ok['out'], $ok['err'], $ok['code']]);
        $who = JobRunner::run('nobody', ['/usr/bin/id', '-un'], ['PATH' => '/usr/bin:/bin'], microtime(true) + 10);
        same("nobody\n", $who['out'], 'runs as the user');
        $big = JobRunner::run('nobody', ['/bin/sh', '-c', 'head -c 600000 /dev/zero; sleep 20'], ['PATH' => '/usr/bin:/bin'], microtime(true) + 15);
        same('too_big', $big['status']);
    },
    'job runner: a job that got input and hangs is stopped with all it started; the move from 2.0 runs this way' => static function (): void {
        if (posix_geteuid() !== 0) {
            throw new SkipTest('needs root (runuser)');
        }
        $marker = tempDir() . '/still-running';
        chmod(dirname($marker), 0777);
        $result = JobRunner::run('nobody', ['/bin/sh', '-c', 'cat >/dev/null; sleep 2; touch ' . escapeshellarg($marker)], ['PATH' => '/usr/bin:/bin'], microtime(true) + 1, '{"tokens":{}}');
        same('timeout', $result['status']);
        sleep(2);
        check(!file_exists($marker), 'the job did not go on after its deadline');
        // the move once started the user's PHP itself and stopped only runuser
        $source = (string)file_get_contents((string)(new ReflectionClass(\SslPlugin\DirectAdmin\OldPlugin::class))->getFileName());
        check(str_contains($source, 'JobRunner::run(') && !str_contains($source, 'proc_open'), 'OldPlugin uses JobRunner');
    },
];
