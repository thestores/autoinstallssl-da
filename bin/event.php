<?php

declare(strict_types=1);

/**
 * A DirectAdmin event for one user (hooks/*.sh, run as root in the background) or a run the administrator's move
 * page asks for. The event goes into the queue (SslPlugin\DirectAdmin\Queue); then this process works through the
 * queue, unless another process does already, which then picks the event up. However many events DirectAdmin
 * reports at once, each user gets one run and at most one process waits.
 *
 *   event.php sites USER         a domain, subdomain or pointer changed: the websites are looked at (after 10 s)
 *   event.php cert  USER SLOT    a certificate was saved on SLOT: compared with the plugin's (after 60 s)
 *   event.php gone  USER         the user was removed: out of the overview
 *   event.php run   USER         a plain run for the user (orders moved from the earlier plugin)
 */

use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Plugin;
use SslPlugin\DirectAdmin\Scheduler;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();

$kind = (string)($argv[1] ?? '');
$user = (string)($argv[2] ?? '');
$slot = strtolower((string)($argv[3] ?? ''));
if (!Api::validUser($user)) {
    exit(1);
}
$event = match ($kind) {
    'sites' => [['sites' => true], 10],
    'cert'  => [['look' => [$slot]], 60],
    'gone'  => [['gone' => true], 0],
    'run'   => [[], 0],
    default => null,
};
if ($event === null) {
    exit(2);
}
@mkdir(Plugin::DATA, 0755, true);
$scheduler = new Scheduler();
$scheduler->queue()->add($user, $event[0], $event[1]);
$scheduler->drain();
exit(0);
