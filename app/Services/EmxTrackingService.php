<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Where an EMX parcel is - the EMX half of what track:shipments does for
 * First Flight.
 *
 * EMX gives this shop no tracking endpoint on the booking API. The tracking
 * everyone already relies on - the customer page at rozeskin.com/tracking -
 * goes through our own small service at emx.rozeskin.com (PM2
 * "emx-order-tracker", api.js), which reads the public www.emx.ae tracking
 * data and answers
 *
 *   { success: true, awb: "1000...", totalEvents: N, events: [
 *       { timeStamp: "26/11/2026 01:29:26 PM",
 *         status: { code: "CLC12", descriptionEn: "Delivered", ... },
 *         locationEn: "Ajman", ... }, ... ] }
 *
 * newest event first. This asks the same service, so the shop and its
 * customers always see the same answer, and there is one scraper to fix when
 * EMX changes their site, not two.
 *
 * Only the two outcomes First Flight ever left in orders.delivery_status are
 * written: POD (delivered) and RTO (returned to origin). A parcel still on its
 * way stays '---'. The mapping goes by EMX's status code, never by the words:
 * a returned parcel ends on "Delivered - Returned to sender" (CLC16), which a
 * text match on "Delivered" would book as a delivery.
 */
class EmxTrackingService
{
    /** Same namespace scheme as EmxShipmentService (71770); one run at a time. */
    public const LOCK_NAMESPACE = 71771;
    public const LOCK_KEY       = 1;

    public const DELIVERED = 'POD';
    public const RETURNED  = 'RTO';

    /** delivery_status values that end tracking - First Flight's own two. */
    public const FINAL_STATUSES = [self::DELIVERED, self::RETURNED];

    /**
     * EMX status codes that end a parcel's journey. Seen on live parcels on
     * 30 Nov 2026. Anything else - including codes not met yet - is treated as
     * "still moving" and written nowhere; the command lists the codes it saw
     * so a new final one can be added here.
     *
     * Left out on purpose: CLC122 "Ready for Return Back To Sender" and
     * CLC28 "Out for delivery back to sender". The parcel is coming back, but
     * it is only RTO once EMX has handed it over (CLC16).
     */
    public const FINAL_CODES = [
        'CLC12' => self::DELIVERED, // "Delivered"
        'CLC16' => self::RETURNED,  // "Delivered - Returned to sender"
    ];

    /** Orders closed in this app; their parcels are not chased. */
    public const CLOSED_ORDER_STATUSES = ['cancelled', 'returned', 'refunded', 'failed'];

    public const DEFAULT_URL = 'https://emx.rozeskin.com/track';

    /**
     * EMX orders worth asking about: a real AWB (tracking_number is a bigint
     * whose "none" is 0), not yet POD/RTO, and an order that is still open.
     * Newest first, so when a run is capped the parcels that are moving now
     * are the ones looked at.
     *
     * @param int   $days     only orders created in the last N days; 0 = any age
     * @param int   $limit    most rows to return; 0 = all
     * @param int[] $orderIds restrict to these orders.id values
     */
    public function candidates(int $days = 60, int $limit = 0, array $orderIds = []): Collection
    {
        $query = $this->candidateQuery($days, $orderIds)
            ->orderByDesc('o.id')
            ->select([
                'o.id', 'o.order_id', 'o.tracking_number', 'o.order_status',
                'o.delivery_status', 'o.delivered_to', 'o.delivered_at', 'o.created_at',
            ]);

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    public function countCandidates(int $days = 60, array $orderIds = []): int
    {
        return $this->candidateQuery($days, $orderIds)->count();
    }

    private function candidateQuery(int $days, array $orderIds)
    {
        $placeholders = implode(',', array_fill(0, count(self::CLOSED_ORDER_STATUSES), '?'));

        return DB::table('orders as o')
            ->join('delivery_services as ds', 'ds.id', '=', 'o.delivery_service_id')
            ->where('ds.name', 'EMX')
            ->where('o.tracking_number', '>', 0)
            ->where(fn ($q) => $q->whereNull('o.delivery_status')->orWhereNotIn('o.delivery_status', self::FINAL_STATUSES))
            ->whereRaw("coalesce(lower(o.order_status), '') NOT IN ($placeholders)", self::CLOSED_ORDER_STATUSES)
            ->whereRaw("coalesce(lower(o.order_status), '') NOT LIKE '%cancel%'")
            ->when($days > 0, fn ($q) => $q->where('o.created_at', '>=', now()->subDays($days)))
            ->when($orderIds, fn ($q) => $q->whereIn('o.id', array_map('intval', $orderIds)));
    }

    /**
     * Ask the tracker for one AWB. Returns its events, newest first; an AWB
     * EMX has never seen comes back as an empty list.
     *
     * @throws \RuntimeException when the tracker cannot be reached or its
     *                           answer is not the shape above
     */
    public function lookup(string $awb): array
    {
        $url = rtrim((string) (config('services.emx_tracking.url') ?: self::DEFAULT_URL), '/') . '/' . rawurlencode($awb);

        $response = Http::timeout(20)->acceptJson()->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException("tracker answered HTTP {$response->status()}: " . mb_substr(trim($response->body()), 0, 200));
        }

        $body = $response->json();

        if (! is_array($body) || ($body['success'] ?? null) !== true || ! is_array($body['events'] ?? null)) {
            throw new \RuntimeException('tracker answer was not usable: ' . mb_substr(trim($response->body()), 0, 200));
        }

        return array_values(array_filter($body['events'], 'is_array'));
    }

    /**
     * What the events mean for the order.
     *
     * @return array{status:?string, delivered_at:?Carbon, delivered_to:?string,
     *               latest:?array{code:string, description:string, time:string, location:string}}
     *         status is POD, RTO, or null while the parcel is still moving.
     */
    public function interpret(array $events): array
    {
        $outcome = ['status' => null, 'delivered_at' => null, 'delivered_to' => null, 'latest' => null];

        if (! $events) {
            return $outcome;
        }

        $outcome['latest'] = $this->describe($events[0]);

        /* The newest final event decides. The tracker lists newest first, but
           go by the timestamps where they can be read rather than trusting
           the order of the list. */
        $final = null;
        $finalTime = null;
        foreach ($events as $event) {
            $code = $this->code($event);
            if (! isset(self::FINAL_CODES[$code])) {
                continue;
            }

            $time = $this->parseTime($event['timeStamp'] ?? '');
            if ($final === null || ($time && (! $finalTime || $time->greaterThan($finalTime)))) {
                $final = $event;
                $finalTime = $time;
            }
        }

        if ($final === null) {
            return $outcome;
        }

        $outcome['status'] = self::FINAL_CODES[$this->code($final)];

        if ($outcome['status'] === self::DELIVERED) {
            /* As track:shipments does: when the time cannot be read, the
               moment it was noticed is better than no date at all. */
            $outcome['delivered_at'] = $finalTime ?? now();

            /* EMX does not say who signed for the parcel, which is what First
               Flight puts here. The delivery location is the nearest thing it
               gives. */
            $location = trim((string) ($final['locationEn'] ?? ''));
            $outcome['delivered_to'] = $location !== '' ? $location : null;
        }

        return $outcome;
    }

    /**
     * The columns this outcome would change on the order - nothing while the
     * parcel is moving, nothing when the order already says the same.
     */
    public function changesFor(object $order, array $outcome): array
    {
        if ($outcome['status'] === null) {
            return [];
        }

        $changes = [];

        if ((string) $order->delivery_status !== $outcome['status']) {
            $changes['delivery_status'] = $outcome['status'];
        }

        if ($outcome['status'] === self::DELIVERED) {
            $at = $outcome['delivered_at']->format('Y-m-d H:i:s');
            if ($order->delivered_at === null || Carbon::parse($order->delivered_at)->format('Y-m-d H:i:s') !== $at) {
                $changes['delivered_at'] = $at;
            }
            if ($outcome['delivered_to'] !== null && (string) $order->delivered_to !== $outcome['delivered_to']) {
                $changes['delivered_to'] = $outcome['delivered_to'];
            }
        }

        return $changes;
    }

    /**
     * Write the changes - only if the order still has the AWB that was looked
     * up and is still not POD/RTO, so a run can never overwrite an AWB someone
     * edited meanwhile or undo a final status.
     */
    public function apply(int $orderId, string $awb, array $changes): bool
    {
        if (! $changes) {
            return false;
        }

        return (bool) Order::whereKey($orderId)
            ->where('tracking_number', $awb)
            ->where(fn ($q) => $q->whereNull('delivery_status')->orWhereNotIn('delivery_status', self::FINAL_STATUSES))
            ->update($changes);
    }

    /** One run at a time: a second one finds the lock taken and leaves. */
    public function lock(): bool
    {
        $row = DB::selectOne('SELECT pg_try_advisory_lock(?, ?) AS got', [self::LOCK_NAMESPACE, self::LOCK_KEY]);

        return (bool) ($row->got ?? false);
    }

    public function unlock(): void
    {
        try {
            DB::selectOne('SELECT pg_advisory_unlock(?, ?)', [self::LOCK_NAMESPACE, self::LOCK_KEY]);
        } catch (\Throwable $e) {
            // Session-level lock: it goes with the connection when the run ends.
            $this->log()->warning('Could not release the EMX tracking lock: ' . $e->getMessage());
        }
    }

    public function describe(array $event): array
    {
        return [
            'code'        => $this->code($event),
            'description' => trim((string) ($event['status']['descriptionEn'] ?? '')),
            'time'        => trim((string) ($event['timeStamp'] ?? '')),
            'location'    => trim((string) ($event['locationEn'] ?? '')),
        ];
    }

    /** EMX writes local (UAE) time as "26/11/2026 01:29:26 PM". */
    public function parseTime(string $value): ?Carbon
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        foreach (['d/m/Y h:i:s A', 'd/m/Y H:i:s'] as $format) {
            try {
                $time = Carbon::createFromFormat($format, $value, config('app.timezone'));
                if ($time !== false) {
                    return $time;
                }
            } catch (\Throwable $e) {
                // try the next format
            }
        }

        return null;
    }

    private function code(array $event): string
    {
        return strtoupper(trim((string) ($event['status']['code'] ?? '')));
    }

    public function log()
    {
        return Log::channel('order_emx');
    }
}
