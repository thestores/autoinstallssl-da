<?php

declare(strict_types=1);

ini_set('serialize_precision', '-1');

/**
 * The background run for ONE DirectAdmin user, started by bin/scheduler.php as that user (never as root).
 * It follows the user's orders (validation, issue, install, renewal, replacement) exactly as the pages do,
 * through DirectAdmin's API with the login key the scheduler passed in SSLPLUGIN_DA_API.
 *
 *   job.php job:run [--sites] [--look=SLOT]   prints the report the scheduler keeps for the administrator's page
 *   job.php adopt                             orders of the earlier plugin (OldPlugin): {tokens: {order: token}, zones: [..]}
 *                                             on stdin, each token added like one the customer pastes when all the
 *                                             order's names are in the account's zones; prints {order: {ok, message}}
 *   job.php version
 */

use SslPlugin\Alert\Alerts;
use SslPlugin\Alert\SendmailMailer;
use SslPlugin\Config;
use SslPlugin\Support\ActivityLog;
use SslPlugin\DirectAdmin\AcmeSubscription;
use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Panel;
use SslPlugin\DirectAdmin\Plugin;
use SslPlugin\DirectAdmin\Queue;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Reissuer;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;
use SslPlugin\Version;
use SslPlugin\Worker\AccountJob;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
// alert e-mails and saved messages in the user's DirectAdmin language, as on the page (before boot(), which sets
// texts in it)
\SslPlugin\I18n\Lang::use((string)getenv('SSLPLUGIN_LANGUAGE'));
Plugin::boot();

$command = $argv[1] ?? 'help';
if ($command === 'version') {
    echo Plugin::version(), ' (core ', Version::current(), ', PHP ', PHP_VERSION, ")\n";
    exit(0);
}
if ($command !== 'job:run' && $command !== 'adopt') {
    fwrite(STDERR, "Commands: version, job:run [--sites] [--look=SLOT], adopt\n");
    exit(2);
}
if (posix_geteuid() === 0) {
    fwrite(STDERR, "The job never runs as root.\n");
    exit(2);
}

if ($command === 'adopt') {
    try {
        $user   = posix_getpwuid(posix_geteuid());
        $config = Config::load(Plugin::CONFIG);
        $files  = new AccountStore((string)($user['dir'] ?? ''), ServerId::current());
        $client = new Client(new CurlTransport(), $config->environment(), (new ActivityLog($files->directory()))->gateway(...), Plugin::broker());
        $redeem = new Redeemer($client, $config->environment(), $files);
        $input  = json_decode((string)stream_get_contents(STDIN, 65536), true);
        $tokens = is_array($input['tokens'] ?? null) ? $input['tokens'] : [];
        $zones  = array_values(array_filter(array_map('strval', is_array($input['zones'] ?? null) ? $input['zones'] : [])));
        $answer = [];
        foreach (array_slice($tokens, 0, 200, true) as $order => $token) {
            try {
                $done  = $redeem->redeem((string)$token);
                $names = $done['record']->names;
                if ($names === [] && $done['record']->stage === \SslPlugin\Order\Snapshot::STAGE_ISSUED) {
                    try {
                        $names = \SslPlugin\DirectAdmin\OldPlugin::certNames($client->files(\SslPlugin\Gateway\Token::parse((string)$token)));
                    } catch (Throwable $e) {
                        $names = [];
                    }
                }
                if (!\SslPlugin\DirectAdmin\OldPlugin::namesWithin($names, $zones)) {
                    // the order number came from a file in the customer's home: it may be someone else's order
                    if ($done['added']) {
                        $id = $done['record']->id;
                        $files->update(static fn (StoreData $data) => $data->remove($id));
                    }
                    $answer[$order] = ['ok' => false, 'message' => $names === []
                        ? 'Not moved: the order has no domain names yet, so it cannot be matched to this customer. The customer can add the token on the AutoInstall SSL page.'
                        : 'Not moved: the order is for ' . implode(', ', array_slice($names, 0, 3)) . ', which is not a domain of this customer.'];
                    continue;
                }
                $names          = implode(', ', array_slice($done['record']->names, 0, 3));
                $answer[$order] = ['ok' => true, 'message' => ($done['added'] ? 'Added to the customer\'s list' : 'Already on the customer\'s list') . ($names !== '' ? ' (' . $names . ')' : '') . '.'];
            } catch (Throwable $e) {
                $answer[$order] = ['ok' => false, 'message' => $e->getMessage()];
            }
        }
        echo json_encode($answer, JSON_UNESCAPED_SLASHES), "\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        exit(1);
    }
}

try {
    $user   = posix_getpwuid(posix_geteuid());
    $home   = (string)($user['dir'] ?? '');
    $api    = Api::fromUrl((string)getenv('SSLPLUGIN_DA_API'));
    if ($api->user !== (string)($user['name'] ?? '')) {
        throw new RuntimeException('The login key belongs to another user.');
    }
    $config = Config::load(Plugin::CONFIG);
    $files  = new AccountStore($home, ServerId::current());
    // every Gateway call goes into the account's activity list (?page=activity), like on the pages
    $activity = new ActivityLog($files->directory());
    $client = new Client(new CurlTransport(), $config->environment(), $activity->gateway(...), Plugin::broker());
    $panel  = new Panel($api, $home, $files->directory());
    $keys   = $panel->keys();
    $domains = $panel->domains();
    $job    = new AccountJob(
        $files,
        $client,
        new Enroller($client, $files, $keys),
        new Prover($client, $files, $domains, $panel->proofFiles(), $panel->proofZones(), null, $config),
        new Installer($client, $files, $keys, $domains, $panel->sites()),
        $keys,
        new Reissuer($client, $files, $keys),
        new Alerts($files, new SendmailMailer($config->brandName(), '/usr/sbin/sendmail', (string)getenv('SSLPLUGIN_MAIL_FROM')), static fn (): string => $domains->contactEmail(), $config),
        $domains,
        log: $activity, // a certificate the job could not handle is named in the activity list
    );
    // a certificate was saved on this slot (DirectAdmin's hook): the certificates of the plugin installed there are
    // compared with what the slot serves in this run, not only at the daily look
    foreach ($argv as $argument) {
        $slot = str_starts_with($argument, '--look=') ? strtolower(substr($argument, 7)) : '';
        if ($slot !== '' && Queue::validSlot($slot)) {
            $files->update(static function (StoreData $data) use ($slot): void {
                foreach ($data->all() as $record) {
                    if ($record->unseenSince === 0 && in_array($slot, array_map('strval', (array)($record->installed['sites'] ?? [])), true)) {
                        $record->unseenSince = time();
                        $data->put($record);
                    }
                }
            });
        }
    }
    // the look whether the websites still exist trusts DirectAdmin's list of them: when DirectAdmin did not list every
    // subdomain or pointer this time, a website it left out would read as removed, so the look waits for a later run
    $sites = in_array('--sites', $argv, true);
    $whole = static function () use ($domains): bool {
        try {
            return $domains->complete();
        } catch (Throwable $e) {
            return false;
        }
    };
    $deferred = $sites && !$whole();
    $report   = $job->run($sites && !$deferred);
    if ($deferred) {
        $report['sites_deferred'] = true;
        fwrite(STDERR, "sites: DirectAdmin did not list every website, the look waits for a later run\n");
    }
    // DirectAdmin only: slots no certificate of the plugin needs any more go back to DirectAdmin's own
    // certificates (see Handover). Also when the user has no certificate left, which the core's run skips.
    $data = $files->read();
    if (!$files->isFromAnotherServer($data)) {
        try {
            $report['handed_back'] = $panel->handover()->run($data, $files->read(...));
        } catch (Throwable $e) {
            fwrite(STDERR, 'handover: ' . $e->getMessage() . "\n"); // tried again on the next run
        }
    }
    // the account's own ACME subscription: new domains and changed keys reach DirectAdmin's ACME settings, which
    // issues and renews by itself (AcmeSubscription)
    if (!$files->isFromAnotherServer($data)) {
        try {
            $acme = $panel->acme();
            $acme->leftovers();
            if ($acme->connected()) {
                // DirectAdmin's ACME settings are compared with the subscription when something changed (domains,
                // orders of the plugin, keys) and otherwise hourly; what each domain has is read at most hourly
                $acme->applyDue($data);
                foreach ($acme->rows($data, AcmeSubscription::JOB_EVERY) as $row) {
                    if ($row['on'] && !$row['taken']) {
                        $report['certificates'][] = ['name' => $row['website'], 'names' => count($row['issued_names']), 'stage' => $row['not_after'] > 0 ? 'issued' : 'pending', 'installed' => $row['not_after'] > 0, 'not_after' => $row['not_after'], 'order_ends' => 0, 'sites' => [$row['website']], 'problem' => $row['problem'] !== '' ? 'ACME: ' . $row['problem'] : '', 'checked_at' => time()];
                    }
                }
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'acme: ' . $e->getMessage() . "\n"); // tried again on the next run
        }
    }
    echo json_encode($report, JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
