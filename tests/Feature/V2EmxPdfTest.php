<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/v2/orders/{order}/emx-pdf - the old convert screen's EMX PDF, for v2.
 *
 * Runs against the configured database and removes its own rows, like the
 * other feature tests here. Stray HTTP is blocked: printing must never reach
 * EMX.
 */
class V2EmxPdfTest extends TestCase
{
    private const KEY = 'test-bridge-key-0123456789abcdef';

    private Customer $customer;
    private Order $order;
    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Bus::fake();

        $emxId = (int) DB::table('delivery_services')->where('name', 'EMX')->value('id');
        $this->assertGreaterThan(0, $emxId, 'This database has no EMX delivery service to test against.');

        $tag = Str::random(8);

        $this->customer = Customer::create([
            'first_name' => 'EMX',
            'last_name'  => "Pdf {$tag}",
            'email'      => "emx-pdf-{$tag}@example.test",
            'phone'      => '0500000001',
            'whatsapp'   => '0500000002',
        ]);

        $this->order = Order::create([
            'customer_id'         => $this->customer->id,
            'order_id'            => 990000000000 + random_int(1, 99999999),
            'order_date'          => now(),
            'items'               => [],
            'total'               => 99,
            'currency'            => 'AED',
            'payment_method'      => 'cod',
            'delivery_service_id' => $emxId,
            'tracking_number'     => '1000099999001',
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
        if (isset($this->order)) {
            DB::table('invoices')->where('order_id', $this->order->id)->delete();
            DB::table('orders')->where('id', $this->order->id)->delete();
        }
        if (isset($this->customer)) {
            DB::table('customers')->where('id', $this->customer->id)->delete();
        }

        parent::tearDown();
    }

    private function pdf(array $query = [], ?string $key = self::KEY, ?int $orderId = null)
    {
        $headers = ['X-Roze-Requested-By' => 'test'];
        if ($key !== null) {
            $headers['X-Roze-Emx-Key'] = $key;
        }
        $uri = '/api/v2/orders/' . ($orderId ?? $this->order->id) . '/emx-pdf' . ($query ? '?' . http_build_query($query) : '');

        return $this->withHeaders($headers)->get($uri);
    }

    /** @test */
    public function it_returns_the_convert_screens_pdf_named_after_the_awb(): void
    {
        $res = $this->pdf(['box' => 'Medium']);

        $res->assertOk();
        $this->assertStringContainsString('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('filename="1000099999001.pdf"', $res->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
    }

    /** @test */
    public function it_is_the_same_document_the_convert_screen_downloads(): void
    {
        // Same template, same data: the two differ only in the "printed on" time and the PDF's own creation stamp.
        $mine = $this->pdf(['box' => 'Large'])->getContent();
        $old = app(\App\Http\Controllers\InvoiceController::class)
            ->show(Order::with('delivery_service')->find($this->order->id), 'Large')
            ->getContent();

        $this->assertStringStartsWith('%PDF', $old);
        $this->assertEqualsWithDelta(strlen($old), strlen($mine), 64, 'The v2 PDF is not the convert screen\'s document.');
    }

    /** @test */
    public function it_refuses_without_the_key(): void
    {
        $this->pdf([], null)->assertStatus(401);
        $this->pdf([], 'wrong-key')->assertStatus(401);
    }

    /** @test */
    public function it_refuses_an_order_with_no_awb(): void
    {
        Order::whereKey($this->order->id)->update(['tracking_number' => 0]);

        $this->pdf()->assertStatus(422)->assertJson(['ok' => false]);
    }

    /** @test */
    public function it_refuses_an_order_that_is_not_emx(): void
    {
        $other = (int) DB::table('delivery_services')->where('name', '<>', 'EMX')->value('id');
        Order::whereKey($this->order->id)->update(['delivery_service_id' => $other]);

        $this->pdf()->assertStatus(422);
    }

    /** @test */
    public function it_refuses_an_unknown_order_and_a_bad_box(): void
    {
        $this->pdf([], self::KEY, 2147000000)->assertStatus(404);
        $this->pdf(['box' => 'Huge'])->assertStatus(422);
    }

    /** @test */
    public function printing_writes_nothing_and_calls_no_one(): void
    {
        $before = DB::table('orders')->where('id', $this->order->id)->first();

        $this->pdf()->assertOk();

        $this->assertEquals($before, DB::table('orders')->where('id', $this->order->id)->first());
        Http::assertNothingSent();
    }
}
