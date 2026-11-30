<?php

namespace App\Console\Commands;

use App\Services\EmxTrackingService;
use Illuminate\Console\Command;

/**
 * track:shipments, for EMX.
 *
 * track:shipments asks First Flight about every order with an AWB; EMX
 * parcels had nothing, so 4,600 of them sat at '---' whatever happened to
 * them. This asks EMX (through EmxTrackingService) about EMX orders that are
 * not yet delivered or returned and records POD / RTO the way First Flight
 * tracking does - same column, same two values, delivered_at and
 * delivered_to filled on delivery.
 *
 * Unlike track:shipments it sends the customer nothing. A first run marks
 * months of old parcels delivered at once; "your parcel has been delivered"
 * to every one of those customers would be wrong. Notifications, if wanted,
 * are a separate decision.
 *
 *   php artisan track:emx --dry-run          look up, show, write nothing
 *   php artisan track:emx --order=7642       just this order (orders.id)
 *   php artisan track:emx --days=0 --limit=0 every open EMX parcel, any age
 */
class TrackEmxShipments extends Command
{
    protected $signature = 'track:emx
        {--dry-run : Look the parcels up and show what would change, but write nothing}
        {--limit=300 : Most orders to look up in one run, newest first (0 = no limit)}
        {--days=60 : Only orders created in the last N days (0 = any age)}
        {--sleep=500 : Pause between lookups, in milliseconds}
        {--max-failures=5 : Stop when this many lookups in a row fail - the tracker is probably down (0 = never stop)}
        {--order=* : Only these orders (orders.id); they must still be open EMX orders with an AWB}';

    protected $description = 'Track EMX parcels and record delivered (POD) / returned (RTO) on their orders';

    private EmxTrackingService $tracking;

    public function handle(EmxTrackingService $tracking): int
    {
        $this->tracking = $tracking;
        $dryRun = (bool) $this->option('dry-run');

        /* A dry run writes nothing, so it may run beside a real one. Two real
           runs would only look the same parcels up twice, but there is no
           reason to let them. */
        if (! $dryRun && ! $tracking->lock()) {
            $this->warn('Another track:emx run is still going - leaving it to finish.');
            $tracking->log()->warning('EMX tracking: skipped, another run holds the lock');

            return self::SUCCESS;
        }

        try {
            return $this->track($dryRun);
        } finally {
            if (! $dryRun) {
                $tracking->unlock();
            }
        }
    }

    private function track(bool $dryRun): int
    {
        $limit       = max(0, (int) $this->option('limit'));
        $days        = max(0, (int) $this->option('days'));
        $sleepMs     = max(0, (int) $this->option('sleep'));
        $maxFailures = max(0, (int) $this->option('max-failures'));
        $orderIds    = array_values(array_filter((array) $this->option('order'), fn ($id) => ctype_digit((string) $id)));
        $prefix      = $dryRun ? '[dry run] ' : '';

        $waiting = $this->tracking->countCandidates($days, $orderIds);
        $orders  = $this->tracking->candidates($days, $limit, $orderIds);

        if ($orders->isEmpty()) {
            $this->info($prefix . 'No open EMX parcels to track.');

            return self::SUCCESS;
        }

        if ($waiting > $orders->count()) {
            $this->warn("{$waiting} EMX parcels are open; looking at the newest {$orders->count()} (--limit). The rest wait for the next run.");
        }

        $stats   = ['looked_up' => 0, 'recorded' => 0, 'unchanged' => 0, 'unknown' => 0, 'errors' => 0, 'skipped' => 0];
        $codes   = [];
        $inARow  = 0;
        $aborted = false;

        foreach ($orders->values() as $i => $order) {
            if ($i > 0 && $sleepMs > 0) {
                usleep($sleepMs * 1000);
            }

            $awb   = (string) $order->tracking_number;
            $label = "order {$order->id} (AWB {$awb})";

            try {
                $events = $this->tracking->lookup($awb);
            } catch (\Throwable $e) {
                $stats['errors']++;
                $inARow++;
                $this->warn("{$label}: lookup failed - {$e->getMessage()}");
                $this->tracking->log()->warning("EMX tracking: lookup failed for {$label}", ['error' => $e->getMessage()]);

                if ($maxFailures > 0 && $inARow >= $maxFailures) {
                    $aborted = true;
                    $this->error("{$inARow} lookups in a row failed - stopping; the tracker looks down.");
                    $this->tracking->log()->error("EMX tracking: stopped after {$inARow} failed lookups in a row");
                    break;
                }

                continue;
            }

            $inARow = 0;
            $stats['looked_up']++;

            if (! $events) {
                $stats['unknown']++;
                $this->verboseLine("{$label}: EMX has no events for this AWB");
                continue;
            }

            $outcome = $this->tracking->interpret($events);
            $latest  = $outcome['latest'];

            $code = $latest['code'] !== '' ? $latest['code'] : '(none)';
            $codes[$code] = $codes[$code] ?? ['description' => $latest['description'], 'orders' => 0];
            $codes[$code]['orders']++;

            $changes = $this->tracking->changesFor($order, $outcome);

            if (! $changes) {
                $stats['unchanged']++;
                $this->verboseLine("{$label}: {$latest['description']} ({$code}, {$latest['time']}) - nothing to record");
                continue;
            }

            $summary = $this->describeChanges($order, $changes);

            if ($dryRun) {
                $stats['recorded']++;
                $this->line("{$prefix}{$label}: would set {$summary}");
                continue;
            }

            if ($this->tracking->apply((int) $order->id, $awb, $changes)) {
                $stats['recorded']++;
                $this->info("{$label}: {$summary}");
                $this->tracking->log()->info("EMX tracking: {$label} {$summary}", ['changes' => $changes, 'latest_event' => $latest]);
            } else {
                // Its AWB was edited, or it was finalised, while this run was going.
                $stats['skipped']++;
                $this->warn("{$label}: changed by someone else during the run - left alone");
            }
        }

        $this->printCodes($codes);

        $line = sprintf(
            '%sEMX tracking %s: %d looked up, %d %s POD/RTO, %d still moving, %d unknown to EMX, %d failed%s',
            $prefix,
            $aborted ? 'stopped early' : 'finished',
            $stats['looked_up'],
            $stats['recorded'],
            $dryRun ? 'would become' : 'recorded as',
            $stats['unchanged'],
            $stats['unknown'],
            $stats['errors'],
            $stats['skipped'] ? ", {$stats['skipped']} changed meanwhile" : ''
        );

        $this->info($line);
        $this->tracking->log()->info($line, ['dry_run' => $dryRun, 'open' => $waiting] + $stats);

        return $aborted ? self::FAILURE : self::SUCCESS;
    }

    private function describeChanges(object $order, array $changes): string
    {
        $parts = [];

        if (isset($changes['delivery_status'])) {
            $from = (string) $order->delivery_status !== '' ? $order->delivery_status : '(empty)';
            $parts[] = "delivery_status {$from} -> {$changes['delivery_status']}";
        }
        if (isset($changes['delivered_at'])) {
            $parts[] = "delivered_at {$changes['delivered_at']}";
        }
        if (isset($changes['delivered_to'])) {
            $parts[] = "delivered_to \"{$changes['delivered_to']}\"";
        }

        return implode(', ', $parts);
    }

    /** The newest EMX status of every parcel looked up - shows any new code worth mapping. */
    private function printCodes(array $codes): void
    {
        if (! $codes) {
            return;
        }

        uasort($codes, fn ($a, $b) => $b['orders'] <=> $a['orders']);

        $rows = [];
        foreach ($codes as $code => $info) {
            $rows[] = [$code, $info['description'], $info['orders'], EmxTrackingService::FINAL_CODES[$code] ?? '-'];
        }

        $this->table(['EMX code', 'Latest EMX status', 'Parcels', 'Recorded as'], $rows);
    }

    private function verboseLine(string $message): void
    {
        if ($this->getOutput()->isVerbose()) {
            $this->line($message);
        }
    }
}
