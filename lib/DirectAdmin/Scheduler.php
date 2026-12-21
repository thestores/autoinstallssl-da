<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Worker\Index;

/**
 * Root's side of the background work (bin/scheduler.php, bin/event.php). Root does no certificate work and reads
 * nothing inside a home directory (it only looks whether the plugin's folder exists there): for each user it asks
 * DirectAdmin for that user's login key (`directadmin api-url`) and runs bin/job.php as the user with the key in its
 * environment (JobRunner); the key is never written anywhere. What the jobs report goes to data/index.json (the
 * administrator's overview) and data/resellers/<reseller>.json.
 *
 * Two ways in, one at a time per server (data/scheduler.lock):
 *   cronRun()  every user with certificates of the plugin (cron every five minutes, "Run now" on the administrator's
 *              page); a user with a due queue entry gets what it asks for in the same run
 *   drain()    the queue (Queue) only: DirectAdmin's events and the move page. One process works through it
 *              (data/queue-drain.lock); others only add their event and leave
 */
final class Scheduler
{
    /** a job's own limit, seconds */
    public const TIMEOUT = 300;
    /**
     * A cron run starts no new job after this many seconds and stops a job still running at the end, so the next run
     * is not shut out by the lock (a normal run first waits up to 30 seconds: wait + run stay below 300; 255 still
     * lets the first job finish a 250-second order call). Users take turns: whoever started longest ago goes first, so
     * jobs that hang (a customer can make their own job wait) delay nobody else by more than one run.
     */
    public const CYCLE = 255;
    /** a drain ends after this long even if events keep coming; the next event or cron run carries on */
    public const DRAIN_MAX = 3600;

    private readonly Queue $queue;
    private readonly \Closure $job;
    private readonly \Closure $log;
    private readonly \Closure $account;

    /**
     * @param ?\Closure(string,array{dir:string,uid:int},string,string[],float):array{status:string,out:string,err:string,code:int} $job
     *        tests: user, account, user.conf, job arguments, deadline -> JobRunner's answer
     * @param ?\Closure(string,string):void $log tests: line, run or error
     * @param ?\Closure(string):(array{dir:string,uid:int}|null) $account tests: the system account of a user
     */
    public function __construct(
        private readonly string $data = Plugin::DATA,
        private readonly string $users = Plugin::USERS,
        ?\Closure $job = null,
        ?\Closure $log = null,
        ?\Closure $account = null,
    ) {
        $this->queue   = new Queue($data . '/queue.json');
        $this->job     = $job ?? $this->runJob(...);
        $this->log     = $log ?? static function (string $line, string $kind = 'run'): void {
            Plugin::log($line, $kind);
        };
        $this->account = $account ?? static function (string $user): ?array {
            $account = posix_getpwnam($user);

            return $account === false ? null : ['dir' => (string)$account['dir'], 'uid' => (int)$account['uid']];
        };
    }

    public function queue(): Queue
    {
        return $this->queue;
    }

    /** Every user with certificates of the plugin; false when another run holds the lock. */
    public function cronRun(bool $sites, int $wait = 0): bool
    {
        $lock = $this->lock(false);
        if ($lock === null) {
            return false;
        }
        try {
            if ($wait > 0) {
                sleep($wait);
            }
            $accounts = $this->index();
            $turns    = $this->turns();
            $this->dropGone($accounts, time());
            $files = glob($this->users . '/*/user.conf') ?: [];
            usort($files, static fn (string $a, string $b): int => [(int)($turns[basename(dirname($a))] ?? 0), $a] <=> [(int)($turns[basename(dirname($b))] ?? 0), $b]);
            $cycleEnd = microtime(true) + self::CYCLE;
            $seen     = [];
            $cutShort = 0;
            foreach ($files as $file) {
                $user    = basename(dirname($file));
                $account = $this->accountOf($user);
                if ($account === null) {
                    continue;
                }
                $seen[$user] = true;
                if (microtime(true) >= $cycleEnd) {
                    $cutShort++; // first in line next run; a queued entry stays for the queue
                    continue;
                }
                $queued = $this->queue->take($user, time()) ?? ['sites' => false, 'look' => []];
                $this->runUser($user, $account, $sites || $queued['sites'], $queued['look'], $cycleEnd, $accounts, $turns);
            }
            $accounts = array_intersect_key($accounts, $seen);
            $turns    = array_intersect_key($turns, $seen);
            if ($cutShort > 0) {
                ($this->log)('scheduler: ' . $cutShort . ' user(s) left for the next run (this one reached ' . self::CYCLE . ' s)', 'run');
            }
            $this->save($accounts, $turns);
        } finally {
            $this->unlock($lock);
        }

        return true;
    }

    /**
     * Works through the queue while anything is in it (waiting for entries that are not due yet). Returns at once
     * when another process drains already: that one sees the new entry.
     */
    public function drain(int $maxSeconds = self::DRAIN_MAX): void
    {
        $handle = @fopen($this->data . '/queue-drain.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return;
        }
        @chmod($this->data . '/queue-drain.lock', 0600);
        $until = time() + $maxSeconds;
        $empty = false;
        try {
            while (time() < $until) {
                $next = $this->queue->next();
                if ($next === null) {
                    $empty = true;
                    break;
                }
                if ($next > time()) {
                    sleep(min(5, $next - time()));
                    continue;
                }
                $lock = $this->lock(true); // waits while a cron run works
                if ($lock === null) {
                    break;
                }
                try {
                    $this->work($this->queue->due(time()));
                } finally {
                    $this->unlock($lock);
                }
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
        // an event added while this drain was ending found the drain lock taken: it is picked up here (or by the
        // next cron run, which takes due entries too)
        if ($empty && $until - time() > 0 && !$this->queue->isEmpty()) {
            $this->drain($until - time());
        }
    }

    /** @param string[] $users due users; runs under the scheduler lock */
    private function work(array $users): void
    {
        $accounts = $this->index();
        $turns    = $this->turns();
        $this->dropGone($accounts, time());
        foreach ($users as $user) {
            $account = $this->accountOf($user);
            $entry   = $account === null ? null : $this->queue->take($user, time());
            if ($entry === null || $account === null) {
                continue; // a removed user: dropGone did it
            }
            $this->runUser($user, $account, $entry['sites'], $entry['look'], null, $accounts, $turns);
        }
        $this->save($accounts, $turns);
    }

    /**
     * Due entries of users DirectAdmin no longer has: out of the overview (user_destroy_post, or any event that
     * arrived for a user removed since).
     *
     * @param array<string,mixed> $accounts changed in place
     */
    private function dropGone(array &$accounts, int $now): void
    {
        foreach ($this->queue->due($now) as $user) {
            if (is_file($this->users . '/' . $user . '/user.conf') && $this->accountOf($user) !== null) {
                continue;
            }
            $entry = $this->queue->take($user, $now);
            if ($entry !== null && isset($accounts[$user])) {
                unset($accounts[$user]);
                ($this->log)('user ' . $user . ' was removed: taken out of the overview', 'run');
            }
        }
    }

    /**
     * One user's job and what it reports.
     *
     * @param array{dir:string,uid:int} $account
     * @param string[] $look
     * @param array<string,mixed> $accounts changed in place
     * @param array<string,int> $turns changed in place
     */
    private function runUser(string $user, array $account, bool $sites, array $look, ?float $cycleEnd, array &$accounts, array &$turns): void
    {
        // nothing of this plugin in the home folder: nothing to do (is_dir only looks, it opens nothing)
        if (!is_dir($account['dir'] . '/.sslplugin')) {
            return;
        }
        $conf = (string)@file_get_contents($this->users . '/' . $user . '/user.conf');
        if (preg_match('/^suspended=yes$/m', $conf) === 1) {
            return; // a suspended user is left as it is (user_activate_post queues a run)
        }
        $args = array_merge(['job:run'], $sites ? ['--sites'] : []);
        foreach (array_slice(array_values(array_unique($look)), 0, 20) as $slot) {
            if (Queue::validSlot($slot)) {
                $args[] = '--look=' . $slot;
            }
        }
        $started  = time();
        $deadline = microtime(true) + self::TIMEOUT;
        $atCycle  = $cycleEnd !== null && $cycleEnd < $deadline;
        $result   = ($this->job)($user, $account, $conf, $args, $atCycle ? $cycleEnd : $deadline);
        $turns[$user] = $started;

        if ($result['status'] === 'not_started') {
            ($this->log)('user ' . $user . ': ' . ($result['err'] !== '' ? $result['err'] : 'the job could not be started') . ', skipped', 'error');

            return;
        }
        if ($result['status'] === 'timeout') {
            if ($atCycle && time() < $started + self::TIMEOUT) {
                // stopped by the end of the run, not by its own limit; it had its turn, the users not reached go first
                ($this->log)('user ' . $user . ': stopped at the end of this run, runs again in a later one', 'run');
            } else {
                ($this->log)('user ' . $user . ': the job took too long and was stopped', 'error');
            }
            if ($sites || $look !== []) {
                $this->queue->add($user, ['sites' => $sites, 'look' => $look], 60); // what DirectAdmin asked for is not lost
            }

            return;
        }
        $report = $result['status'] === 'done' ? json_decode($result['out'], true) : null;
        if (!is_array($report)) {
            $why = $result['status'] === 'too_big' ? 'the report was too large' : 'no usable report';
            ($this->log)('user ' . $user . ': ' . $why . (trim($result['err']) !== '' ? ': ' . substr(trim($result['err']), 0, 300) : ''), 'error');

            return;
        }
        $rows = Index::clean($report);
        if ($rows === []) {
            unset($accounts[$user]);
        } else {
            $accounts[$user] = $rows;
        }
        if (!empty($report['ran'])) {
            ($this->log)('user ' . $user . ': ' . count($rows) . ' certificate(s) checked', 'run');
        }
        foreach (array_slice((array)($report['handed_back'] ?? []), 0, 50) as $slot) {
            if (is_string($slot) && Queue::validSlot($slot)) {
                ($this->log)('user ' . $user . ': ' . $slot . " handed back to DirectAdmin's own certificates (no certificate of the plugin needs it any more)", 'run');
            }
        }
        if (!empty($report['sites_deferred'])) {
            // DirectAdmin did not list every website this time: the look whether they still exist waits
            $this->queue->add($user, ['sites' => true], 600);
        }
    }

    /**
     * The real job: the user's login key from DirectAdmin, then bin/job.php as the user.
     *
     * @param array{dir:string,uid:int} $account
     * @param string[] $args
     * @return array{status:string,out:string,err:string,code:int}
     */
    private function runJob(string $user, array $account, string $conf, array $args, float $deadline): array
    {
        // alert mails come from the user's hosting provider (the reseller or admin who created the account): the job
        // runs as the user, whose own address on this server (user@hostname) is often not a real mailbox
        $from    = '';
        $creator = preg_match('/^creator=(.+)$/m', $conf, $m) === 1 ? trim($m[1]) : '';
        if ($creator !== '' && Api::validUser($creator)
            && preg_match('/^email=(.+)$/m', (string)@file_get_contents($this->users . '/' . $creator . '/user.conf'), $m) === 1) {
            $from = trim(explode(',', $m[1])[0]);
            $from = filter_var($from, FILTER_VALIDATE_EMAIL) !== false ? $from : '';
        }
        // alert mails in the user's own DirectAdmin language (English where the plugin has no translation)
        $language = preg_match('/^language=([A-Za-z_-]{2,10})$/m', $conf, $m) === 1 ? $m[1] : 'en';

        $url = trim((string)shell_exec(escapeshellarg(Plugin::DA) . ' api-url --user=' . escapeshellarg($user) . ' 2>/dev/null | tail -n 1'));
        if (!str_starts_with($url, 'http')) {
            return ['status' => 'not_started', 'out' => '', 'err' => 'DirectAdmin gave no login key', 'code' => -1];
        }

        return JobRunner::run($user, array_merge([Plugin::PHP, '-n', Plugin::DIR . '/bin/job.php'], $args), [
            'PATH'                => '/usr/local/bin:/usr/bin:/bin',
            'HOME'                => $account['dir'],
            'USER'                => $user,
            'LOGNAME'             => $user,
            'LANG'                => 'C',
            'SSLPLUGIN_DA_API'    => $url,
            'SSLPLUGIN_MAIL_FROM' => $from,
            'SSLPLUGIN_LANGUAGE'  => $language,
        ], $deadline);
    }

    /** @return array{dir:string,uid:int}|null */
    private function accountOf(string $user): ?array
    {
        if (!Api::validUser($user)) {
            return null;
        }
        $account = ($this->account)($user);

        return $account === null || $account['uid'] === 0 || !is_dir($account['dir']) ? null : $account;
    }

    /** @return resource|null */
    private function lock(bool $wait)
    {
        @mkdir($this->data, 0755, true);
        $handle = @fopen($this->data . '/scheduler.lock', 'c');
        @chmod($this->data . '/scheduler.lock', 0600);
        if ($handle === false || !flock($handle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            return null;
        }

        return $handle;
    }

    /** @param resource $handle */
    private function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** @return array<string,mixed> */
    private function index(): array
    {
        $known = (new JsonFile($this->data . '/index.json'))->read();

        return is_array($known['accounts'] ?? null) ? $known['accounts'] : [];
    }

    /** @return array<string,int> */
    private function turns(): array
    {
        return array_map('intval', (new JsonFile($this->data . '/turns.json'))->read());
    }

    /**
     * @param array<string,mixed> $accounts
     * @param array<string,int> $turns
     */
    private function save(array $accounts, array $turns): void
    {
        (new JsonFile($this->data . '/turns.json'))->write($turns);
        ksort($accounts);
        Index::write($accounts, $this->data . '/index.json');
        @chmod($this->data . '/index.json', 0600);
        $this->resellerFiles($accounts);
    }

    /**
     * A reseller sees the certificates of its own account and of the accounts it created (reseller/index.html, which
     * runs as the reseller and can read nothing of root's). One file per reseller in data/resellers/, the same format
     * as data/index.json, owned by that reseller and readable by it alone. Files of resellers with nothing left go.
     *
     * @param array<string,mixed> $accounts
     */
    private function resellerFiles(array $accounts): void
    {
        $reseller = fn (string $user): bool => Api::validUser($user)
            && preg_match('/^usertype=reseller$/m', (string)@file_get_contents($this->users . '/' . $user . '/user.conf')) === 1;
        $by = [];
        foreach ($accounts as $account => $rows) {
            $account = (string)$account;
            if (!Api::validUser($account)) {
                continue;
            }
            if ($reseller($account)) {
                $by[$account][$account] = $rows;
            }
            $creator = preg_match('/^creator=(.+)$/m', (string)@file_get_contents($this->users . '/' . $account . '/user.conf'), $m) === 1 ? trim($m[1]) : '';
            if ($creator !== $account && $reseller($creator)) {
                $by[$creator][$account] = $rows;
            }
        }
        $folder = $this->data . '/resellers';
        @mkdir($folder, 0711, true);
        if (posix_geteuid() === 0) {
            @chown($folder, 0);
        }
        @chmod($folder, 0711);
        foreach ($by as $name => $rows) {
            $owner = ($this->account)((string)$name);
            if ($owner === null || $owner['uid'] === 0) {
                unset($by[$name]);
                continue;
            }
            ksort($rows);
            $file = $folder . '/' . $name . '.json';
            $temp = $file . '.new';
            @unlink($temp);
            if (!Index::write($rows, $temp)) {
                continue;
            }
            // owned by the reseller before it gets its place: never a moment where another user could read it
            if (posix_geteuid() === 0) {
                @chown($temp, $owner['uid']);
            }
            @chmod($temp, 0600);
            @rename($temp, $file);
        }
        foreach (glob($folder . '/*.json') ?: [] as $file) {
            if (!isset($by[basename($file, '.json')])) {
                @unlink($file);
            }
        }
    }
}
