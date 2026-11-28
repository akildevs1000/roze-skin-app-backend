<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The v2 panel's routes must give the SAME database result as the old app's.
 *
 * Each test sends one payload down the existing route the old screens and the
 * website use, and the identical payload down the v2 route, then compares the
 * rows written - every column except ids and timestamps. If the bridge ever
 * changes what gets saved, these fail.
 *
 * Runs against the configured database and removes what it creates (no
 * RefreshDatabase: that would wipe the local copy of live data). Outgoing HTTP
 * is blocked and jobs are faked, so no EMX booking, WhatsApp or email leaves.
 * Items use a product with no stock mapping, so no stock moves.
 */
class V2BridgeTest extends TestCase
{
    private const KEY = 'test-v2-bridge-key-0123456789abcdef';
    private const HEADERS = ['X-Roze-Emx-Key' => self::KEY, 'X-Roze-Requested-By' => 'phpunit <test@v2>'];

    private string $phone;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Bus::fake();
        config(['services.emx_bridge.key' => self::KEY]);
        $this->phone = '0599' . random_int(100000, 999999);
    }

    protected function tearDown(): void
    {
        $customerIds = DB::table('customers')->where('phone', $this->phone)->pluck('id');
        $orderIds = DB::table('orders')->whereIn('customer_id', $customerIds)->pluck('id');
        DB::table('invoices')->whereIn('order_id', $orderIds)->delete();
        DB::table('shipping_addresses')->whereIn('customer_id', $customerIds)->delete();
        DB::table('billing_addresses')->whereIn('customer_id', $customerIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
        DB::table('customers')->whereIn('id', $customerIds)->delete();

        parent::tearDown();
    }

    /** What the old Create Order screen posts. */
    private function orderPayload(array $over = []): array
    {
        return array_replace_recursive([
            'customer' => [
                'first_name' => 'Bridge', 'last_name' => 'Test', 'email' => 'bridge-test@example.test',
                'phone' => $this->phone, 'whatsapp' => $this->phone,
            ],
            'shipping_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
            'billing_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
            'user_id' => 1, 'username' => 'admin_rozeskin',
            'order_id' => 0, 'order_status' => 'processing', 'currency' => 'AED',
            'order_date' => '2026-11-28 10:15:00',
            'shipping_charges' => 0, 'discount' => 5, 'total' => 94,
            'payment_method' => 'COD', 'payment_method_title' => 'Cash on delivery', 'shipping_method' => 'Standard',
            'items' => [[
                'item' => 'Bridge test product (unmapped)', 'product_id' => null,
                'quantity' => 1, 'rate' => 99, 'tax' => 0, 'total' => 99, 'bundle_note' => null,
            ]],
            'business_source_id' => (int) DB::table('business_sources')->where('name', 'Whatsapp')->value('id'),
            // orders.delivery_service_id is NOT NULL; left empty, the old route logs the failure and still answers 200
            'delivery_service_id' => (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->value('id'),
            'special_instructions' => 'Call before delivery',
        ], $over);
    }

    /** Every column of a row except the ones that are different by nature. */
    private function row(string $table, int $id, array $ignore = []): array
    {
        $r = (array) DB::table($table)->where('id', $id)->first();

        return array_diff_key($r, array_flip(array_merge(['id', 'created_at', 'updated_at'], $ignore)));
    }

    private function newOrderIdsFor(int $count): array
    {
        $ids = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('customers.phone', $this->phone)->orderBy('orders.id')->pluck('orders.id')->all();
        $this->assertCount($count, $ids);

        return $ids;
    }

    // ------------------------------------------------------------------ orders

    /** @test */
    public function an_order_made_through_v2_is_saved_exactly_like_one_made_in_the_old_app(): void
    {
        $this->postJson('/api/orders', $this->orderPayload())->assertOk();
        $res = $this->postJson('/api/v2/orders', $this->orderPayload(), self::HEADERS)->assertOk();

        [$old, $new] = $this->newOrderIdsFor(2);
        $res->assertJson(['ok' => true, 'order_id' => $new]);

        $this->assertSame($this->row('orders', $old), $this->row('orders', $new), 'orders row differs');

        foreach (['shipping_addresses', 'billing_addresses'] as $t) {
            $a = DB::table($t)->where('order_id', $old)->value('id');
            $b = DB::table($t)->where('order_id', $new)->value('id');
            $this->assertNotNull($b, "no {$t} row for the v2 order");
            $this->assertSame($this->row($t, $a, ['order_id']), $this->row($t, $b, ['order_id']), "{$t} row differs");
        }
    }

    /** @test */
    public function the_customer_is_sent_the_same_order_received_messages(): void
    {
        $this->postJson('/api/orders', $this->orderPayload())->assertOk();
        $oldJobs = count(Bus::dispatched(\App\Jobs\SendEmail::class)) + count(Bus::dispatched(\App\Jobs\WhastappSender::class));

        $this->postJson('/api/v2/orders', $this->orderPayload(), self::HEADERS)->assertOk();
        $allJobs = count(Bus::dispatched(\App\Jobs\SendEmail::class)) + count(Bus::dispatched(\App\Jobs\WhastappSender::class));

        $this->assertSame($oldJobs * 2, $allJobs, 'v2 order did not queue the same notifications as the old app');
    }

    /** @test */
    public function a_bundle_line_keeps_its_note_through_v2(): void
    {
        $note = json_encode([['name' => 'Rice Facial Cleanser', 'qty' => 2], ['name' => 'Lip balm', 'qty' => 1]]);
        $payload = $this->orderPayload(['items' => [[
            'item' => 'Choose 3 Roze Skincare Products for 99 AED', 'product_id' => null,
            'quantity' => 1, 'rate' => 99, 'tax' => 0, 'total' => 99, 'bundle_note' => $note,
        ]]]);

        $this->postJson('/api/orders', $payload)->assertOk();
        $this->postJson('/api/v2/orders', $payload, self::HEADERS)->assertOk();
        [$old, $new] = $this->newOrderIdsFor(2);

        $items = fn ($id) => json_decode(DB::table('orders')->where('id', $id)->value('items'), true);
        $this->assertSame($items($old), $items($new));
        $this->assertSame($note, $items($new)[0]['bundle_note']);
    }

    /** @test */
    public function v2_is_told_plainly_when_an_order_is_not_saved(): void
    {
        // Missing customer name: the old route's own validation refuses it
        $bad = $this->orderPayload();
        unset($bad['customer']['first_name']);

        $this->postJson('/api/v2/orders', $bad, self::HEADERS)
            ->assertStatus(422)
            ->assertJson(['ok' => false])
            ->assertJsonStructure(['errors' => ['customer.first_name']]);

        $this->assertSame(0, Order::whereHas('customer', fn ($q) => $q->where('phone', $this->phone))->count());
    }

    /** @test */
    public function a_failure_the_old_route_reports_as_success_is_reported_to_v2_as_a_failure(): void
    {
        // An empty courier breaks a NOT NULL column. The old route catches the exception, logs it and answers 200
        // with no body - the old screen then says "Record has been inserted". v2 must not be told the same.
        $payload = $this->orderPayload(['delivery_service_id' => null]);

        $this->postJson('/api/orders', $payload)->assertOk();   // the existing behaviour, unchanged
        $this->postJson('/api/v2/orders', $payload, self::HEADERS)
            ->assertStatus(500)
            ->assertJson(['ok' => false]);

        $this->assertSame(0, DB::table('customers')->join('orders', 'orders.customer_id', '=', 'customers.id')
            ->where('customers.phone', $this->phone)->count(), 'something was saved');
    }

    // ---------------------------------------------------------------- invoices

    /** What the old Convert to Invoice dialog posts. */
    private function invoicePayload(int $orderId, array $over = []): array
    {
        $order = Order::find($orderId);

        return array_replace([
            'order_id' => $orderId, 'customer_id' => $order->customer_id,
            'business_source_id' => $order->business_source_id, 'delivery_service_id' => $order->delivery_service_id,
            'tracking_number' => null, 'status' => 'Unpaid', 'discount' => $order->discount, 'total' => $order->total,
            'box_dimension' => 'Small',
            'shipping_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
            'billing_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
        ], $over);
    }

    /** @test */
    public function converting_through_v2_gives_the_same_invoice_and_order_as_the_old_app(): void
    {
        $nonEmx = (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->value('id');
        $this->postJson('/api/orders', $this->orderPayload(['delivery_service_id' => $nonEmx]))->assertOk();
        $this->postJson('/api/orders', $this->orderPayload(['delivery_service_id' => $nonEmx]))->assertOk();
        [$a, $b] = $this->newOrderIdsFor(2);

        $this->postJson('/api/invoices', $this->invoicePayload($a))->assertOk();
        $this->postJson('/api/v2/invoices', $this->invoicePayload($b), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => $b, 'awb' => null, 'label' => false]);

        $inv = fn ($o) => DB::table('invoices')->where('order_id', $o)->value('id');
        $this->assertNotNull($inv($b), 'no invoice for the v2 conversion');
        $this->assertSame(
            $this->row('invoices', $inv($a), ['order_id', 'converted_to_invoice_at']),
            $this->row('invoices', $inv($b), ['order_id', 'converted_to_invoice_at']),
            'invoices row differs'
        );
        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs after conversion');
        Http::assertNothingSent();
    }

    /** @test */
    public function converting_an_emx_order_through_v2_books_it_and_returns_the_awb(): void
    {
        $emx = (int) DB::table('delivery_services')->where('name', 'EMX')->value('id');
        $this->postJson('/api/orders', $this->orderPayload(['delivery_service_id' => $emx]))->assertOk();
        [$id] = $this->newOrderIdsFor(1);
        Http::fake(['*' => Http::response(['awbNumber' => '6666666666'], 200)]);

        $this->postJson('/api/v2/invoices', $this->invoicePayload($id), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'awb' => '6666666666', 'label' => true]);

        Http::assertSentCount(1);
    }

    // ------------------------------------------------------------------ access

    /** @test */
    public function the_v2_routes_refuse_without_the_key_or_a_name(): void
    {
        $this->postJson('/api/v2/orders', $this->orderPayload())->assertStatus(401);
        $this->postJson('/api/v2/orders', $this->orderPayload(), ['X-Roze-Emx-Key' => 'wrong', 'X-Roze-Requested-By' => 'x'])->assertStatus(401);
        $this->postJson('/api/v2/orders', $this->orderPayload(), ['X-Roze-Emx-Key' => self::KEY])->assertStatus(422);

        config(['services.emx_bridge.key' => '']);
        $this->postJson('/api/v2/orders', $this->orderPayload(), self::HEADERS)->assertStatus(503);

        $this->assertSame(0, DB::table('customers')->where('phone', $this->phone)->count(), 'a refused request still wrote');
    }

    /** @test */
    public function the_old_route_still_needs_no_key(): void
    {
        // The website and the old screens post here with no key; that must not change
        $this->postJson('/api/orders', $this->orderPayload())->assertOk();
        $this->newOrderIdsFor(1);
    }
}
