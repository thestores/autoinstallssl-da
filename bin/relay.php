<?php

declare(strict_types=1);

/**
 * Root side of a Gateway call for a TSS token (DA-26). Run only through sudo by a user's page or job (SudoBroker;
 * the rule in /etc/sudoers.d/autoinstallssl allows exactly "php -n .../bin/relay.php" without arguments):
 *
 *   request JSON on standard input, answer JSON on standard output
 *
 * The user is the one sudo reports (SUDO_UID), never something from the request. See SslPlugin\Gateway\Relay for
 * every check: token against its order, only the plugin's own calls on that order, the reseller's cost taken out,
 * too many wrong tokens blocked.
 */

use SslPlugin\DirectAdmin\Api;
use SslPlugin\DirectAdmin\Plugin;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0 || $argc !== 1) {
    exit(1);
}
require dirname(__DIR__) . '/core/src/Autoload.php';
Plugin::boot();

$uid     = getenv('SUDO_UID');
$account = is_string($uid) && ctype_digit($uid) && (int)$uid > 0 ? posix_getpwuid((int)$uid) : false;
$name    = is_array($account) ? (string)$account['name'] : '';
if ($name === '' || !Api::validUser($name) || !is_file(Plugin::USERS . '/' . $name . '/user.conf')) {
    echo json_encode(['status' => 400, 'body' => json_encode(['code' => 'VAX-0', 'message' => 'Unknown account.'])]);
    exit(0);
}

$payload = (string)stream_get_contents(STDIN, \SslPlugin\Gateway\Relay::MAX_BODY * 2);
echo json_encode(Plugin::relay()->handle($name, $payload), JSON_UNESCAPED_SLASHES);
