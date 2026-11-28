<?php

namespace Tests\Feature;

use App\Http\Controllers\EmxShipmentController;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Services\EmxShipmentService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * EMX bookings: the shared service and the endpoint v2 books through.
 *
 * The local .env points at the live EMX server, so every test blocks stray
 * HTTP - a test that forgot to fake a response fails instead of booking a
 * real courier pickup. Dispatch emails are faked for the same reason.
 *
 * Like the other feature tests here these run against the configured
 * database and remove the rows they create; RefreshDatabase would wipe the
 * developer's local copy of live data.
 */
class EmxShipmentTest extends TestCase
{
    private const KEY = 'test-bridge-key-0123456789abcdef';

    private Customer $customer;
    private Order $order;
    private Invoice $invoice;
    private int $emxId;
    private int $otherServiceId;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Bus::fake();

        $this->emxId = (int) DB::table('delivery_services')->where('name', 'EMX')->value('id');
        $this->otherServiceId = (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->value('id');
        $this->assertGreaterThan(0, $this->emxId, 'This database has no EMX delivery service to test against.');

        $tag = Str::random(8);

        $this->customer = Customer::create([
            'first_name' => 'EMX',
            'last_name'  => "Test {$tag}",
            'email'      => "emx-test-{$tag}@example.test",
            'phone'      => '0500000001',
            'whatsapp'   => '0500000002',
        ]);

        $this->order = Order::create([
            'customer_id'         => $this->customer->id,
            // order_id is a bigint (the website's order number); this range is
            // far above any real one, so a test row can never be mistaken for one.
            'order_id'            => 990000000000 + random_int(1, 99999999),
            'order_date'          => now(),
            'items'               => [],
            'total'               => 99,
            'currency'            => 'AED',
            'payment_method'      => 'cod',
            'delivery_service_id' => $this->emxId,
            'tracking_number'     => 0,   // the column's own "no AWB" value
        ]);

        $this->invoice = Invoice::create([
            'customer_id' => $this->customer->id,
            'order_id'    => $this->order->id,
            'status'      => 'Unpaid',
        ]);

        config(['services.emx_bridge.key' => self::KEY]);
    }

    protected function tearDown(): void
    {
        // Each guarded: a setUp that fails part-way must still not leave rows behind.
        if (isset($this->invoice)) {
            DB::table('invoices')->where('id', $this->invoice->id)->delete();
        }
        if (isset($this->order)) {
            DB::table('invoices')->where('order_id', $this->order->id)->delete();
            DB::table('orders')->where('id', $this->order->id)->delete();
        }
        if (isset($this->customer)) {
            DB::table('customers')->where('id', $this->customer->id)->delete();
        }

        parent::tearDown();
    }

    private function service(): EmxShipmentService
    {
        return app(EmxShipmentService::class);
    }

    private function fakeEmx(array $body = ['awbNumber' => '1234567890123'], int $status = 200): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
    }

    /** The order's AWB as stored, or null when it has none (the column holds 0). */
    private function awb(): ?string
    {
        $v = Order::whereKey($this->order->id)->value('tracking_number');

        return EmxShipmentService::hasAwb($v) ? (string) $v : null;
    }

    // ---------------------------------------------------------------- service

    /** @test */
    public function it_books_the_order_and_saves_the_awb(): void
    {
        $this->fakeEmx();

        $result = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::CREATED, $result['status']);
        $this->assertSame('1234567890123', $result['awb']);
        $this->assertSame('1234567890123', $this->awb());
        Http::assertSentCount(1);
    }

    /** @test */
    public function the_request_carries_both_phone_numbers_the_box_and_the_cod_amount(): void
    {
        $this->fakeEmx();

        $this->service()->ship($this->order->id, 'Medium');

        Http::assertSent(function ($request) {
            $body = $request->data();

            return str_ends_with($request->url(), '/Shipments/create')
                && $body['consignee']['contact']['mobileNumber'] === '0500000002'
                && $body['consignee']['contact']['phoneNumber'] === '0500000001'
                && $body['dimensions']['length'] === 35
                && $body['isCod'] === true
                && (float) $body['coDAmount']['amount'] === 99.0
                && $body['referenceNumber1'] === $this->order->order_id;
        });
    }

    /** @test */
    public function a_prepaid_order_sends_no_cod_amount(): void
    {
        $this->order->update(['payment_method' => 'card']);
        $this->fakeEmx();

        $this->service()->ship($this->order->id);

        Http::assertSent(fn ($r) => $r->data()['isCod'] === false && $r->data()['coDAmount']['amount'] === '00.00');
    }

    /** @test */
    public function an_order_that_already_has_an_awb_is_never_booked_again(): void
    {
        $this->order->update(['tracking_number' => '9999999999']);

        $result = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::EXISTING, $result['status']);
        $this->assertSame('9999999999', $result['awb']);
        Http::assertNothingSent();
    }

    /** @test */
    public function a_zero_tracking_number_counts_as_no_shipment(): void
    {
        // InvoiceController::update() stores 0 when the field is left blank.
        $this->order->update(['tracking_number' => 0]);
        $this->fakeEmx();

        $result = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::CREATED, $result['status']);
    }

    /** @test */
    public function an_order_not_shipping_with_emx_is_left_alone(): void
    {
        $this->order->update(['delivery_service_id' => $this->otherServiceId]);

        $result = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::NOT_EMX, $result['status']);
        Http::assertNothingSent();
    }

    /** @test */
    public function a_dry_run_returns_the_request_and_sends_nothing(): void
    {
        $result = $this->service()->ship($this->order->id, 'Large', true);

        $this->assertSame(EmxShipmentService::DRY_RUN, $result['status']);
        $this->assertSame(75, $result['payload']['dimensions']['length']);
        $this->assertNull($this->awb());
        Http::assertNothingSent();
        Bus::assertNotDispatched(\App\Jobs\SendEmail::class);
    }

    /** @test */
    public function an_emx_error_saves_nothing(): void
    {
        $this->fakeEmx(['message' => 'bad address'], 400);

        $result = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::REJECTED, $result['status']);
        $this->assertNull($this->awb());
        Bus::assertNotDispatched(\App\Jobs\SendEmail::class);
    }

    /** @test */
    public function an_answer_without_a_usable_awb_is_reported_not_saved(): void
    {
        $this->fakeEmx(['awbNumber' => null]);

        $result = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::FAILED, $result['status']);
        $this->assertNull($this->awb());
        $this->assertStringContainsString('may already be booked', $result['message']);
    }

    /** @test */
    public function a_second_request_is_refused_while_the_first_is_booking(): void
    {
        /* Another app - or a double click - holding the order's lock, on a
           connection of its own, exactly as a parallel request would. */
        config(['database.connections.emx_other' => config('database.connections.' . config('database.default'))]);
        $other = DB::connection('emx_other');
        $other->selectOne('SELECT pg_advisory_lock(?, ?)', [EmxShipmentService::LOCK_NAMESPACE, $this->order->id]);

        try {
            $result = $this->service()->ship($this->order->id);

            $this->assertSame(EmxShipmentService::BUSY, $result['status']);
            Http::assertNothingSent();
        } finally {
            $other->selectOne('SELECT pg_advisory_unlock(?, ?)', [EmxShipmentService::LOCK_NAMESPACE, $this->order->id]);
            DB::purge('emx_other');
        }
    }

    /** @test */
    public function the_lock_is_released_so_the_order_can_be_booked_after_a_failure(): void
    {
        // One fake, answering in order: a second Http::fake() would sit behind
        // the first, and the retry would still be served the failure.
        Http::fake(['*' => Http::sequence()
            ->push(['message' => 'down'], 500)
            ->push(['awbNumber' => '5555555555'], 200)]);

        $first = $this->service()->ship($this->order->id);
        $retry = $this->service()->ship($this->order->id);

        $this->assertSame(EmxShipmentService::REJECTED, $first['status']);
        $this->assertSame(EmxShipmentService::CREATED, $retry['status'], 'The lock from the failed attempt was not released.');
        $this->assertSame('5555555555', $this->awb());
    }

    /** @test */
    public function an_awb_saved_by_someone_else_mid_booking_is_not_overwritten(): void
    {
        /* The second safety net: while our request is waiting on EMX, the
           order gets an AWB from elsewhere. Ours must not replace it. */
        $orderId = $this->order->id;
        Http::fake(function () use ($orderId) {
            DB::table('orders')->where('id', $orderId)->update(['tracking_number' => '7777777777']);

            return Http::response(['awbNumber' => '8888888888'], 200);
        });

        $this->service()->ship($orderId);

        $this->assertSame('7777777777', $this->awb());
    }

    // --------------------------------------------------------------- endpoint

    private function bridge(array $body = [], ?string $key = self::KEY)
    {
        $headers = $key === null ? [] : ['X-Roze-Emx-Key' => $key];

        return $this->postJson('/api/emx/shipments', $body + [
            'order_id'     => $this->order->id,
            'requested_by' => 'phpunit',
        ], $headers);
    }

    /** @test */
    public function the_endpoint_is_off_until_a_key_is_configured(): void
    {
        config(['services.emx_bridge.key' => '']);

        $this->bridge()->assertStatus(503);
        Http::assertNothingSent();
    }

    /** @test */
    public function the_endpoint_refuses_a_missing_or_wrong_key(): void
    {
        $this->bridge([], null)->assertStatus(401);
        $this->bridge([], 'wrong-key')->assertStatus(401);
        Http::assertNothingSent();
    }

    /** @test */
    public function the_endpoint_will_not_ship_an_order_without_an_invoice(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->delete();

        $this->bridge()->assertStatus(422)->assertJson(['status' => 'no_invoice']);
        Http::assertNothingSent();
    }

    /** @test */
    public function the_endpoint_will_not_ship_a_cancelled_or_returned_invoice(): void
    {
        foreach (['Cancelled', 'Returned'] as $status) {
            $this->invoice->update(['status' => $status]);
            $this->bridge()->assertStatus(422)->assertJson(['status' => 'invoice_closed']);
        }
        Http::assertNothingSent();
    }

    /** @test */
    public function the_endpoint_will_not_book_an_old_invoice_but_will_still_dry_run_it(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update([
            'converted_to_invoice_at' => now()->subDays(EmxShipmentController::MAX_AGE_DAYS + 1),
        ]);

        $this->bridge()->assertStatus(422)->assertJson(['status' => 'too_old']);
        $this->bridge(['dry_run' => true])->assertOk()->assertJson(['status' => 'dry_run']);

        Http::assertNothingSent();
    }

    /** @test */
    public function an_invoice_inside_the_age_limit_can_be_booked(): void
    {
        DB::table('invoices')->where('id', $this->invoice->id)->update([
            'converted_to_invoice_at' => now()->subDays(EmxShipmentController::MAX_AGE_DAYS - 1),
        ]);
        $this->fakeEmx();

        $this->bridge()->assertOk()->assertJson(['status' => 'created']);
    }

    /** @test */
    public function the_endpoint_validates_its_input(): void
    {
        $this->postJson('/api/emx/shipments', ['order_id' => 'x'], ['X-Roze-Emx-Key' => self::KEY])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order_id', 'requested_by']);

        $this->bridge(['box_dimension' => 'Huge'])->assertStatus(422)->assertJsonValidationErrors(['box_dimension']);
    }

    /** @test */
    public function the_endpoint_dry_run_sends_nothing(): void
    {
        $this->bridge(['dry_run' => true])
            ->assertOk()
            ->assertJson(['status' => 'dry_run'])
            ->assertJsonStructure(['payload' => ['consignee', 'dimensions']]);

        Http::assertNothingSent();
        $this->assertNull($this->awb());
    }

    /** @test */
    public function the_endpoint_books_and_returns_the_awb(): void
    {
        $this->fakeEmx(['awbNumber' => '4444444444']);

        $this->bridge(['box_dimension' => 'Small'])
            ->assertOk()
            ->assertJson(['status' => 'created', 'awb' => '4444444444']);

        $this->assertSame('4444444444', $this->awb());
    }

    /** @test */
    public function the_endpoint_never_books_twice(): void
    {
        $this->fakeEmx(['awbNumber' => '3333333333']);

        $this->bridge()->assertJson(['status' => 'created']);
        $this->bridge()->assertJson(['status' => 'existing', 'awb' => '3333333333']);

        Http::assertSentCount(1);
    }
}
