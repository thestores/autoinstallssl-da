<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * Gives slots back to DirectAdmin's own certificates (Let's Encrypt, ZeroSSL...) once no certificate of the plugin
 * needs them any more: the customer removed the certificate from the list, its order ended, or a renewal went to
 * other websites.
 *
 * Why DirectAdmin needs it: every install puts the slot on DirectAdmin's ACME skip list, so DirectAdmin never
 * replaces the plugin's certificate. Left there, the slot would keep a certificate nobody renews until it runs
 * out. (cPanel's AutoSSL needs no such step: it replaces an expiring certificate by itself.)
 *
 * Left alone:
 *   - a slot a live certificate of this user is installed on (asked again right before a slot is given back, so a
 *     certificate the page installed during this run counts);
 *   - a slot whose website is gone (the core puts its certificate back when the website returns);
 *   - everything, when DirectAdmin did not list every website this time (a slot it left out is not given away);
 *   - a slot where someone has put another certificate since: that one is theirs, with their skip setting.
 */
final class Handover
{
    public function __construct(private readonly Domains $domains, private readonly Sites $sites, private readonly SkipLedger $ledger)
    {
    }

    /**
     * @param ?\Closure():StoreData $fresh the account's records as they are now
     * @return string[] the slots handed back in this run
     */
    public function run(StoreData $data, ?\Closure $fresh = null): array
    {
        // installs made before the ledger existed (0.2.0) are taken over from the records
        foreach ($data->all() as $record) {
            $print = (string)($record->installed['fingerprint'] ?? '');
            foreach ($print !== '' ? self::sitesOf($record) : [] as $site) {
                if (!isset($this->ledger->all()[$site])) {
                    $this->ledger->record($site, $print);
                }
            }
        }
        if ($this->ledger->all() === []) {
            return []; // nothing of the plugin's on any skip list: no call to DirectAdmin
        }
        if (!$this->domains->complete()) {
            return [];
        }
        $live   = self::live($data);
        $names  = $this->domains->names();
        $handed = [];
        foreach ($this->ledger->all() as $slot => $fingerprint) {
            if (isset($live[$slot]) || !in_array($slot, $names, true)) {
                continue;
            }
            $now = $this->sites->current($slot);
            if ($now !== null && $now['fingerprint'] !== $fingerprint) {
                $this->ledger->forget($slot); // another certificate is there now: not the plugin's to give back
                continue;
            }
            if ($now !== null && !$now['skipped']) {
                $this->ledger->forget($slot); // DirectAdmin looks after it already
                continue;
            }
            if ($fresh !== null && isset(self::live($fresh())[$slot])) {
                continue; // installed meanwhile (the page)
            }
            if ($this->sites->handBack($slot)) {
                $this->ledger->forget($slot);
                $handed[] = $slot;
            }
            // false: ACME is switched off for the domain, so nothing would take over; tried again on the next run
        }

        return $handed;
    }

    /** @return array<string,true> slots a live certificate is installed on */
    private static function live(StoreData $data): array
    {
        $live = [];
        foreach ($data->all() as $record) {
            if (Renewal::retired($record) || $record->stage === Snapshot::STAGE_ENDED) {
                continue;
            }
            foreach (self::sitesOf($record) as $site) {
                $live[$site] = true;
            }
        }

        return $live;
    }

    /** @return string[] */
    private static function sitesOf(Record $record): array
    {
        return array_map(static fn ($s): string => strtolower((string)$s), (array)($record->installed['sites'] ?? []));
    }
}
