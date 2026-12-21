<?php

declare(strict_types=1);

use SslPlugin\DirectAdmin\Queue;
use SslPlugin\DirectAdmin\Scheduler;

/**
 * A server with users u1 (certificates), u2 (suspended), u3 (no certificates of the plugin), r1 (a reseller that
 * created u1). The job is a closure: it records what it was asked and answers like bin/job.php.
 *
 * @return array{0:Scheduler,1:ArrayObject,2:string,3:ArrayObject}
 */
$server = static function (?Closure $answer = null): array {
    $root  = tempDir();
    $data  = $root . '/data';
    $users = $root . '/users';
    mkdir($data);
    $confs = [
        'u1' => "usertype=user\ncreator=r1\n",
        'u2' => "usertype=user\nsuspended=yes\n",
        'u3' => "usertype=user\n",
        'r1' => "usertype=reseller\ncreator=admin\n",
    ];
    foreach ($confs as $user => $conf) {
        mkdir($users . '/' . $user, 0755, true);
        file_put_contents($users . '/' . $user . '/user.conf', $conf);
        mkdir($root . '/home/' . $user, 0755, true);
    }
    mkdir($root . '/home/u1/.sslplugin');
    mkdir($root . '/home/u2/.sslplugin');
    $calls = new ArrayObject();
    $logs  = new ArrayObject();
    $job   = static function (string $user, array $account, string $conf, array $args, float $deadline) use ($calls, $answer): array {
        $calls[] = [$user, $args];

        return $answer !== null ? $answer($user, $args) : ['status' => 'done', 'code' => 0, 'err' => '', 'out' => (string)json_encode([
            'ran'          => true,
            'certificates' => [['name' => 'example.tld', 'names' => 2, 'stage' => 'issued', 'installed' => true, 'sites' => ['example.tld']]],
        ])];
    };
    $scheduler = new Scheduler(
        $data,
        $users,
        $job,
        static function (string $line, string $kind = 'run') use ($logs): void {
            $logs[] = $kind . ': ' . $line;
        },
        static fn (string $user): ?array => is_dir($root . '/home/' . $user) ? ['dir' => $root . '/home/' . $user, 'uid' => 5000 + crc32($user) % 1000] : null,
    );

    return [$scheduler, $calls, $data, $logs];
};

$index = static fn (string $data): array => (array)(json_decode((string)file_get_contents($data . '/index.json'), true)['accounts'] ?? []);

return [
    'scheduler: the cron run runs users with certificates, not suspended ones, and keeps the overview' => static function () use ($server, $index): void {
        [$scheduler, $calls, $data] = $server();
        check($scheduler->cronRun(false), 'ran');
        same([['u1', ['job:run']]], $calls->getArrayCopy());
        same(['u1'], array_keys($index($data)));
        same(['u1'], array_keys(json_decode((string)file_get_contents($data . '/turns.json'), true)), 'whose turn it was');
        check(is_file($data . '/resellers/r1.json'), 'the reseller sees the accounts it created');
        same(['u1'], array_keys((array)json_decode((string)file_get_contents($data . '/resellers/r1.json'), true)['accounts']));
    },
    'scheduler: a second cron run while one holds the lock does nothing' => static function () use ($server): void {
        [$scheduler, $calls, $data] = $server();
        $lock = fopen($data . '/scheduler.lock', 'c');
        flock($lock, LOCK_EX);
        check(!$scheduler->cronRun(false), 'refused');
        same(0, count($calls));
    },
    'scheduler: a burst of events gives one run with everything asked for' => static function () use ($server): void {
        [$scheduler, $calls] = $server();
        $now = time();
        $scheduler->queue()->add('u1', ['sites' => true], 0, $now - 100);
        foreach (['a.tld', 'b.tld', 'a.tld'] as $slot) {
            $scheduler->queue()->add('u1', ['look' => [$slot]], 0, $now - 50);
        }
        $scheduler->drain(30);
        same([['u1', ['job:run', '--sites', '--look=a.tld', '--look=b.tld']]], $calls->getArrayCopy());
        check($scheduler->queue()->isEmpty(), 'queue done');
    },
    'scheduler: the cron run takes what is due for a user, and leaves what is not' => static function () use ($server): void {
        [$scheduler, $calls] = $server();
        $scheduler->queue()->add('u1', ['look' => ['a.tld']], 0, time() - 10);
        $scheduler->cronRun(false);
        same([['u1', ['job:run', '--look=a.tld']]], $calls->getArrayCopy());
        $scheduler->queue()->add('u1', ['sites' => true], 120);
        $scheduler->cronRun(false);
        same(['u1', ['job:run']], $calls[1], 'not due yet: a plain run');
        check(!$scheduler->queue()->isEmpty(), 'still queued');
    },
    'scheduler: a removed user leaves the overview without a job' => static function () use ($server, $index): void {
        [$scheduler, $calls, $data, $logs] = $server();
        $scheduler->cronRun(false);
        same(['u1'], array_keys($index($data)));
        exec('rm -rf ' . escapeshellarg(dirname($data) . '/users/u1') . ' ' . escapeshellarg(dirname($data) . '/home/u1'));
        $scheduler->queue()->add('u1', ['gone' => true], 0, time() - 1);
        $scheduler->drain(30);
        same(1, count($calls), 'no new job');
        same([], $index($data));
        check(in_array('run: user u1 was removed: taken out of the overview', $logs->getArrayCopy(), true), 'logged');
    },
    'scheduler: a stopped job keeps what DirectAdmin asked for in the queue' => static function () use ($server): void {
        [$scheduler, , , $logs] = $server(static fn (): array => ['status' => 'timeout', 'out' => '', 'err' => '', 'code' => -1]);
        $scheduler->queue()->add('u1', ['sites' => true, 'look' => ['a.tld']], 0, time() - 1);
        $scheduler->drain(3);
        $entry = $scheduler->queue()->take('u1', time() + 61);
        check($entry !== null && $entry['sites'] && $entry['look'] === ['a.tld'], 'queued again');
        check(in_array('error: user u1: the job took too long and was stopped', $logs->getArrayCopy(), true), 'logged');
    },
    'scheduler: a job that could not see every website asks for the look again later' => static function () use ($server): void {
        [$scheduler] = $server(static fn (): array => ['status' => 'done', 'code' => 0, 'err' => '', 'out' => '{"ran":true,"certificates":[],"sites_deferred":true}']);
        $scheduler->cronRun(true);
        same(null, $scheduler->queue()->take('u1', time() + 500), 'not at once');
        same(true, $scheduler->queue()->take('u1', time() + 700)['sites']);
    },
    'scheduler: an unusable report changes nothing in the overview' => static function () use ($server, $index): void {
        $bad = false;
        [$scheduler, , $data, $logs] = $server(static function () use (&$bad): array {
            return $bad ? ['status' => 'too_big', 'out' => '', 'err' => '', 'code' => -1]
                : ['status' => 'done', 'code' => 0, 'err' => '', 'out' => '{"ran":true,"certificates":[{"name":"example.tld","stage":"issued"}]}'];
        });
        $scheduler->cronRun(false);
        $bad = true;
        $scheduler->cronRun(false);
        same(['u1'], array_keys($index($data)), 'the last good rows stay');
        check(in_array('error: user u1: the report was too large', $logs->getArrayCopy(), true), 'logged');
    },
    'scheduler: only one process drains; the others only queue' => static function () use ($server): void {
        [$scheduler, $calls, $data] = $server();
        $drain = fopen($data . '/queue-drain.lock', 'c');
        flock($drain, LOCK_EX);
        $scheduler->queue()->add('u1', [], 0, time() - 1);
        $scheduler->drain(5);
        same(0, count($calls), 'another process drains');
        flock($drain, LOCK_UN);
        $scheduler->drain(5);
        same(1, count($calls));
    },
    'scheduler: a queued event waits for its delay' => static function () use ($server): void {
        [$scheduler, $calls] = $server();
        $scheduler->queue()->add('u1', ['look' => ['a.tld']], 2);
        $start = microtime(true);
        $scheduler->drain(20);
        check(microtime(true) - $start >= 1.0, 'waited');
        same(1, count($calls));
    },
    'scheduler: bad slots never reach the job' => static function () use ($server): void {
        [$scheduler, $calls] = $server();
        $scheduler->queue()->add('u1', ['look' => ['ok.tld', '--sites', 'a;b']], 0, time() - 1);
        $scheduler->drain(5);
        same(['job:run', '--look=ok.tld'], $calls[0][1]);
        check(Queue::validSlot('a.tld') && !Queue::validSlot('-x y'), 'slot rule');
    },
];
