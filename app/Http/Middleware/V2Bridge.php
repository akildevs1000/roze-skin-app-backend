<?php

namespace App\Http\Middleware;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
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
 *
 * Phase 2 (30 Nov 2026) adds the screens that change what already exists, each
 * again the very same action the old screen uses: Edit order (OrderController@
 * update), Edit invoice and its Paid / Unpaid status (InvoiceController@update),
 * Record payment (PaymentController@store), Cancel (OrderController@cancelOrder)
 * and Return (OrderController@returnOrder). Those kinds are listed in CHANGES;
 * 'order' and 'invoice' work exactly as before.
 *
 * Phase 3 (30 Nov 2026) adds the last of the old screens: Revert to processing
 * (OrderController@revertToProcessing), Delete order (OrderController@destroy),
 * Delete invoice (InvoiceController@destroy) and the API's Delete payment
 * (PaymentController@destroy) - listed in REMOVALS. Again the unchanged actions;
 * success is read from the delete (or, for revert, the order saved) itself.
 */
class V2Bridge
{
    /** The phase-2 kinds: they update rows that exist, so success is read from updates (and new payments). */
    private const CHANGES = ['order-update', 'invoice-update', 'payment', 'cancel', 'return'];

    /** The phase-3 kinds: they remove rows (revert removes the invoice and saves the order). */
    private const REMOVALS = ['revert', 'order-delete', 'invoice-delete', 'payment-delete'];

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

        // Phase 2: an edit, cancel or return saves an order that already exists; a payment is a new row
        $savedOrders = [];
        $payments = [];
        $change = in_array($kind, self::CHANGES, true);
        if ($change) {
            Order::saved(function ($o) use (&$savedOrders) { $savedOrders[] = $o->id; });
            Payment::created(function ($p) use (&$payments) { $payments[] = $p->id; });
        }

        // Phase 3: what this request deletes (and, for revert, the order it saves)
        $removal = in_array($kind, self::REMOVALS, true);
        $deleted = ['order' => [], 'invoice' => [], 'payment' => []];
        if ($removal) {
            Order::saved(function ($o) use (&$savedOrders) { $savedOrders[] = $o->id; });
            Order::deleted(function ($o) use (&$deleted) { $deleted['order'][] = $o->id; });
            Invoice::deleted(function ($i) use (&$deleted) { $deleted['invoice'][] = $i->id; });
            Payment::deleted(function ($p) use (&$deleted) { $deleted['payment'][] = $p->id; });
        }

        Log::channel('orders')->info("v2 bridge: {$kind} requested", [
            'by' => $by, 'ip' => $request->ip(), 'order_id' => $request->input('order_id'),
        ]);

        $response = $next($request);

        if ($removal) {
            $result = $this->removalResult($kind, $request, $response, $savedOrders, $deleted);
        } elseif ($change) {
            $result = $this->changeResult($kind, $request, $response, $savedOrders, $invoices, $payments);
        } else {
            $result = $kind === 'invoice'
                ? $this->invoiceResult($request, $response, $invoices)
                : $this->orderResult($response, $orders);
        }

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

    /**
     * The answer for a phase-2 change. Success needs both a 2xx and the row the action exists to write: the edited
     * order / invoice saved, the payment created, the order cancelled or returned. Ids come from those events, so v2
     * can check that the row changed is the one it meant (cancel and return find the order themselves).
     */
    private function changeResult(string $kind, Request $request, Response $response, array $orders, array $invoices, array $payments): array
    {
        $status = $response->getStatusCode();
        $body = $this->json($response);
        $failed = fn (string $default) => [
            'ok' => false,
            'http' => $status >= 400 ? $status : 500,
            'message' => $body['message'] ?? $default,
            'errors' => $body['errors'] ?? null,
        ];
        $ok = $status >= 200 && $status < 300;

        if ($kind === 'order-update') {
            $id = (int) optional($request->route('order'))->id;
            if (! $ok || ! in_array($id, $orders, true)) {
                return $failed('The order was not saved.');
            }
            $order = Order::find($id);

            return [
                'ok' => true,
                'order_id' => $id,
                'order_ref' => (string) $order->order_id,
                'total' => (string) $order->total,
                'message' => 'Order updated.',
            ];
        }

        if ($kind === 'invoice-update') {
            $id = (int) optional($request->route('invoice'))->id;
            if (! $ok || ! in_array($id, $invoices, true)) {
                return $failed('The invoice was not saved.');
            }
            $invoice = Invoice::find($id);

            return [
                'ok' => true,
                'invoice_id' => $id,
                'order_id' => (int) $invoice->order_id,
                'status' => (string) $invoice->status,
                'message' => 'Invoice updated.',
            ];
        }

        if ($kind === 'payment') {
            if (! $ok || ! $payments) {
                return $failed('The payment was not saved.');
            }
            $payment = Payment::find(end($payments));

            return [
                'ok' => true,
                'payment_id' => $payment->id,
                'invoice_id' => (int) $payment->invoice_id,
                'status' => (string) Invoice::whereKey($payment->invoice_id)->value('status'),
                'message' => 'Payment recorded.',
            ];
        }

        // cancel / return: the actions answer {success, message}, and on success have saved the order they found
        if (! $ok || ($body['success'] ?? null) !== true || ! $orders) {
            return $failed($kind === 'cancel' ? 'The order was not cancelled.' : 'The order was not returned.');
        }
        $order = Order::find(end($orders));
        $invoice = $invoices ? Invoice::find(end($invoices)) : null;

        return [
            'ok' => true,
            'order_id' => $order->id,
            'order_ref' => (string) $order->order_id,
            'order_status' => (string) $order->order_status,
            'invoice_id' => $invoice ? $invoice->id : null,
            'invoice_status' => $invoice ? (string) $invoice->status : null,
            'restocked' => $body['restocked'] ?? null,
            'message' => (string) ($body['message'] ?? ''),
        ];
    }

    /**
     * The answer for a phase-3 removal. Success needs the row the action exists to remove to be gone - read from the
     * delete itself, because OrderController@destroy answers an unknown order with a 200 whose body is "500" - and,
     * for revert, the action's own success plus the order saved back to processing.
     */
    private function removalResult(string $kind, Request $request, Response $response, array $savedOrders, array $deleted): array
    {
        $status = $response->getStatusCode();
        $body = $this->json($response);
        $ok = $status >= 200 && $status < 300;
        $failed = fn (string $default, int $http = 0) => [
            'ok' => false,
            'http' => $http ?: ($status >= 400 ? $status : 500),
            'message' => $body['message'] ?? $default,
            'errors' => $body['errors'] ?? null,
        ];
        $routeId = function (string $name) use ($request): int {
            $v = $request->route($name);

            return (int) (is_object($v) ? $v->getKey() : $v);
        };

        if ($kind === 'revert') {
            if (! $ok || ($body['success'] ?? null) !== true || ! $savedOrders) {
                return $failed('The order was not moved back to processing.');
            }
            $order = Order::find(end($savedOrders));

            return [
                'ok' => true,
                'order_id' => $order->id,
                'order_ref' => (string) $order->order_id,
                'order_status' => (string) $order->order_status,
                'invoice_removed' => $deleted['invoice'] ? end($deleted['invoice']) : null,
                'restocked' => $body['restocked'] ?? null,
                'message' => (string) ($body['message'] ?? ''),
            ];
        }

        $what = ['order-delete' => 'order', 'invoice-delete' => 'invoice', 'payment-delete' => 'payment'][$kind];
        $id = $routeId($what);
        if (! $ok || ! in_array($id, $deleted[$what], true)) {
            return $failed("The {$what} was not deleted.", $ok ? 404 : 0);
        }

        return ['ok' => true, "{$what}_id" => $id, 'message' => ucfirst($what) . ' deleted.'];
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
