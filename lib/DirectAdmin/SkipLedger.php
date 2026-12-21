<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * Which certificate slots the plugin put on DirectAdmin's ACME skip list, and the fingerprint of the certificate
 * it installed there (~/.sslplugin/da-skipped.json, the user's own file, 0600).
 *
 * The skip list itself does not say who added an entry. This ledger lets the plugin give back only what it took:
 * a slot is handed back to DirectAdmin's own certificates only while the plugin's certificate is still the one in
 * place (see Handover).
 *
 * The page and the background job both install, so every change is made under the file's lock on what the file
 * holds at that moment, never on what this process read earlier.
 */
final class SkipLedger
{
    /** @var array<string,string>|null slot => fingerprint */
    private ?array $rows = null;

    private readonly JsonFile $file;

    public function __construct(string $file)
    {
        $this->file = new JsonFile($file);
    }

    /** @return array<string,string> slot => fingerprint of the certificate the plugin installed there */
    public function all(): array
    {
        return $this->rows ??= $this->load();
    }

    public function record(string $slot, string $fingerprint): void
    {
        $this->change(static function (array &$rows) use ($slot, $fingerprint): void {
            $rows[strtolower($slot)] = $fingerprint;
        });
    }

    public function forget(string $slot): void
    {
        $this->change(static function (array &$rows) use ($slot): void {
            unset($rows[strtolower($slot)]);
        });
    }

    /** @param callable(array<string,string>&):void $edit */
    private function change(callable $edit): void
    {
        if (!is_dir(dirname($this->file->path()))) {
            $rows = $this->all();
            $edit($rows);
            $this->rows = $rows; // no store yet: nothing of the plugin's is installed

            return;
        }
        $this->file->locked(function () use ($edit): void {
            $rows   = $this->load();
            $before = $rows;
            $edit($rows);
            ksort($rows);
            if ($rows !== $before) {
                $this->file->write(['slots' => $rows]);
            }
            $this->rows = $rows;
        });
    }

    /** @return array<string,string> */
    private function load(): array
    {
        $rows = [];
        foreach ((array)($this->file->read()['slots'] ?? []) as $slot => $fingerprint) {
            if (is_string($slot) && is_string($fingerprint) && $slot !== '') {
                $rows[strtolower($slot)] = $fingerprint;
            }
        }
        ksort($rows);

        return $rows;
    }
}
