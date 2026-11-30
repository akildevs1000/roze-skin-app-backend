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
 * Phase 2 of the v2 bridge: Edit order, Edit invoice (and its Paid / Unpaid status), Record payment, Cancel and
 * Return must give the SAME database result through v2 as through the old screens.
 *
 * Each test makes two identical orders with the old app's own Create route, runs the old screen's request on the
 * first through the existing route and v2's request on the second through the /api/v2 route, then compares the
 * rows - every column except ids and timestamps: orders, invoices, payments, the order's frozen addresses, the
 * customer, and the stock ledger. The old screen's request is built the way the Nuxt dialog builds it (for Edit
 * order: the whole order as the list loaded it, sent back); v2's is the smaller one App\Support\OldApp builds -
 * only the fields the action's validation keeps. Same rows from both shows those extra fields never mattered.
 *
 * Runs against the configured database and removes what it creates (no RefreshDatabase: that would wipe the local
 * copy of live data). Outgoing HTTP is blocked and jobs are faked, so no EMX booking, WhatsApp or email leaves.
 * Stock is moved only on a throw-away inventory item mapped to a made-up website product id.
 */
class V2BridgePhase2Test extends TestCase
{
    private const KEY = 'test-v2-bridge-key-0123456789abcdef';
    private const HEADERS = ['X-Roze-Emx-Key' => self::KEY, 'X-Roze-Requested-By' => 'phpunit <test@v2>'];

    private string $phone;
    private string $wpId;
    private ?int $itemId = null;
    private ?string $syncSetting = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Bus::fake();
        config(['services.emx_bridge.key' => self::KEY]);
        $this->phone = '0598' . random_int(100000, 999999);
        $this->wpId = '97' . random_int(1000000, 9999999);
    }

    protected function tearDown(): void
    {
        $customerIds = DB::table('customers')->where('phone', $this->phone)->pluck('id');
        $orderIds = DB::table('orders')->whereIn('customer_id', $customerIds)->pluck('id');
        $invoiceIds = DB::table('invoices')->whereIn('order_id', $orderIds)->pluck('id');
        DB::table('payments')->whereIn('invoice_id', $invoiceIds)->delete();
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

    /** What the old Create Order screen posts (as in V2BridgeTest). */
    private function orderPayload(array $over = []): array
    {
        return array_replace_recursive([
            'customer' => [
                'first_name' => 'Bridge', 'last_name' => 'Phase2', 'email' => 'bridge-phase2@example.test',
                'phone' => $this->phone, 'whatsapp' => $this->phone,
            ],
            'shipping_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
            'billing_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
            'user_id' => 1, 'username' => 'admin_rozeskin',
            'order_id' => 0, 'order_status' => 'processing', 'currency' => 'AED',
            'order_date' => '2026-11-30 10:15:00',
            'shipping_charges' => 0, 'discount' => 0, 'total' => 99,
            'payment_method' => 'COD', 'payment_method_title' => 'Cash on delivery', 'shipping_method' => 'Standard',
            'items' => [[
                'item' => 'Bridge phase 2 product (unmapped)', 'product_id' => null,
                'quantity' => 1, 'rate' => 99, 'tax' => 0, 'total' => 99, 'bundle_note' => null,
            ]],
            'business_source_id' => (int) DB::table('business_sources')->where('name', 'Whatsapp')->value('id'),
            'delivery_service_id' => $this->nonEmx(),
            'special_instructions' => 'Call before delivery',
        ], $over);
    }

    private function nonEmx(): int
    {
        return (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->orderBy('id')->value('id');
    }

    /** Two (or more) identical orders made by the old Create route; their ids, oldest first. */
    private function twinOrders(int $count = 2, array $over = []): array
    {
        for ($i = 0; $i < $count; $i++) {
            $this->postJson('/api/orders', $this->orderPayload($over))->assertOk();
        }
        $ids = DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('customers.phone', $this->phone)->orderBy('orders.id')->pluck('orders.id')->all();
        $this->assertCount($count, $ids);

        return $ids;
    }

    /** Convert through the old app's own route (the old Convert dialog); returns the invoice id. */
    private function convert(int $orderId): int
    {
        $o = Order::find($orderId);
        $this->postJson('/api/invoices', [
            'order_id' => $orderId, 'customer_id' => $o->customer_id,
            'business_source_id' => $o->business_source_id, 'delivery_service_id' => $o->delivery_service_id,
            'tracking_number' => null, 'status' => 'Unpaid', 'discount' => $o->discount, 'total' => $o->total,
            'box_dimension' => 'Small',
            'shipping_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
            'billing_address' => ['address_1' => 'Villa 7, Street 12', 'city' => 'Dubai', 'country' => 'AE'],
        ])->assertOk();

        return (int) DB::table('invoices')->where('order_id', $orderId)->value('id');
    }

    /** A made-up website product mapped to a throw-away inventory item, with stock linking on. */
    private function stockMappedLine(int $qty = 2): array
    {
        $this->syncSetting = (string) Setting::get(StockSyncService::STOCK_SYNC_SETTING, '0');
        Setting::put(StockSyncService::STOCK_SYNC_SETTING, '1');
        $item = InventoryItem::create(['sku' => 'V2P2-' . $this->wpId, 'name' => 'v2 phase 2 test item ' . $this->wpId]);
        $this->itemId = $item->id;
        $map = WpProductMap::create(['wp_product_id' => $this->wpId, 'wp_name' => 'v2 phase 2 test product', 'skip_stock' => false]);
        WpProductMapItem::create(['wp_product_map_id' => $map->id, 'inventory_item_id' => $item->id, 'qty' => 1]);

        return ['item' => 'v2 phase 2 test product', 'product_id' => $this->wpId, 'quantity' => $qty, 'rate' => 50,
            'tax' => 0, 'total' => 50 * $qty, 'bundle_note' => null];
    }

    /** Every column of a row except the ones that are different by nature. */
    private function row(string $table, int $id, array $ignore = []): array
    {
        $r = (array) DB::table($table)->where('id', $id)->first();
        $this->assertNotEmpty($r, "no {$table} row {$id}");

        return array_diff_key($r, array_flip(array_merge(['id', 'created_at', 'updated_at'], $ignore)));
    }

    /** One order's frozen address rows (shipping, billing) without their ids. */
    private function frozenAddresses(int $orderId): array
    {
        $out = [];
        foreach (['shipping_addresses', 'billing_addresses'] as $t) {
            $out[$t] = array_map(fn ($r) => array_diff_key((array) $r, array_flip(['id', 'order_id', 'created_at', 'updated_at'])),
                DB::table($t)->where('order_id', $orderId)->orderBy('id')->get()->all());
        }

        return $out;
    }

    /** The customer's own rows: the customer and the current (not-per-order) addresses. */
    private function customerState(): array
    {
        $c = DB::table('customers')->where('phone', $this->phone)->first();
        $strip = fn ($rows) => array_map(fn ($r) => array_diff_key((array) $r, array_flip(['id', 'created_at', 'updated_at'])), $rows);

        return [
            'customer' => array_diff_key((array) $c, array_flip(['created_at', 'updated_at'])),
            'shipping' => $strip(DB::table('shipping_addresses')->where('customer_id', $c->id)->whereNull('order_id')->orderBy('id')->get()->all()),
            'billing' => $strip(DB::table('billing_addresses')->where('customer_id', $c->id)->whereNull('order_id')->orderBy('id')->get()->all()),
            'customers_with_phone' => DB::table('customers')->where('phone', $this->phone)->count(),
        ];
    }

    /** An invoice's stock movements, oldest first, without what differs by nature (ids, the invoice, running balance). */
    private function ledger(int $invoiceId): array
    {
        return array_map(
            fn ($r) => array_diff_key((array) $r, array_flip(['id', 'source_id', 'reference', 'balance_after', 'created_at', 'updated_at'])),
            DB::table('stock_ledgers')->where('source_type', StockSyncService::SOURCE_TYPE)->where('source_id', $invoiceId)->orderBy('id')->get()->all()
        );
    }

    // ------------------------------------------------------------- edit order

    /**
     * What the old Orders list's Edit dialog (frontend components/Order/Edit.vue) PUTs: the order exactly as the list
     * loaded it (GET /orders, with business_source, delivery_service and invoice), its frozen address or else the
     * customer's, no order_status, and the lines with bundle_note rebuilt - plus what the user changed.
     */
    private function oldEditPayload(int $orderId, array $changes, ?array $items = null): array
    {
        $item = json_decode(json_encode(Order::with(['business_source', 'delivery_service', 'invoice'])->find($orderId)), true);
        $payload = $item;
        unset($payload['order_status']);
        $payload['shipping_address'] = $item['shipping_address'] ?: $item['customer']['shipping_address'];
        $payload['billing_address'] = $item['billing_address'] ?: $item['customer']['billing_address'];
        $payload['items'] = array_map(fn ($it) => $it + ['bundle_note' => null], $items ?? $item['items']);

        return array_replace($payload, $changes);
    }

    /**
     * What v2 sends for the same edit (App\Support\OldApp::orderUpdatePayload): only the fields the old action's
     * validation keeps - the customer and addresses read back from the old tables as they are, the order's own
     * stored fields, and the edited ones.
     */
    private function v2EditPayload(int $orderId, array $changes, ?array $items = null): array
    {
        $o = DB::table('orders')->where('id', $orderId)->first();
        $c = DB::table('customers')->where('id', $o->customer_id)->first();
        $addr = function (string $table) use ($orderId, $c) {
            $a = DB::table($table)->where('order_id', $orderId)->orderByDesc('id')->first()
                ?: DB::table($table)->where('customer_id', $c->id)->whereNull('order_id')->first();
            $out = [];
            foreach (['address_1', 'address_2', 'city', 'state', 'postcode', 'country'] as $k) {
                $out[$k] = $a->$k ?? null;
            }

            return $out;
        };

        return array_replace([
            'customer' => ['first_name' => $c->first_name, 'last_name' => $c->last_name, 'email' => $c->email,
                'dob' => $c->dob, 'phone' => $c->phone, 'whatsapp' => $c->whatsapp],
            'shipping_address' => $addr('shipping_addresses'),
            'billing_address' => $addr('billing_addresses'),
            'user_id' => $o->user_id, 'username' => $o->username, 'email' => $o->email,
            'order_id' => (string) $o->order_id, 'currency' => $o->currency,
            'shipping_charges' => $o->shipping_charges, 'discount' => $o->discount, 'total' => $o->total,
            'payment_method' => $o->payment_method, 'payment_method_title' => $o->payment_method_title,
            'shipping_method' => $o->shipping_method,
            'items' => $items ?? json_decode($o->items, true),
            'business_source_id' => (int) $o->business_source_id, 'delivery_service_id' => (int) $o->delivery_service_id,
            'tracking_number' => (int) $o->tracking_number, 'paid_amount' => $o->paid_amount,
            'special_instructions' => $o->special_instructions,
        ], $changes);
    }

    /** @test */
    public function editing_an_order_through_v2_saves_it_exactly_like_the_old_edit_dialog(): void
    {
        [$a, $b] = $this->twinOrders();

        // The edit: a different courier, an AWB, a second line and a new quantity on the first, new shipping, notes
        $lines = fn ($id) => array_merge(
            [array_replace(json_decode(DB::table('orders')->where('id', $id)->value('items'), true)[0], ['quantity' => 2, 'tax' => 0, 'total' => 198])],
            [['item' => 'Second bridge line', 'product_id' => '49536', 'quantity' => 1, 'rate' => 24.75, 'tax' => 0, 'total' => 24.75, 'bundle_note' => null]],
        );
        $changes = [
            'delivery_service_id' => (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->orderByDesc('id')->value('id'),
            'tracking_number' => '4455667788', 'shipping_charges' => 10, 'total' => 232.75,
            'payment_method_title' => 'Card on delivery', 'special_instructions' => 'Leave at reception', 'order_id' => '0',
        ];
        $jobsBefore = count(Bus::dispatched(\App\Jobs\SendEmail::class)) + count(Bus::dispatched(\App\Jobs\WhastappSender::class));

        $this->putJson("/api/orders/{$a}", $this->oldEditPayload($a, $changes, $lines($a)))->assertOk();
        $customerAfterOld = $this->customerState();

        $this->putJson("/api/v2/orders/{$b}", $this->v2EditPayload($b, $changes, $lines($b)), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => $b, 'order_ref' => '0', 'message' => 'Order updated.']);

        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs');
        $this->assertSame(232.75, (float) DB::table('orders')->where('id', $b)->value('total'));
        $this->assertSame($this->frozenAddresses($a), $this->frozenAddresses($b), 'frozen addresses differ');
        $this->assertSame($customerAfterOld, $this->customerState(), 'the v2 edit changed the customer differently');
        Http::assertNothingSent();
        // Editing sends the customer nothing, in either app
        $this->assertSame($jobsBefore, count(Bus::dispatched(\App\Jobs\SendEmail::class)) + count(Bus::dispatched(\App\Jobs\WhastappSender::class)));
    }

    /** @test */
    public function an_untouched_edit_through_v2_writes_back_what_was_there(): void
    {
        [$a, $b] = $this->twinOrders();
        $before = $this->row('orders', $b);

        $this->putJson("/api/orders/{$a}", $this->oldEditPayload($a, []))->assertOk();
        $this->putJson("/api/v2/orders/{$b}", $this->v2EditPayload($b, []), self::HEADERS)->assertOk()->assertJson(['ok' => true]);

        $this->assertSame($this->row('orders', $a), $this->row('orders', $b));
        $this->assertSame($before, $this->row('orders', $b), 'saving without changes changed the order');
    }

    /** @test */
    public function an_edit_the_old_app_refuses_is_refused_to_v2_and_changes_nothing(): void
    {
        [$a] = $this->twinOrders(1);
        $before = $this->row('orders', $a);
        $bad = json_decode(DB::table('orders')->where('id', $a)->value('items'), true);
        $bad[0]['quantity'] = 0;   // items.*.quantity is min:1 in the old validation

        $this->putJson("/api/v2/orders/{$a}", $this->v2EditPayload($a, [], $bad), self::HEADERS)
            ->assertStatus(422)
            ->assertJson(['ok' => false])
            ->assertJsonStructure(['errors' => ['items.0.quantity']]);

        // An empty courier breaks a NOT NULL column: the old action throws, v2 is told it failed
        $this->putJson("/api/v2/orders/{$a}", $this->v2EditPayload($a, ['delivery_service_id' => null]), self::HEADERS)
            ->assertStatus(500)
            ->assertJson(['ok' => false]);

        $this->assertSame($before, $this->row('orders', $a), 'a refused edit still changed the order');
    }

    // ----------------------------------------------------------- edit invoice

    /** What the old invoice page's Edit dialog (components/Invoice/Edit.vue) PUTs. */
    private function invoiceEditPayload(int $invoiceId, array $changes = []): array
    {
        $inv = DB::table('invoices')->where('id', $invoiceId)->first();
        $o = DB::table('orders')->where('id', $inv->order_id)->first();

        return array_replace([
            'id' => $invoiceId, 'order_id' => (int) $o->id,
            'business_source_id' => (int) $o->business_source_id, 'delivery_service_id' => (int) $o->delivery_service_id,
            'tracking_number' => (int) $o->tracking_number, 'payment_method' => $o->payment_method,
            'payment_method_title' => $o->payment_method_title, 'paid_amount' => $o->paid_amount,
            'status' => $inv->status,
        ], $changes);
    }

    /** @test */
    public function editing_an_invoice_through_v2_matches_the_old_edit_invoice_dialog(): void
    {
        [$a, $b] = $this->twinOrders();
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];

        $changes = [
            'business_source_id' => (int) DB::table('business_sources')->where('name', 'Instagram')->value('id') ?: 1,
            'delivery_service_id' => (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->orderByDesc('id')->value('id'),
            'tracking_number' => '5566778899', 'payment_method' => 'stripe_cc', 'payment_method_title' => 'Visa 4242',
        ];
        $this->putJson("/api/invoices/{$ia}", $this->invoiceEditPayload($ia, $changes))->assertOk();
        $this->putJson("/api/v2/invoices/{$ib}", $this->invoiceEditPayload($ib, $changes), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'invoice_id' => $ib, 'order_id' => $b, 'status' => 'Unpaid']);

        $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs');
        $this->assertSame(5566778899, (int) DB::table('orders')->where('id', $b)->value('tracking_number'));
    }

    /** @test */
    public function marking_paid_and_unpaid_through_v2_is_the_old_edit_invoice_status_change(): void
    {
        [$a, $b] = $this->twinOrders();
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];

        foreach (['Paid', 'Unpaid', 'Paid'] as $status) {
            $this->putJson("/api/invoices/{$ia}", $this->invoiceEditPayload($ia, ['status' => $status]))->assertOk();
            $this->putJson("/api/v2/invoices/{$ib}", $this->invoiceEditPayload($ib, ['status' => $status]), self::HEADERS)
                ->assertOk()->assertJson(['ok' => true, 'status' => $status]);

            $this->assertSame($status, DB::table('invoices')->where('id', $ib)->value('status'));
            $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
            $this->assertSame($this->row('orders', $a), $this->row('orders', $b));
        }
        $this->assertSame(0, DB::table('payments')->whereIn('invoice_id', [$ia, $ib])->count(), 'the status change made payment rows');
    }

    /** @test */
    public function an_invoice_edit_the_old_app_refuses_is_refused_to_v2(): void
    {
        [$a] = $this->twinOrders(1);
        $ia = $this->convert($a);
        $before = [$this->row('invoices', $ia), $this->row('orders', $a)];

        // business_source_id must exist (the old dialog only offers the list)
        $this->putJson("/api/v2/invoices/{$ia}", $this->invoiceEditPayload($ia, ['business_source_id' => 0, 'status' => 'Paid']), self::HEADERS)
            ->assertStatus(422)
            ->assertJson(['ok' => false])
            ->assertJsonStructure(['errors' => ['business_source_id']]);

        $this->assertSame($before, [$this->row('invoices', $ia), $this->row('orders', $a)]);
    }

    // --------------------------------------------------------------- payments

    /** What the old Record Payment dialog (components/Invoice/PayForShortView.vue) POSTs. */
    private function paymentPayload(int $invoiceId, array $changes = []): array
    {
        $inv = DB::table('invoices')->where('id', $invoiceId)->first();

        return array_replace([
            'invoice_id' => $invoiceId, 'order_id' => (int) $inv->order_id, 'customer_id' => (int) $inv->customer_id,
            'payment_mode_id' => (int) DB::table('payment_modes')->where('name', 'COD')->value('id'),
            'payment_reference' => 'Cash collected by driver', 'paid_amount' => 99, 'status' => 'Paid',
        ], $changes);
    }

    /** @test */
    public function a_payment_recorded_through_v2_is_saved_like_the_old_record_payment_dialog(): void
    {
        [$a, $b] = $this->twinOrders();
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];

        $this->postJson('/api/payments', $this->paymentPayload($ia))->assertStatus(201);
        $res = $this->postJson('/api/v2/payments', $this->paymentPayload($ib), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'invoice_id' => $ib, 'status' => 'Paid']);

        $pa = (int) DB::table('payments')->where('invoice_id', $ia)->value('id');
        $pb = (int) DB::table('payments')->where('invoice_id', $ib)->value('id');
        $res->assertJson(['payment_id' => $pb]);
        $this->assertSame($this->row('payments', $pa, ['invoice_id', 'order_id']), $this->row('payments', $pb, ['invoice_id', 'order_id']));
        $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
        $this->assertSame($this->row('orders', $a), $this->row('orders', $b));
    }

    /** @test */
    public function a_payment_the_old_app_refuses_is_refused_to_v2_and_nothing_is_written(): void
    {
        [$a] = $this->twinOrders(1);
        $ia = $this->convert($a);

        $this->postJson('/api/v2/payments', $this->paymentPayload($ia, ['payment_mode_id' => null]), self::HEADERS)
            ->assertStatus(422)
            ->assertJson(['ok' => false])
            ->assertJsonStructure(['errors' => ['payment_mode_id']]);

        $this->assertSame(0, DB::table('payments')->where('invoice_id', $ia)->count());
        $this->assertSame('Unpaid', DB::table('invoices')->where('id', $ia)->value('status'));
    }

    // ----------------------------------------------------------------- cancel

    /** @test */
    public function cancelling_an_invoice_through_v2_matches_the_old_cancel_dialog_stock_included(): void
    {
        $line = $this->stockMappedLine(2);
        [$a, $b] = $this->twinOrders(2, ['items' => [$line], 'total' => 100]);
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];
        $this->assertSame(['sale'], array_column($this->ledger($ia), 'movement_type'), 'the conversion did not deduct stock');

        // The invoice page's Cancel dialog (components/Invoice/Cancel.vue): the store reference, the invoice, a reason
        $cancel = fn ($o, $i) => ['cancel_reason' => 'Customer changed her mind', 'order_id' => (string) Order::find($o)->order_id, 'invoice_id' => $i];
        $this->postJson('/api/cancel-order', $cancel($a, $ia))->assertOk()->assertJson(['success' => true]);
        $this->postJson('/api/v2/cancel-order', $cancel($b, $ib), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => $b, 'order_status' => 'cancelled', 'invoice_id' => $ib, 'invoice_status' => 'Cancelled']);

        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs');
        $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
        $this->assertSame($this->ledger($ia), $this->ledger($ib), 'stock movements differ');
        $this->assertSame(['sale', 'sales_invoice_cancel'], array_column($this->ledger($ib), 'movement_type'));
        $this->assertSame(0, (int) DB::table('inventory_stocks')->where('product_id', $this->itemId)->value('sellable_qty'), 'the stock did not all come back');
    }

    /** @test */
    public function cancelling_an_order_without_invoice_through_v2_matches_the_old_orders_list(): void
    {
        // The Orders list's Cancel (components/Order/Cancel.vue) sends only the store reference and the reason
        $refA = (string) random_int(800000000, 849999999);
        $refB = (string) random_int(850000000, 899999999);
        $this->postJson('/api/orders', $this->orderPayload(['order_id' => $refA]))->assertOk();
        $this->postJson('/api/orders', $this->orderPayload(['order_id' => $refB]))->assertOk();
        $a = (int) DB::table('orders')->where('order_id', $refA)->value('id');
        $b = (int) DB::table('orders')->where('order_id', $refB)->value('id');

        $this->postJson('/api/cancel-order', ['cancel_reason' => 'Duplicate order', 'order_id' => $refA])->assertOk();
        $this->postJson('/api/v2/cancel-order', ['cancel_reason' => 'Duplicate order', 'order_id' => $refB], self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => $b, 'order_ref' => $refB, 'order_status' => 'cancelled', 'invoice_id' => null]);

        $this->assertSame($this->row('orders', $a, ['order_id']), $this->row('orders', $b, ['order_id']));
        $this->assertSame('Duplicate order', DB::table('orders')->where('id', $b)->value('cancel_reason'));
    }

    /** @test */
    public function an_order_with_no_store_reference_cannot_be_cancelled_without_its_invoice_in_either(): void
    {
        // The old app finds an invoice-less order by its store reference, and an order made in it has 0. It answers
        // "Order not found." - v2 is told the same and nothing changes (v2 itself refuses before asking).
        [$a] = $this->twinOrders(1);
        $before = $this->row('orders', $a);

        $this->postJson('/api/cancel-order', ['cancel_reason' => 'x', 'order_id' => '0'])->assertStatus(404);
        $this->postJson('/api/v2/cancel-order', ['cancel_reason' => 'x', 'order_id' => '0'], self::HEADERS)
            ->assertStatus(404)
            ->assertJson(['ok' => false, 'message' => 'Order not found.']);

        $this->assertSame($before, $this->row('orders', $a));
    }

    // ----------------------------------------------------------------- return

    /** @test */
    public function returning_through_v2_matches_the_old_return_dialog_stock_included(): void
    {
        $line = $this->stockMappedLine(3);
        [$a, $b] = $this->twinOrders(2, ['items' => [$line], 'total' => 150]);
        [$ia, $ib] = [$this->convert($a), $this->convert($b)];

        // The Return dialog (components/Order/Return.vue): store reference, invoice, reason
        $ret = fn ($o, $i) => ['order_id' => (string) Order::find($o)->order_id, 'invoice_id' => $i, 'return_reason' => 'Refused at the door'];
        $this->postJson('/api/return-order', $ret($a, $ia))->assertOk()->assertJson(['success' => true, 'restocked' => 1]);
        $this->postJson('/api/v2/return-order', $ret($b, $ib), self::HEADERS)
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => $b, 'order_status' => 'returned', 'invoice_id' => $ib,
                'invoice_status' => 'Returned', 'restocked' => 1]);

        $this->assertSame($this->row('orders', $a), $this->row('orders', $b), 'orders row differs');
        $this->assertSame($this->row('invoices', $ia, ['order_id', 'converted_to_invoice_at']), $this->row('invoices', $ib, ['order_id', 'converted_to_invoice_at']));
        $this->assertSame($this->ledger($ia), $this->ledger($ib), 'stock movements differ');
        $this->assertSame(['sale', 'customer_return'], array_column($this->ledger($ib), 'movement_type'));
        $this->assertSame('Refused at the door', DB::table('orders')->where('id', $b)->value('return_reason'));
        $this->assertSame(0, (int) DB::table('inventory_stocks')->where('product_id', $this->itemId)->value('sellable_qty'));
    }

    /** @test */
    public function a_return_of_an_unknown_invoice_is_refused_to_v2(): void
    {
        $this->postJson('/api/v2/return-order', ['order_id' => '0', 'invoice_id' => 999999999, 'return_reason' => null], self::HEADERS)
            ->assertStatus(404)
            ->assertJson(['ok' => false, 'message' => 'Invoice not found.']);
    }

    // ----------------------------------------------------------------- access

    /** @test */
    public function the_new_v2_routes_refuse_without_the_key_or_a_name_and_change_nothing(): void
    {
        [$a] = $this->twinOrders(1);
        $ia = $this->convert($a);
        $before = [$this->row('orders', $a), $this->row('invoices', $ia)];
        $ref = (string) Order::find($a)->order_id;

        $calls = [
            ['putJson', "/api/v2/orders/{$a}", $this->v2EditPayload($a, ['tracking_number' => '123'])],
            ['putJson', "/api/v2/invoices/{$ia}", $this->invoiceEditPayload($ia, ['status' => 'Paid'])],
            ['postJson', '/api/v2/payments', $this->paymentPayload($ia)],
            ['postJson', '/api/v2/cancel-order', ['cancel_reason' => 'x', 'order_id' => $ref, 'invoice_id' => $ia]],
            ['postJson', '/api/v2/return-order', ['order_id' => $ref, 'invoice_id' => $ia, 'return_reason' => 'x']],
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

        $this->assertSame($before, [$this->row('orders', $a), $this->row('invoices', $ia)], 'a refused request still wrote');
        $this->assertSame(0, DB::table('payments')->where('invoice_id', $ia)->count());
    }
}
