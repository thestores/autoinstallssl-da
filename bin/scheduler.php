<?php

declare(strict_types=1);

/**
 * The server's scheduler, root only (see SslPlugin\DirectAdmin\Scheduler for what it does):
 *
 *   scheduler.php              the cron run every five minutes (waits a random moment first)
 *   scheduler.php --now        no waiting ("Run now" on the administrator's page)
 *   scheduler.php --sites      the jobs also check that the websites of their certificates still exist (daily)
 *   scheduler.php --queue      works through what DirectAdmin's events queued (bin/event.php does this itself)
 *
 * Kept for the hooks of earlier versions: --only=USER [--sites] [--look=SLOT] [--delay=N] and --gone=USER queue
 * the event and work through the queue.
 */

use SslPlugin\DirectAdmin\Hostname;
use SslPlugin\DirectAdmin\Plugin;
use SslPlugin\DirectAdmin\Queue;
use SslPlugin\DirectAdmin\Scheduler;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();
@mkdir(Plugin::DATA, 0755, true);

$now   = in_array('--now', $argv, true);
$sites = in_array('--sites', $argv, true);
$only  = '';
$gone  = '';
$look  = [];
$delay = 0;
foreach ($argv as $argument) {
    $only  = str_starts_with($argument, '--only=') ? substr($argument, 7) : $only;
    $gone  = str_starts_with($argument, '--gone=') ? substr($argument, 7) : $gone;
    $delay = str_starts_with($argument, '--delay=') ? max(0, min(300, (int)substr($argument, 8))) : $delay;
    if (str_starts_with($argument, '--look=') && Queue::validSlot(substr($argument, 7))) {
        $look[] = substr($argument, 7);
    }
}

$scheduler = new Scheduler();
if ($only !== '' || $gone !== '') {
    $scheduler->queue()->add($gone !== '' ? $gone : $only, ['sites' => $sites, 'look' => $look, 'gone' => $gone !== ''], $delay);
    $scheduler->drain();
    exit(0);
}
if (in_array('--queue', $argv, true)) {
    $scheduler->drain();
    exit(0);
}

// the server certificate's setting and validation folder (Hostname): host name changed, account removed, folder reset
Hostname::refresh();
$scheduler->cronRun($sites, $now ? 0 : random_int(0, 30));
exit(0);
