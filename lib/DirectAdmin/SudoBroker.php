<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Gateway\Broker;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\Relay;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;

/**
 * The user side of the relay on DirectAdmin (DA-26). The user's page and job run as the user, and only root may read
 * the hosting provider's TSS API credentials, so each Gateway call for a TSS token is handed to bin/relay.php as root
 * through sudo: /etc/sudoers.d/autoinstallssl (scripts/install.sh) lets every user run exactly Plugin::RELAY_COMMAND and
 * nothing else, and sudo tells the relay who asked (SUDO_UID). This is DirectAdmin's counterpart of cPanel's admin
 * binary. The request goes on standard input, the answer comes back on standard output; see Relay for every check.
 */
final class SudoBroker implements Broker
{
    public const SUDO = '/usr/bin/sudo';

    public function send(string $method, Token $token, string $suffix, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $write   = $method !== 'GET';
        $payload = json_encode([
            'method'  => $method,
            'token'   => $token->value(),
            'suffix'  => $suffix,
            'headers' => array_values($headers),
            'body'    => $body,
            'timeout' => $timeout,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $sudo = is_executable(self::SUDO) ? self::SUDO : '';
        if ($sudo === '') {
            throw new TransportException('relay: sudo is not installed on this server', false);
        }
        // -n: never ask for a password (the rule needs none; without the rule sudo fails at once instead of waiting)
        $process = proc_open(array_merge([$sudo, '-n'], Plugin::RELAY_COMMAND), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', ['PATH' => '/usr/bin:/bin']);
        if (!is_resource($process)) {
            throw new TransportException('relay: could not start', false);
        }
        fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $answer = '';
        $errors = '';
        $until  = microtime(true) + $timeout + 15;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $none = null;
            if (@stream_select($read, $none, $none, 1) === false) {
                $read = []; // interrupted by a signal: the deadline below still counts
                usleep(100000);
            }
            foreach ($read as $pipe) {
                $chunk = (string)fread($pipe, 65536);
                $pipe === $pipes[1] ? $answer .= $chunk : $errors .= $chunk;
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
            if (microtime(true) > $until) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new TransportException('relay: no answer in time', $write);
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0 && trim($answer) === '') {
            // sudo refused (no rule, or it was removed): nothing was sent to the Gateway. Anything else (the relay
            // stopped without an answer) may have happened after the call went out: a write is then "maybe sent",
            // so the order is looked at before it is sent again
            $refused = str_contains($errors, 'sudo:') || str_contains($errors, 'is not allowed') || str_contains($errors, 'password is required');
            throw new TransportException('relay: ' . ($refused ? 'sudo refused' : 'no answer') . ' (' . trim(substr($errors, 0, 200)) . ')', $refused ? false : $write);
        }

        return Relay::decodeAnswer($answer, $write);
    }
}
