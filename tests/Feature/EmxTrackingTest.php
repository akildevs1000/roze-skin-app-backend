<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Services\EmxTrackingService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * EMX tracking: track:emx and EmxTrackingService.
 *
 * Every lookup is faked and stray HTTP is blocked - the real tracker answers
 * for live parcels. Every command run is limited with --order to the rows
 * this test made, so it can never look up or rewrite the developer's local
 * copy of real orders. Rows made here are removed in tearDown; RefreshDatabase
 * would wipe that local copy.
 *
 * The event lists are real tracker answers from 30 Nov 2026, trimmed.
 */
class EmxTrackingTest extends TestCase
{
    private Customer $customer;
    private array $orderIds = [];
    private int $emxId;
    private int $otherServiceId;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Bus::fake();
        Mail::fake();

        $this->emxId = (int) DB::table('delivery_services')->where('name', 'EMX')->value('id');
        $this->otherServiceId = (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->value('id');
        $this->assertGreaterThan(0, $this->emxId, 'This database has no EMX delivery service to test against.');

        $tag = Str::random(8);

        $this->customer = Customer::create([
            'first_name' => 'EMX',
            'last_name'  => "Tracking {$tag}",
            'email'      => "emx-tracking-{$tag}@example.test",
            'phone'      => '0500000001',
            'whatsapp'   => '0500000002',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->orderIds) {
            DB::table('orders')->whereIn('id', $this->orderIds)->delete();
        }
        if (isset($this->customer)) {
            DB::table('customers')->where('id', $this->customer->id)->delete();
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    /** An order of this test's own; $extra sets columns that are not fillable. */
    private function order(array $attributes = [], array $extra = []): object
    {
        $order = Order::create($attributes + [
            'customer_id'         => $this->customer->id,
            // Far above any real website order number.
            'order_id'            => 990000000000 + random_int(1, 99999999),
            'order_date'          => now(),
            'order_status'        => 'completed',
            'items'               => [],
            'total'               => 99,
            'currency'            => 'AED',
            'payment_method'      => 'cod',
            'delivery_service_id' => $this->emxId,
            'tracking_number'     => $this->newAwb(),
        ]);

        $this->orderIds[] = $order->id;

        if ($extra) {
            DB::table('orders')->where('id', $order->id)->update($extra);
        }

        return $this->row($order->id);
    }

    /** A 13-digit AWB starting 9 - real EMX ones start 1000 - not used by any order. */
    private function newAwb(): string
    {
        do {
            $awb = '9' . str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
        } while (DB::table('orders')->where('tracking_number', $awb)->exists());

        return $awb;
    }

    private function row(int $id): object
    {
        return DB::table('orders')->where('id', $id)->first();
    }

    private function answer(string $awb, array $events): array
    {
        return ['success' => true, 'awb' => $awb, 'events' => $events, 'totalEvents' => count($events)];
    }

    /** Fake the tracker: AWB => events list, or AWB => HTTP status for a failure. */
    private function fakeTracker(array $byAwb): void
    {
        Http::fake(function ($request) use ($byAwb) {
            foreach ($byAwb as $awb => $reply) {
                if (str_ends_with($request->url(), '/' . $awb)) {
                    return is_int($reply)
                        ? Http::response(['success' => false, 'error' => 'Failed to fetch tracking details'], $reply)
                        : Http::response($this->answer((string) $awb, $reply), 200);
                }
            }

            return Http::response(['success' => false], 404);
        });
    }

    private function track(array $orders, array $options = [])
    {
        return $this->artisan('track:emx', $options + [
            '--order' => array_map(fn ($o) => $o->id, $orders),
            '--sleep' => 0,
        ]);
    }

    private function event(string $code, string $description, string $time, string $location = 'Dubai'): array
    {
        return [
            'timeStamp'  => $time,
            'status'     => ['code' => $code, 'descriptionAr' => '', 'descriptionEn' => $description],
            'locationAr' => '',
            'locationEn' => $location,
            'url'        => '',
        ];
    }

    private function delivered(): array
    {
        return [
            $this->event('CLC12', 'Delivered', '26/11/2026 01:29:26 PM', 'Ajman'),
            $this->event('CLC11', 'Shipment out for delivery', '26/11/2026 10:28:23 AM', 'Ajman'),
            $this->event('CLC55', 'Received - shipment under processing', '25/11/2026 09:42:45 PM'),
            $this->event('CLC0', 'Shipment ready for collection ', '25/11/2026 11:49:17 AM', ''),
        ];
    }

    private function returned(): array
    {
        return [
            $this->event('CLC16', 'Delivered - Returned to sender', '21/11/2026 07:12:24 PM', 'Al Quoz'),
            $this->event('CLC28', 'Out for delivery back to sender', '21/11/2026 11:43:45 AM', 'Al Quoz'),
            $this->event('CLC122', 'Ready for Return Back To Sender', '20/11/2026 05:26:01 PM'),
            $this->event('44', 'Call log status - Customer refused to accept shipment delivery', '17/11/2026 10:53:46 AM'),
            $this->event('CLC14', 'Unsuccessful delivery attempt', '14/11/2026 08:49:29 PM', 'Al Quoz'),
            $this->event('CLC11', 'Shipment out for delivery', '14/11/2026 10:56:17 AM', 'Al Quoz'),
            $this->event('CLC0', 'Shipment ready for collection ', '13/11/2026 10:40:57 AM', ''),
        ];
    }

    private function moving(): array
    {
        return [
            $this->event('CLC11', 'Shipment out for delivery', '26/11/2026 10:28:23 AM', 'Ajman'),
            $this->event('CLC55', 'Received - shipment under processing', '25/11/2026 09:42:45 PM'),
        ];
    }

    // ---------------------------------------------------------------- mapping

    /** @test */
    public function emx_status_codes_map_to_the_values_first_flight_uses(): void
    {
        $service = app(EmxTrackingService::class);

        $delivered = $service->interpret($this->delivered());
        $this->assertSame('POD', $delivered['status']);
        $this->assertSame('2026-11-26 13:29:26', $delivered['delivered_at']->format('Y-m-d H:i:s'));
        $this->assertSame('Ajman', $delivered['delivered_to']);

        // Ends on the words "Delivered - ...": it must still be a return.
        $returned = $service->interpret($this->returned());
        $this->assertSame('RTO', $returned['status']);
        $this->assertNull($returned['delivered_at']);

        $this->assertNull($service->interpret($this->moving())['status']);
        $this->assertNull($service->interpret([])['status']);

        // Unknown code: not guessed from its wording.
        $unknown = $service->interpret([$this->event('CLC999', 'Delivered to neighbour', '26/11/2026 01:29:26 PM')]);
        $this->assertNull($unknown['status']);
        $this->assertSame('CLC999', $unknown['latest']['code']);
    }

    /** @test */
    public function the_newest_final_event_decides_whatever_order_the_list_is_in(): void
    {
        $service = app(EmxTrackingService::class);

        $events = [
            $this->event('CLC12', 'Delivered', '10/11/2026 09:00:00 AM'),
            $this->event('CLC16', 'Delivered - Returned to sender', '12/11/2026 04:00:00 PM'),
        ];

        $this->assertSame('RTO', $service->interpret($events)['status']);
    }

    // ---------------------------------------------------------------- command

    /** @test */
    public function a_delivered_parcel_is_recorded_as_pod_with_when_and_where(): void
    {
        $order = $this->order();
        $this->fakeTracker([$order->tracking_number => $this->delivered()]);

        $this->track([$order])->assertExitCode(0);

        $row = $this->row($order->id);
        $this->assertSame('POD', $row->delivery_status);
        $this->assertSame('2026-11-26 13:29:26', substr((string) $row->delivered_at, 0, 19));
        $this->assertSame('Ajman', $row->delivered_to);
        Http::assertSentCount(1);

        // Unlike track:shipments, nothing goes to the customer.
        Bus::assertNothingDispatched();
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    /** @test */
    public function a_returned_parcel_is_recorded_as_rto_and_not_as_delivered(): void
    {
        $order = $this->order();
        $this->fakeTracker([$order->tracking_number => $this->returned()]);

        $this->track([$order])->assertExitCode(0);

        $row = $this->row($order->id);
        $this->assertSame('RTO', $row->delivery_status);
        $this->assertNull($row->delivered_at);
        $this->assertNull($row->delivered_to);
    }

    /** @test */
    public function a_parcel_still_on_its_way_writes_nothing(): void
    {
        $order = $this->order([], ['updated_at' => '2026-01-01 10:00:00']);
        $this->fakeTracker([$order->tracking_number => $this->moving()]);

        $this->track([$order])->assertExitCode(0);

        $row = $this->row($order->id);
        $this->assertSame('---', $row->delivery_status);
        $this->assertNull($row->delivered_at);
        $this->assertSame('2026-01-01 10:00:00', substr((string) $row->updated_at, 0, 19), 'An unchanged order was written to.');
        Http::assertSentCount(1);
    }

    /** @test */
    public function an_awb_emx_does_not_know_writes_nothing(): void
    {
        $order = $this->order();
        $this->fakeTracker([$order->tracking_number => []]);

        $this->track([$order])->assertExitCode(0);

        $this->assertSame('---', $this->row($order->id)->delivery_status);
    }

    /** @test */
    public function a_failed_lookup_does_not_stop_the_others(): void
    {
        $fine = $this->order();
        // Newer, so looked up first: the failure comes before the good one.
        $broken = $this->order();
        $this->fakeTracker([
            $broken->tracking_number => 500,
            $fine->tracking_number   => $this->delivered(),
        ]);

        $this->track([$fine, $broken])->assertExitCode(0);

        $this->assertSame('---', $this->row($broken->id)->delivery_status);
        $this->assertSame('POD', $this->row($fine->id)->delivery_status);
        Http::assertSentCount(2);
    }

    /** @test */
    public function a_tracker_answer_without_events_counts_as_a_failure_not_as_news(): void
    {
        $order = $this->order();
        Http::fake(['*' => Http::response(['success' => false, 'error' => 'Failed to fetch tracking details'], 200)]);

        $this->track([$order])->assertExitCode(0);

        $this->assertSame('---', $this->row($order->id)->delivery_status);
    }

    /** @test */
    public function it_stops_when_the_tracker_keeps_failing(): void
    {
        $orders = [$this->order(), $this->order(), $this->order()];
        Http::fake(['*' => Http::response(['success' => false], 500)]);

        $this->track($orders, ['--max-failures' => 2])->assertExitCode(1);

        Http::assertSentCount(2);
    }

    /** @test */
    public function orders_that_are_not_open_emx_parcels_are_never_looked_up(): void
    {
        $skipped = [
            $this->order(['tracking_number' => 0]),                                  // no AWB
            $this->order(['delivery_service_id' => $this->otherServiceId]),          // not EMX
            $this->order([], ['delivery_status' => 'POD']),                           // already delivered
            $this->order([], ['delivery_status' => 'RTO']),                           // already returned
            $this->order(['order_status' => 'cancelled']),
            $this->order(['order_status' => 'returned']),
            $this->order(['order_status' => 'tamara-p-canceled']),
            $this->order([], ['created_at' => now()->subDays(100)]),                  // older than --days
        ];
        Http::fake(['*' => Http::response($this->answer('x', $this->delivered()), 200)]);

        $this->track($skipped)->expectsOutputToContain('No open EMX parcels to track')->assertExitCode(0);

        Http::assertNothingSent();
        foreach ($skipped as $order) {
            $this->assertSame((string) $order->delivery_status, (string) $this->row($order->id)->delivery_status);
        }
    }

    /** @test */
    public function days_zero_reaches_old_parcels_too(): void
    {
        $old = $this->order([], ['created_at' => now()->subDays(100)]);
        $this->fakeTracker([$old->tracking_number => $this->delivered()]);

        $this->track([$old], ['--days' => 0])->assertExitCode(0);

        $this->assertSame('POD', $this->row($old->id)->delivery_status);
    }

    /** @test */
    public function a_dry_run_shows_the_change_and_writes_nothing(): void
    {
        $order = $this->order([], ['updated_at' => '2026-01-01 10:00:00']);
        $this->fakeTracker([$order->tracking_number => $this->delivered()]);

        $this->track([$order], ['--dry-run' => true])
            ->expectsOutputToContain('would set delivery_status --- -> POD')
            ->assertExitCode(0);

        $row = $this->row($order->id);
        $this->assertSame('---', $row->delivery_status);
        $this->assertNull($row->delivered_at);
        $this->assertNull($row->delivered_to);
        $this->assertSame('2026-01-01 10:00:00', substr((string) $row->updated_at, 0, 19));
    }

    /** @test */
    public function an_awb_edited_during_the_run_is_not_overwritten(): void
    {
        $order = $this->order();
        $newAwb = $this->newAwb();

        Http::fake(function () use ($order, $newAwb) {
            // Someone corrects the AWB while EMX is being asked about the old one.
            DB::table('orders')->where('id', $order->id)->update(['tracking_number' => $newAwb]);

            return Http::response($this->answer((string) $order->tracking_number, $this->delivered()), 200);
        });

        $this->track([$order])->assertExitCode(0);

        $row = $this->row($order->id);
        $this->assertSame($newAwb, (string) $row->tracking_number);
        $this->assertSame('---', $row->delivery_status);
    }

    /** @test */
    public function a_second_run_leaves_while_one_is_going(): void
    {
        $order = $this->order();
        Http::fake(['*' => Http::response($this->answer('x', $this->delivered()), 200)]);

        // The first run, on a connection of its own, as the scheduler's would be.
        config(['database.connections.emx_track_other' => config('database.connections.' . config('database.default'))]);
        $other = DB::connection('emx_track_other');
        $other->selectOne('SELECT pg_advisory_lock(?, ?)', [EmxTrackingService::LOCK_NAMESPACE, EmxTrackingService::LOCK_KEY]);

        try {
            $this->track([$order])->expectsOutputToContain('Another track:emx run is still going')->assertExitCode(0);

            Http::assertNothingSent();
            $this->assertSame('---', $this->row($order->id)->delivery_status);
        } finally {
            $other->selectOne('SELECT pg_advisory_unlock(?, ?)', [EmxTrackingService::LOCK_NAMESPACE, EmxTrackingService::LOCK_KEY]);
            DB::purge('emx_track_other');
        }
    }
}
