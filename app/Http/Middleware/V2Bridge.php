<?php

namespace App\Http\Middleware;

use App\Models\Invoice;
use App\Models\Order;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the v2 panel (v2.rozeskin.com) create orders and convert them to
 * invoices - by running THIS app's own, unchanged code.
 *
 * v2 reads the same database through a login that can only SELECT, and it
 * keeps that. When staff press Create order or Convert to invoice there, v2's
 * server posts the same payload the old Nuxt screens post, to a route that
 * points at the very same controller action (OrderController@store,
 * InvoiceController@store). So an order made in v2 is made by the code that
 * makes every other order - the website's included - and the database rows,
 * the customer's WhatsApp and email, the stock deduction and the EMX booking
 * are identical by construction, not by a second copy kept in step.
 *
 * Nothing about the existing routes changes. This middleware sits only on the
 * /api/v2/* routes, and does two things around the untouched action:
 *
 *  - before: checks v2's shared key (the one EMX bookings already use) and
 *    logs who in v2 asked;
 *  - after: answers v2 in one plain JSON shape. The existing actions were
 *    written for the Nuxt screens - OrderController@store answers with the
 *    notification payloads and never the new order's id, and on an exception
 *    logs it and returns an empty 200; InvoiceController@store answers with
 *    a label PDF or JSON. v2 needs to know for certain whether a row was
 *    written, and which. That is read from the model events of this request
 *    rather than from the reply, so a failure that the old code reports as
 *    success is still caught.
 */
class V2Bridge
{
    public function handle(Request $request, Closure $next, string $kind)
    {
        $expected = (string) config('services.emx_bridge.key');
        if ($expected === '') {
            return response()->json(['ok' => false, 'message' => 'The v2 bridge is switched off.'], 503);
        }
        if (! hash_equals($expected, (string) $request->header('X-Roze-Emx-Key'))) {
            Log::channel('orders')->warning('v2 bridge: refused a request with a wrong or missing key', ['ip' => $request->ip(), 'kind' => $kind]);

            return response()->json(['ok' => false, 'message' => 'Not allowed.'], 401);
        }

        $by = mb_substr(trim((string) $request->header('X-Roze-Requested-By')), 0, 120);
        if ($by === '') {
            return response()->json(['ok' => false, 'message' => 'X-Roze-Requested-By is required.'], 422);
        }

        // What this request writes, as it writes it. Listeners last for this
        // request only (no long-running workers here), and on this route the
        // only order/invoice saved is the one being asked for.
        $orders = [];
        $invoices = [];
        Order::created(function ($o) use (&$orders) { $orders[] = $o->id; });
        Invoice::saved(function ($i) use (&$invoices) { $invoices[] = $i->id; });

        Log::channel('orders')->info("v2 bridge: {$kind} requested", [
            'by' => $by, 'ip' => $request->ip(), 'order_id' => $request->input('order_id'),
        ]);

        $response = $next($request);

        $result = $kind === 'invoice'
            ? $this->invoiceResult($request, $response, $invoices)
            : $this->orderResult($response, $orders);

        Log::channel('orders')->info("v2 bridge: {$kind} " . ($result['ok'] ? 'done' : 'not done'), $result + ['by' => $by]);

        return response()->json($result, $result['ok'] ? 200 : ($result['http'] ?? 422));
    }

    private function orderResult(Response $response, array $created): array
    {
        $status = $response->getStatusCode();

        if ($created) {
            $order = Order::find(end($created));

            return [
                'ok' => true,
                'order_id' => $order->id,
                'order_ref' => (string) $order->order_id,
                'customer_id' => (int) $order->customer_id,
                'message' => 'Order saved.',
            ];
        }

        // Nothing was written. Pass on the action's own reason when it gave one.
        $body = $this->json($response);

        return [
            'ok' => false,
            'http' => $status >= 400 ? $status : 500,
            'message' => $body['message'] ?? 'The order was not saved. The old app logged the reason in its orders log.',
            'errors' => $body['errors'] ?? null,
        ];
    }

    private function invoiceResult(Request $request, Response $response, array $saved): array
    {
        $status = $response->getStatusCode();
        $body = $this->json($response);
        $orderId = (int) $request->input('order_id');

        // InvoiceController@store answers 500 with success:false only when the
        // invoice itself could not be written; everything after (EMX, label)
        // happens once it is saved.
        if (! $saved || ($body['success'] ?? null) === false) {
            return [
                'ok' => false,
                'http' => $status >= 400 ? $status : 500,
                'message' => $body['message'] ?? 'The invoice was not saved.',
                'errors' => $body['errors'] ?? null,
            ];
        }

        $invoice = Invoice::find(end($saved));
        $awb = Order::whereKey($orderId)->value('tracking_number');
        $isPdf = str_contains((string) $response->headers->get('Content-Type'), 'application/pdf');

        return [
            'ok' => true,
            'invoice_id' => $invoice->id,
            'order_id' => $orderId,
            'awb' => \App\Services\EmxShipmentService::hasAwb($awb) ? (string) $awb : null,
            'label' => $isPdf,
            // The convert screen's own wording for the shipping step, when it gave one
            'message' => $isPdf ? 'Invoice saved. EMX shipment booked.' : ($body['message'] ?? 'Invoice saved.'),
        ];
    }

    private function json(Response $response): array
    {
        if ($response instanceof JsonResponse) {
            return (array) $response->getData(true);
        }
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
