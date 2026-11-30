<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\Setting;
use App\Models\WpProductMap;
use App\Models\WpProductMapItem;
use App\Services\StockSyncService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 3 of the v2 bridge: Revert to processing, Delete order, Delete invoice, part payments and Delete payment must
 * give the SAME database result through v2 as through the old screens (and, for Delete payment, the old app's API -
 * it has no screen). Same method as V2BridgePhase2Test: twin orders made by the old Create route, the old request on
 * one through the existing route, v2's on the other through /api/v2, then every row compared - including what the
 * old actions leave BEHIND (addresses, stock movements, payment rows), which v2 must leave behind the same way.
 *
 * Runs against the configured database and removes what it creates (no RefreshDatabase). Outgoing HTTP is blocked and
 * jobs are faked. Stock moves only on a throw-away inventory item mapped to a made-up website product id.
 */
class V2BridgePhase3Test extends TestCase
{
    private const KEY = 'test-v2-bridge-key-0123456789abcdef';
    private const HEADERS = ['X-Roze-Emx-Key' => self::KEY, 'X-Roze-Requested-By' => 'phpunit <test@v2>'];

    private string $phone;
    private string $wpId;
    private ?int $itemId = null;
    private ?string $syncSetting = null;
    private array $orderIds = [];
    private array $invoiceIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Bus::fake();
        config(['services.emx_bridge.key' => self::KEY]);
        $this->phone = '0597' . random_int(100000, 999999);
        $this->wpId = '96' . random_int(1000000, 9999999);
    }

    protected function tearDown(): void
    {
        $customerIds = DB::table('customers')->where('phone', $this->phone)->pluck('id')->all();
        $orderIds = array_unique(array_merge($this->orderIds, DB::table('orders')->whereIn('customer_id', $customerIds)->pluck('id')->all()));
        $invoiceIds = array_unique(array_merge($this->invoiceIds, DB::table('invoices')->whereIn('order_id', $orderIds)->pluck('id')->all()));
        DB::table('payments')->whereIn('invoice_id', $invoiceIds)->orWhereIn('order_id', $orderIds)->delete();
        DB::table('stock_ledgers')->where('source_type', StockSyncService::SOURCE_TYPE)->whereIn('source_id', $invoiceIds)->delete();
        DB::table('invoices')->whereIn('id', $invoiceIds)->delete();
        DB::table('shipping_addresses')->whereIn('customer_id', $customerIds)->delete();
        DB::table('billing_addresses')->whereIn('customer_id', $customerIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
        DB::table('customers')->whereIn('id', $customerIds)->delete();
        if ($this->itemId) {
            DB::table('stock_ledgers')->where('product_id', $this->itemId)->delete();
            DB::table('inventory_stocks')->where('product_id', $this->itemId)->delete();
            $mapIds = DB::table('wp_product_maps')->where('wp_product_id', $this->wpId)->pluck('id');
            DB::table('wp_product_map_items')->whereIn('wp_product_map_id', $mapIds)->delete();
            DB::table('wp_product_maps')->whereIn('id', $mapIds)->delete();
            DB::table('inventory_items')->where('id', $this->itemId)->delete();
        }
        if ($this->syncSetting !== null) {
            Setting::put(StockSyncService::STOCK_SYNC_SETTING, $this->syncSetting);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------ fixtures

    private function orderPayload(array $over = []): array
    {
        return array_replace_recursive([
            'customer' => ['first_name' => 'Bridge', 'last_name' => 'Phase3', 'email' => 'bridge-phase3@example.test',
                'phone' => $this->phone, 'whatsapp' => $this->phone],
            'shipping_address' => ['address_1' => 'Villa 9, Street 4', 'city' => 'Dubai', 'country' => 'AE'],
            'billing_address' => ['address_1' => 'Villa 9, Street 4', 'city' => 'Dubai', 'country' => 'AE'],
            'user_id' => 1, 'username' => 'admin_rozeskin', 'order_id' => 0, 'order_status' => 'processing', 'currency' => 'AED',
            'order_date' => '2026-11-30 11:00:00', 'shipping_charges' => 0, 'discount' => 0, 'total' => 99,
            'payment_method' => 'COD', 'payment_method_title' => 'Cash on delivery', 'shipping_method' => 'Standard',
            'items' => [['item' => 'Bridge phase 3 product (unmapped)', 'product_id' => null, 'quantity' => 1, 'rate' => 99,
                'tax' => 0, 'total' => 99, 'bundle_note' => null]],
            'business_source_id' => (int) DB::table('business_sources')->where('name', 'Whatsapp')->value('id'),
            'delivery_service_id' => (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->orderBy('id')->value('id'),
            'special_instructions' => 'Phase 3',
        ], $over);
    }

    private function twinOrders(int $count = 2, array $over = []): array
    {
        $before = DB::table('orders')->max('id');
        for ($i = 0; $i < $count; $i++) {
            $this->postJson('/api/orders', $this->orderPayload($over))->assertOk();
        }
        $ids = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('customers.phone', $this->phone)->where('orders.id', '>', $before)->orderBy('orders.id')->pluck('orders.id')->all();
        $this->assertCount($count, $ids);
        $this->orderIds = array_merge($this->orderIds, $ids);

        return $ids;
    }

    private function convert(int $orderId): int
    {
        $o = Order::find($orderId);
        $this->postJson('/api/invoices', [
            'order_id' => $orderId, 'customer_id' => $o->customer_id, 'business_source_id' => $o->business_source_id,
            'delivery_service_id' => $o->delivery_service_id, 'tracking_number' => null, 'status' => 'Unpaid',
            'discount' => $o->discount, 'total' => $o->total, 'box_dimension' => 'Small',
            'shipping_address' => ['address_1' => 'Villa 9, Street 4', 'city' => 'Dubai', 'country' => 'AE'],
            'billing_address' => ['address_1' => 'Villa 9, Street 4', 'city' => 'Dubai', 'country' => 'AE'],
        ])->assertOk();
        $id = (int) DB::table('invoices')->where('order_id', $orderId)->orderByDesc('id')->value('id');
        $this->invoiceIds[] = $id;

        return $id;
    }

    private function stockMappedLine(int $qty): array
    {
        $this->syncSetting = (string) Setting::get(StockSyncService::STOCK_SYNC_SETTING, '0');
        Setting::put(StockSyncService::STOCK_SYNC_SETTING, '1');
        $item = InventoryItem::create(['sku' => 'V2P3-' . $this->wpId, 'name' => 'v2 phase 3 test item ' . $this->wpId]);
        $this->itemId = $item->id;
        $map = WpProductMap::create(['wp_product_id' => $this->wpId, 'wp_name' => 'v2 phase 3 test product', 'skip_stock' => false]);
        WpProductMapItem::create(['wp_product_map_id' => $map->id, 'inventory_item_id' => $item->id, 'qty' => 1]);

        return ['item' => 'v2 phase 3 test product', 'product_id' => $this->wpId, 'quantity' => $qty, 'rate' => 50,
            'tax' => 0, 'total' => 50 * $qty, 'bundle_note' => null];
    }

    private function row(string $table, int $id, array $ignore = []): array
    {
        $r = (array) DB::table($table)->where('id', $id)->first();
        $this->assertNotEmpty($r, "no {$table} row {$id}");

        return array_diff_key($r, array_flip(array_merge(['id', 'created_at', 'updated_at'], $ignore)));
    }

    private function ledger(int $invoiceId): array
    {
        return array_map(
            fn ($r) => array_diff_key((array) $r, array_flip(['id', 'source_id', 'reference', 'balance_after', 'created_at', 'updated_at'])),
            DB::table('stock_ledgers')->where('source_type', StockSyncService::SOURCE_TYPE)->where('source_id', $invoiceId)->orderBy('id')->get()->all()
        );
    }

    private function addresses(int $orderId): array
    {
        $out = [];
        foreach (['shipping_addresses', 'billing_addresses'] as $t) {
            $out[$t] = array_map(fn ($r) => array_diff_key((array) $r, array_flip(['id', 'order_id', 'created_at', 'updated_at'])),
                DB::table($t)->where('order_id', $orderId)->orderBy('id')->get()->all());
        }

        return $out;
    }

    private function stock(): int
    {
        return (int) DB::table('inventory_stocks')->where('product_id', $this->itemId)->value('sellable_qty');
    }

    /** What the old Record Payment dialog posts. */
    private function paymentPayload(int $invoiceId, float $amount, string $status): array
    {
        $inv = DB::table('invoices')->where('id', $invoiceId)->first();

        return ['invoice_id' => $invoiceId, 'order_id' => (int) $inv->order_id, 'customer_id' => (int) $inv->customer_id,
            'payment_mode_id' => (int) DB::table('payment_modes')->where('name', 'COD')->value('id'),
            'payment_reference' => 'Part from the driver', 'paid_amount' => $amount, 'status' => $status];
    }

    // ------------------------------------------------------------- revert

    /** @test */
    public function reverting_through_v2_matches_the_old_revert_dialog_stock_included(): void
    {
        $line = $this->stockMappedLine(2);
        [$a, $b] = $this->twinOrders(2, ['items' => [$line], 'total' => 100]);
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];
        $this->assertSame(-4, $this->stock(), 'the conversions did not deduct');

        // components/Order/RevertToProcessing.vue: the store reference and the order's invoice
        $revert = fn ($o, $i) => ['order_id' => (string) Order::find($o)->order_id, 'invoice_id' => $i];
        $this->postJson('/api/revert-order-to-processing', $revert($a, $ia))->assertOk()->assertJson(['success' => true, 'restocked' => 1]);
        $this->postJson('/api/v2/revert-order-to-processing', $revert($b, $ib), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => $b, 'order_status' => 'processing', 'invoice_removed' => $ib, 'restocked' => 1]);

        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs');
        $this->assertSame(0, DB::table('invoices')->whereIn('id', [$ia, $ib])->count(), 'an invoice was left');
        $this->assertSame($this->ledger($ia), $this->ledger($ib), 'stock movements differ');
        $this->assertSame(['sale', 'sales_invoice_cancel'], array_column($this->ledger($ib), 'movement_type'));
        $this->assertSame(0, $this->stock(), 'the stock did not all come back');
    }

    /** @test */
    public function reverting_a_cancelled_order_without_invoice_through_v2_matches_the_old_screen(): void
    {
        $refA = (string) random_int(700000000, 749999999);
        $refB = (string) random_int(750000000, 799999999);
        $this->postJson('/api/orders', $this->orderPayload(['order_id' => $refA]))->assertOk();
        $this->postJson('/api/orders', $this->orderPayload(['order_id' => $refB]))->assertOk();
        $a = (int) DB::table('orders')->where('order_id', $refA)->value('id');
        $b = (int) DB::table('orders')->where('order_id', $refB)->value('id');
        $this->orderIds = array_merge($this->orderIds, [$a, $b]);
        $this->postJson('/api/cancel-order', ['cancel_reason' => 'Wrong number', 'order_id' => $refA])->assertOk();
        $this->postJson('/api/cancel-order', ['cancel_reason' => 'Wrong number', 'order_id' => $refB])->assertOk();

        $this->postJson('/api/revert-order-to-processing', ['order_id' => $refA, 'invoice_id' => null])->assertOk();
        $this->postJson('/api/v2/revert-order-to-processing', ['order_id' => $refB, 'invoice_id' => null], self::HEADERS)
            ->assertOk()->assertJson(['ok' => true, 'order_id' => $b, 'order_status' => 'processing', 'invoice_removed' => null]);

        $this->assertSame($this->row('orders', $a, ['order_id']), $this->row('orders', $b, ['order_id']));
        $this->assertNull(DB::table('orders')->where('id', $b)->value('cancel_reason'), 'the reason was not cleared');
    }

    /** @test */
    public function a_revert_the_old_app_refuses_is_refused_to_v2_and_changes_nothing(): void
    {
        // An invoice with a payment recorded: the old action refuses (422) - payments first
        [$a] = $this->twinOrders(1);
        $ia = $this->convert($a);
        $this->postJson('/api/payments', $this->paymentPayload($ia, 40, 'Unpaid'))->assertStatus(201);
        $before = [$this->row('orders', $a), $this->row('invoices', $ia)];

        $this->postJson('/api/v2/revert-order-to-processing', ['order_id' => (string) Order::find($a)->order_id, 'invoice_id' => $ia], self::HEADERS)
            ->assertStatus(422)
            ->assertJson(['ok' => false])
            ->assertJsonFragment(['message' => 'This invoice already has payments recorded. Remove those payments before moving the order back to processing.']);

        $this->assertSame($before, [$this->row('orders', $a), $this->row('invoices', $ia)]);
    }

    // -------------------------------------------------------- delete order

    /** @test */
    public function deleting_an_order_through_v2_matches_the_old_delete_and_leaves_the_same_behind(): void
    {
        [$a, $b] = $this->twinOrders();
        $left = [$this->addresses($a), $this->addresses($b)];
        $this->assertNotEmpty($left[0]['shipping_addresses']);

        $this->deleteJson("/api/orders/{$a}")->assertNoContent();
        $this->deleteJson("/api/v2/orders/{$b}", [], self::HEADERS)->assertOk()->assertJson(['ok' => true, 'order_id' => $b]);

        $this->assertSame(0, DB::table('orders')->whereIn('id', [$a, $b])->count());
        // The old destroy deletes the order row only: its frozen addresses stay (orphaned) - the same for both
        $this->assertSame($left[0], $this->addresses($a));
        $this->assertSame($left[1], $this->addresses($b));
        $this->assertSame($this->addresses($a), $this->addresses($b));
        $this->assertSame(1, DB::table('customers')->where('phone', $this->phone)->count(), 'the customer went too');
    }

    /** @test */
    public function deleting_an_unknown_order_is_reported_to_v2_as_not_done(): void
    {
        // The old destroy answers an unknown id with HTTP 200 and the body "500"; v2 must not read that as done
        $this->deleteJson('/api/orders/999999999')->assertOk()->assertSee('500');
        $this->deleteJson('/api/v2/orders/999999999', [], self::HEADERS)->assertStatus(404)->assertJson(['ok' => false]);
    }

    // ------------------------------------------------------ delete invoice

    /** @test */
    public function deleting_an_invoice_through_v2_matches_the_old_delete_stock_and_order_left_as_they_are(): void
    {
        $line = $this->stockMappedLine(3);
        [$a, $b] = $this->twinOrders(2, ['items' => [$line], 'total' => 150]);
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];

        // The invoice list's Delete (components/Order/Delete.vue with endpoint "invoices")
        $this->deleteJson("/api/invoices/{$ia}")->assertOk();
        $this->deleteJson("/api/v2/invoices/{$ib}", [], self::HEADERS)->assertOk()->assertJson(['ok' => true, 'invoice_id' => $ib]);

        $this->assertSame(0, DB::table('invoices')->whereIn('id', [$ia, $ib])->count());
        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs');
        // What the old delete leaves: the order stays Completed and the stock it took stays taken
        $this->assertSame('completed', DB::table('orders')->where('id', $b)->value('order_status'));
        $this->assertSame($this->ledger($ia), $this->ledger($ib));
        $this->assertSame(['sale'], array_column($this->ledger($ib), 'movement_type'), 'the old delete does not return stock');
        $this->assertSame(-6, $this->stock());
    }

    /** @test */
    public function after_an_invoice_is_deleted_converting_again_takes_the_stock_a_second_time(): void
    {
        // A finding about the OLD app, pinned so it is not forgotten: deleting an invoice (instead of Revert) and
        // converting again deducts the order's stock twice. v2 does exactly what the old app does.
        $line = $this->stockMappedLine(1);
        [$a] = $this->twinOrders(1, ['items' => [$line], 'total' => 50]);
        $this->convert($a);
        $this->deleteJson('/api/v2/invoices/' . DB::table('invoices')->where('order_id', $a)->value('id'), [], self::HEADERS)->assertOk();
        $this->convert($a);

        $this->assertSame(-2, $this->stock(), 'one unit sold, two taken');
    }

    // ---------------------------------------------------------- payments

    /** @test */
    public function a_part_payment_through_v2_is_saved_like_the_old_record_payment_dialog(): void
    {
        [$a, $b] = $this->twinOrders();
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];

        // 40 of 99: the dialog sends Unpaid (not the whole remaining amount), then 59 more: Paid
        foreach ([[40, 'Unpaid'], [59, 'Paid']] as [$amount, $status]) {
            $this->postJson('/api/payments', $this->paymentPayload($ia, $amount, $status))->assertStatus(201);
            $this->postJson('/api/v2/payments', $this->paymentPayload($ib, $amount, $status), self::HEADERS)
                ->assertOk()->assertJson(['ok' => true, 'status' => $status]);
            $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
        }
        $rows = fn ($i) => array_map(fn ($r) => array_diff_key((array) $r, array_flip(['id', 'invoice_id', 'order_id', 'created_at', 'updated_at'])),
            DB::table('payments')->where('invoice_id', $i)->orderBy('id')->get()->all());
        $this->assertSame($rows($ia), $rows($ib));
        $this->assertCount(2, $rows($ib));
    }

    /** @test */
    public function deleting_a_payment_through_v2_matches_the_old_api_and_leaves_the_status_as_it_was(): void
    {
        [$a, $b] = $this->twinOrders();
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];
        $this->postJson('/api/payments', $this->paymentPayload($ia, 99, 'Paid'))->assertStatus(201);
        $this->postJson('/api/payments', $this->paymentPayload($ib, 99, 'Paid'))->assertStatus(201);
        $pa = (int) DB::table('payments')->where('invoice_id', $ia)->value('id');
        $pb = (int) DB::table('payments')->where('invoice_id', $ib)->value('id');

        // DELETE /api/payments/{id} (PaymentController@destroy) - the old app has no screen for it
        $this->deleteJson("/api/payments/{$pa}")->assertOk();
        $this->deleteJson("/api/v2/payments/{$pb}", [], self::HEADERS)->assertOk()->assertJson(['ok' => true, 'payment_id' => $pb]);

        $this->assertSame(0, DB::table('payments')->whereIn('id', [$pa, $pb])->count());
        // The old action deletes the row only: the invoice stays Paid (v2 then sends Mark unpaid as a second request)
        $this->assertSame('Paid', DB::table('invoices')->where('id', $ib)->value('status'));
        $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
    }

    // ------------------------------------------------------------- access

    /** @test */
    public function the_phase_3_routes_refuse_without_the_key_or_a_name_and_remove_nothing(): void
    {
        [$a, $b] = $this->twinOrders();
        $ia = $this->convert($a);
        $this->postJson('/api/payments', $this->paymentPayload($ia, 10, 'Unpaid'))->assertStatus(201);
        $pa = (int) DB::table('payments')->where('invoice_id', $ia)->value('id');
        $before = [$this->row('orders', $a), $this->row('orders', $b), $this->row('invoices', $ia), $this->row('payments', $pa)];

        $calls = [
            ['postJson', '/api/v2/revert-order-to-processing', ['order_id' => (string) Order::find($a)->order_id, 'invoice_id' => $ia]],
            ['deleteJson', "/api/v2/orders/{$b}", []],
            ['deleteJson', "/api/v2/invoices/{$ia}", []],
            ['deleteJson', "/api/v2/payments/{$pa}", []],
        ];
        foreach ($calls as [$method, $url, $body]) {
            $this->{$method}($url, $body)->assertStatus(401);
            $this->{$method}($url, $body, ['X-Roze-Emx-Key' => 'wrong', 'X-Roze-Requested-By' => 'x'])->assertStatus(401);
            $this->{$method}($url, $body, ['X-Roze-Emx-Key' => self::KEY])->assertStatus(422);
        }
        config(['services.emx_bridge.key' => '']);
        foreach ($calls as [$method, $url, $body]) {
            $this->{$method}($url, $body, self::HEADERS)->assertStatus(503);
        }

        $this->assertSame($before, [$this->row('orders', $a), $this->row('orders', $b), $this->row('invoices', $ia), $this->row('payments', $pa)]);
    }
}
