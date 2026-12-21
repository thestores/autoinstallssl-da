<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * One small JSON file of the plugin's own (a user's state in ~/.sslplugin, or root's in data/): read whole, written
 * whole through a temporary file and a rename, so a reader never sees half a file.
 *
 * A change that depends on what is in the file (read, change, write) goes through locked(): the page and the
 * background job of the same user, or two root processes, then never write over each other's change. The lock is a
 * file of its own next to the data (<file>.lock), so the data file itself can be replaced by the rename.
 */
final class JsonFile
{
    /** seconds a lock is waited for before giving up */
    private const WAIT = 30;

    /** @var array<string,true> lock files this process holds (a nested locked() on the same file just runs) */
    private static array $held = [];

    public function __construct(private readonly string $file, private readonly int $mode = 0600)
    {
    }

    public function path(): string
    {
        return $this->file;
    }

    /** @return array<mixed> the content, [] when there is none or it cannot be read */
    public function read(): array
    {
        if (!is_file($this->file) || is_link($this->file)) {
            return [];
        }
        $data = json_decode((string)@file_get_contents($this->file), true);

        return is_array($data) ? $data : [];
    }

    /** @param array<mixed> $data */
    public function write(array $data): bool
    {
        if (!is_dir(dirname($this->file)) || is_link($this->file)) {
            return false;
        }
        $temp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old  = umask(077);
        $ok   = @file_put_contents($temp, (string)json_encode($data, JSON_UNESCAPED_SLASHES)) !== false
            && @chmod($temp, $this->mode)
            && @rename($temp, $this->file);
        umask($old);
        if (!$ok) {
            @unlink($temp);
        }

        return $ok;
    }

    /**
     * Runs $work while this file is locked against every other process. Without the file's folder there is nothing
     * to lock (and nothing to write): $work runs as it is.
     *
     * @template T
     * @param callable():T $work
     * @return T
     * @throws \RuntimeException when the lock cannot be had within WAIT seconds
     */
    public function locked(callable $work): mixed
    {
        $lock = $this->file . '.lock';
        if (isset(self::$held[$lock]) || !is_dir(dirname($this->file))) {
            return $work();
        }
        if (is_link($lock)) {
            throw new \RuntimeException('The lock file ' . $lock . ' is a link.');
        }
        $old    = umask(077);
        $handle = @fopen($lock, 'cb');
        umask($old);
        if ($handle === false) {
            throw new \RuntimeException('The lock file ' . $lock . ' could not be opened.');
        }
        $deadline = microtime(true) + self::WAIT;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                throw new \RuntimeException('Another task still holds ' . basename($lock) . '. Please try again in a minute.');
            }
            usleep(50000);
        }
        self::$held[$lock] = true;
        try {
            return $work();
        } finally {
            unset(self::$held[$lock]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
