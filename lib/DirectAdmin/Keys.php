<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Panel\KeyTypes;
use SslPlugin\Panel\PanelException;

/**
 * Private keys of the plugin. DirectAdmin has no key storage of its own (a key only exists next to an installed
 * certificate), so the plugin keeps its keys in the user's home: ~/.sslplugin/keys/<id>.pem, folder 0700,
 * files 0600, owned by the user. Pages and the background job both run as that user; root never opens them.
 *
 * DirectAdmin's user backups take the home folder, so the keys move with a restored account.
 */
final class Keys implements \SslPlugin\Panel\Keys
{
    /** key files compared in one search, per folder */
    private const LOCAL_MAX = 5000;

    private readonly string $folder;

    public function __construct(string $storeFolder, private readonly ?Sites $sites = null, private readonly ?Domains $domains = null)
    {
        $this->folder = rtrim($storeFolder, '/') . '/keys';
    }

    /** @return array{id:string,type:string,created:int} */
    public function newKey(string $type = KeyTypes::DEFAULT, string $forName = ''): array
    {
        if (!in_array($type, KeyTypes::ALL, true)) {
            throw new \InvalidArgumentException('Unsupported key type: ' . $type);
        }
        $options = match ($type) {
            'rsa-2048'         => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048],
            'rsa-4096'         => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 4096],
            'ecdsa-prime256v1' => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
            'ecdsa-secp384r1'  => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1'],
        };
        $key = @openssl_pkey_new($options);
        $pem = '';
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new PanelException(\SslPlugin\I18n\Lang::t('The private key could not be created.'));
        }
        while (openssl_error_string() !== false) {
        }
        $id = 'k' . gmdate('Ymd') . bin2hex(random_bytes(6));
        $this->write($id, $pem);

        return ['id' => $id, 'type' => $type, 'created' => time()];
    }

    public function keyText(string $keyId): string
    {
        $path = $this->path($keyId);
        $text = $path === '' || !is_file($path) || is_link($path) ? false : @file_get_contents($path);
        if ($text === false || trim($text) === '') {
            throw new PanelException(\SslPlugin\I18n\Lang::t('The private key is no longer on this server.'));
        }

        return trim($text);
    }

    public function keyExists(string $keyId): bool
    {
        $path = $this->path($keyId);

        return $path !== '' && is_file($path) && !is_link($path) && filesize($path) > 0;
    }

    /**
     * The plugin's own keys first, then the keys the earlier plugin AutoInstall SSL 2.0 left in ~/.keys for orders
     * it had not installed yet (OldPlugin), then the keys next to the certificates DirectAdmin serves for the
     * user's domains (a certificate installed by hand or by an earlier plugin).
     *
     * Every key file is compared (reading a small local file costs nothing; a customer with many orders and
     * reissues has more than a few dozen keys, and a key that is not looked at reads as "issued somewhere else").
     * $limit only caps the questions to DirectAdmin, one per domain. LOCAL_MAX is a guard against a folder
     * someone filled on purpose.
     *
     * @return array{id:string,text:string}|null
     */
    public function findKeyFor(array $certificates, int $limit = 60): ?array
    {
        $wanted = [];
        foreach ($certificates as $certificate) {
            $public = @openssl_pkey_get_public((string)$certificate);
            $detail = $public === false ? false : openssl_pkey_get_details($public);
            if (is_array($detail) && isset($detail['key'])) {
                $wanted[] = $detail['key'];
            }
        }
        if ($wanted === []) {
            return null;
        }
        $seen = 0;
        foreach (glob($this->folder . '/k*.pem') ?: [] as $file) {
            if (++$seen > self::LOCAL_MAX) {
                break;
            }
            $id   = basename($file, '.pem');
            $text = $this->keyExists($id) ? $this->keyText($id) : '';
            if ($text !== '' && in_array(self::publicPart($text), $wanted, true)) {
                return ['id' => $id, 'text' => $text];
            }
        }
        $earlier = dirname($this->folder, 2) . '/.keys';
        $seen    = 0;
        foreach (is_dir($earlier) && !is_link($earlier) ? (glob($earlier . '/*.key') ?: []) : [] as $file) {
            if (++$seen > self::LOCAL_MAX) {
                break;
            }
            $text = !is_link($file) && is_file($file) && filesize($file) < 16384 ? trim((string)@file_get_contents($file)) : '';
            if ($text !== '' && in_array(self::publicPart($text), $wanted, true)) {
                // kept as one of ours from now on; the earlier plugin's file is left where it is
                $id = 'k' . gmdate('Ymd') . bin2hex(random_bytes(6));
                $this->write($id, $text);

                return ['id' => $id, 'text' => $text];
            }
        }
        if ($this->sites === null || $this->domains === null) {
            return null;
        }
        foreach (array_slice($this->domains->names(), 0, max(0, $limit)) as $domain) {
            $current = $this->sites->current($domain);
            $text    = (string)($current['key'] ?? '');
            if ($text !== '' && in_array(self::publicPart($text), $wanted, true)) {
                // kept as one of ours from now on, so a later renewal finds it without asking DirectAdmin again
                $id = 'k' . gmdate('Ymd') . bin2hex(random_bytes(6));
                $this->write($id, $text);

                return ['id' => $id, 'text' => $text];
            }
        }

        return null;
    }

    /** @return array{keys:string[],csrs:string[]} */
    public function cleanup(array $ownKeyIds, array $ownCsrIds, array $keep, array $keepCsrs = []): array
    {
        $removed = [];
        foreach (array_diff(array_map('strval', $ownKeyIds), array_map('strval', $keep)) as $id) {
            $path = $this->path($id);
            if ($path === '') {
                continue;
            }
            if (!file_exists($path) || (!is_link($path) && @unlink($path))) {
                $removed[] = $id;
            }
        }

        // requests are never stored here: the one sent with an order is built when it is sent
        return ['keys' => array_values($removed), 'csrs' => array_values(array_map('strval', $ownCsrIds))];
    }

    public static function publicPart(string $keyPem): string
    {
        $key    = $keyPem === '' ? false : @openssl_pkey_get_private($keyPem);
        $detail = $key === false ? false : openssl_pkey_get_details($key);

        return is_array($detail) ? (string)($detail['key'] ?? '') : '';
    }

    private function write(string $id, string $pem): void
    {
        if (is_link($this->folder) || (!is_dir($this->folder) && !@mkdir($this->folder, 0700, true) && !is_dir($this->folder))) {
            throw new PanelException(\SslPlugin\I18n\Lang::t('The folder for private keys could not be created in your home directory.'));
        }
        @chmod($this->folder, 0700);
        $path = $this->path($id);
        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old  = umask(077);
        $ok   = @file_put_contents($temp, trim($pem) . "\n", LOCK_EX) !== false && @chmod($temp, 0600) && @rename($temp, $path);
        umask($old);
        if (!$ok) {
            @unlink($temp);
            throw new PanelException(\SslPlugin\I18n\Lang::t('The private key could not be saved (is the disk full?).'));
        }
    }

    private function path(string $keyId): string
    {
        return preg_match('/^k[0-9]{8}[0-9a-f]{12}$/', $keyId) === 1 ? $this->folder . '/' . $keyId . '.pem' : '';
    }
}
