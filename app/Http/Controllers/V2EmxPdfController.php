<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\EmxShipmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The EMX PDF for the v2 panel - the very file this app's Convert to invoice
 * screen downloads.
 *
 * When an EMX order is converted here, InvoiceController@store books the
 * shipment and answers with InvoiceController::show(): the AWB sheet from
 * resources/views/pdf/awb.blade.php, saved by the browser as <AWB>.pdf. The
 * owner wants v2 to hand out exactly that file (30 Nov 2026: "the emx pdf i
 * need like my old emx pdf"), not a look-alike drawn by v2. So v2 asks for it
 * here and this calls the same show() - one template, one set of rules for
 * the COD amount, reference and phones, whichever app printed it.
 *
 * Read-only: it writes nothing and books nothing. An order without an AWB has
 * no sheet to print; booking stays with the convert and the EMX menu.
 *
 * Server to server only, with the shared key v2 already sends for bookings;
 * v2 passes the PDF on to the signed-in browser.
 */
class V2EmxPdfController extends Controller
{
    public function show(Request $request, $order)
    {
        $expected = (string) config('services.emx_bridge.key');

        if ($expected === '') {
            return response()->json(['ok' => false, 'message' => 'The v2 bridge is switched off.'], 503);
        }

        if (! hash_equals($expected, (string) $request->header('X-Roze-Emx-Key'))) {
            Log::channel('order_emx')->warning('EMX PDF for v2: refused a request with a wrong or missing key', ['ip' => $request->ip()]);

            return response()->json(['ok' => false, 'message' => 'Not allowed.'], 401);
        }

        $data = $request->validate([
            'box' => 'nullable|in:' . implode(',', EmxShipmentService::BOXES),
        ]);

        // The same query the convert screen's download is made from
        $order = ctype_digit((string) $order) ? Order::with('delivery_service')->find((int) $order) : null;

        if (! $order) {
            return response()->json(['ok' => false, 'message' => 'Order not found.'], 404);
        }

        if (optional($order->delivery_service)->name !== 'EMX') {
            return response()->json(['ok' => false, 'message' => 'This order does not ship with EMX, so there is no EMX PDF.'], 422);
        }

        if (! EmxShipmentService::hasAwb($order->tracking_number)) {
            return response()->json(['ok' => false, 'message' => 'This order has no AWB yet, so there is no EMX PDF to print.'], 422);
        }

        Log::channel('order_emx')->info("EMX PDF for v2: order {$order->id} (AWB {$order->tracking_number})", [
            'box' => $data['box'] ?? 'Small',
            'by'  => mb_substr(trim((string) $request->header('X-Roze-Requested-By')), 0, 120),
        ]);

        return app(InvoiceController::class)->show($order, $data['box'] ?? 'Small');
    }
}
