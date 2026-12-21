<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * Root starts a plugin script as ONE user (runuser, clean environment) and waits for it with a deadline.
 *
 * runuser keeps running as the parent of the user's PHP, so stopping runuser alone would leave that PHP running
 * (with the user's login key in its environment) next to the following run. The script is therefore started in a
 * process group of its own (setsid) and the whole group is stopped at the deadline.
 */
final class JobRunner
{
    /** a report larger than this is no report: the job is stopped */
    public const MAX_OUT = 262144;
    /** what is kept of the job's error output (the rest is read and dropped) */
    public const MAX_ERR = 16384;

    /**
     * @param string[] $command what runs as the user
     * @param array<string,string> $env the job's whole environment
     * @return array{status:string,out:string,err:string,code:int} status: done, timeout, too_big or not_started
     */
    public static function run(string $user, array $command, array $env, float $deadline, ?string $input = null): array
    {
        $runAs = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
        if ($runAs === '' || !Api::validUser($user)) {
            return ['status' => 'not_started', 'out' => '', 'err' => 'runuser was not found', 'code' => -1];
        }
        $group = is_executable('/usr/bin/setsid') && function_exists('posix_kill');
        $process = proc_open(
            array_merge($group ? ['/usr/bin/setsid'] : [], [$runAs, '-u', $user, '--'], $command),
            [0 => $input === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            '/',
            $env,
        );
        if (!is_resource($process)) {
            return ['status' => 'not_started', 'out' => '', 'err' => 'the job could not be started', 'code' => -1];
        }
        if ($input !== null) {
            fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out    = '';
        $err    = '';
        $status = 'done';
        $code   = -1;
        while (true) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err  = self::keep($err, (string)stream_get_contents($pipes[2]));
            $now  = proc_get_status($process);
            if (!$now['running']) {
                $out .= (string)stream_get_contents($pipes[1]);
                $err  = self::keep($err, (string)stream_get_contents($pipes[2]));
                $code = (int)$now['exitcode'];
                break;
            }
            if (strlen($out) > self::MAX_OUT || microtime(true) >= $deadline) {
                $status = strlen($out) > self::MAX_OUT ? 'too_big' : 'timeout';
                if ($group && $now['pid'] > 0) {
                    @posix_kill(-$now['pid'], 9); // runuser and the user's PHP together
                }
                proc_terminate($process, 9);
                $out = '';
                break;
            }
            usleep(50000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return ['status' => $status, 'out' => $out, 'err' => $err, 'code' => $code];
    }

    private static function keep(string $kept, string $more): string
    {
        return strlen($kept) >= self::MAX_ERR ? $kept : $kept . substr($more, 0, self::MAX_ERR - strlen($kept));
    }
}
