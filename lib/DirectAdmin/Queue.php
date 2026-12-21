<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * What DirectAdmin reported per user and the background work has not done yet (data/queue.json, root's, 0600).
 *
 * DirectAdmin's events (hooks/) and the administrator's move page only add to it; bin/scheduler.php does the work.
 * Events of the same user are merged into ONE entry, so a burst (DirectAdmin renewing fifty certificates at night,
 * a domain with many subdomains removed) gives one run for that user, not one run per event:
 *
 *   due    when the run may start: the latest event's delay (DirectAdmin may still be writing when it reports),
 *          but never later than MAX_WAIT after the entry's first event
 *   sites  look whether the websites of the certificates still exist (a domain, subdomain or pointer changed)
 *   look   certificate slots a certificate was saved on: compared with the plugin's at once
 *   gone   the user was removed: taken out of the overview
 */
final class Queue
{
    /** the longest a user's first event waits behind newer ones */
    public const MAX_WAIT = 300;
    /** slots kept per user (more are looked at by the daily run anyway) */
    private const MAX_LOOK = 20;

    private readonly JsonFile $file;

    public function __construct(string $file)
    {
        $this->file = new JsonFile($file);
    }

    /** @param array{sites?:bool,look?:string[],gone?:bool} $what */
    public function add(string $user, array $what, int $delay = 0, ?int $now = null): void
    {
        if (!Api::validUser($user)) {
            return;
        }
        $now ??= time();
        $this->file->locked(function () use ($user, $what, $delay, $now): void {
            $all   = $this->entries();
            $entry = $all[$user] ?? null;
            $look  = array_filter(array_map(static fn ($s): string => strtolower((string)$s), (array)($what['look'] ?? [])), [self::class, 'validSlot']);

            // a new entry waits its own delay (also a retry's longer one); a newer event pushes it back, but never
            // past MAX_WAIT after the first event
            $entry = $entry === null
                ? ['first' => $now, 'due' => $now + max(0, $delay), 'sites' => false, 'look' => [], 'gone' => false]
                : ['due' => min(max($entry['due'], $now + max(0, $delay)), max($entry['due'], $entry['first'] + self::MAX_WAIT))] + $entry;
            $entry['sites'] = $entry['sites'] || !empty($what['sites']);
            $entry['gone']  = $entry['gone'] || !empty($what['gone']);
            $entry['look']  = array_slice(array_values(array_unique(array_merge($entry['look'], $look))), 0, self::MAX_LOOK);
            $all[$user]     = $entry;
            $this->file->write($all);
        });
    }

    /** When the next entry is due, null when nothing waits. */
    public function next(): ?int
    {
        $due = array_column($this->entries(), 'due');

        return $due === [] ? null : min($due);
    }

    /** @return string[] the users whose entry is due, the longest waiting first */
    public function due(int $now): array
    {
        $due = array_filter($this->entries(), static fn (array $e): bool => $e['due'] <= $now);
        uasort($due, static fn (array $a, array $b): int => $a['due'] <=> $b['due']);

        return array_map('strval', array_keys($due));
    }

    /**
     * Takes the user's entry off the queue when it is due (null otherwise): whoever takes it does the work.
     *
     * @return array{first:int,due:int,sites:bool,look:string[],gone:bool}|null
     */
    public function take(string $user, int $now): ?array
    {
        return $this->file->locked(function () use ($user, $now): ?array {
            $all   = $this->entries();
            $entry = $all[$user] ?? null;
            if ($entry === null || $entry['due'] > $now) {
                return null;
            }
            unset($all[$user]);
            $this->file->write($all);

            return $entry;
        });
    }

    public function isEmpty(): bool
    {
        return $this->entries() === [];
    }

    /** @return array<string,array{first:int,due:int,sites:bool,look:string[],gone:bool}> */
    private function entries(): array
    {
        $out = [];
        foreach ($this->file->read() as $user => $entry) {
            if (!is_array($entry) || !Api::validUser((string)$user)) {
                continue;
            }
            $out[(string)$user] = [
                'first' => (int)($entry['first'] ?? 0),
                'due'   => (int)($entry['due'] ?? 0),
                'sites' => !empty($entry['sites']),
                'look'  => array_values(array_filter(array_map('strval', (array)($entry['look'] ?? [])), [self::class, 'validSlot'])),
                'gone'  => !empty($entry['gone']),
            ];
        }

        return $out;
    }

    /** a certificate slot (a domain name): never anything that starts like an option of the job */
    public static function validSlot(string $slot): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/', $slot) === 1;
    }
}
