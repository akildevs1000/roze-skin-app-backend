<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\EmxShipmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Lets the v2 panel book an EMX shipment, through this app.
 *
 * v2.rozeskin.com reads this app's database through a login that can only
 * SELECT - deliberately, so nothing it does can damage live data. It cannot
 * save an AWB itself and should not be given the means to. So instead of v2
 * getting its own copy of the EMX code and write access, it asks this app,
 * which already owns the write, and both apps go through the one
 * EmxShipmentService and its per-order lock.
 *
 * Server to server only. v2's own server calls this with the shared key; the
 * key is never sent to a browser.
 *
 * Contract: HTTP 401/503 = not allowed, 422 = bad input or an order that may
 * not be shipped. Otherwise HTTP 200, and `status` says what happened:
 * created | existing | dry_run | not_emx | not_found | busy | rejected | failed.
 * Booking outcomes are answers, not server errors, so the caller reads one
 * field instead of guessing from status codes.
 */
class EmxShipmentController extends Controller
{
    /**
     * How old an invoice may be and still be booked from v2.
     *
     * This app books at the moment of converting, so its own invoices get an
     * AWB straight away. What v2 is for is the retry: an invoice converted in
     * the last few days whose booking failed because EMX was down or refused
     * it. Anything older without an AWB is a stale record, not a parcel
     * waiting to go - on 28 Nov 2026 every one of the 174 such invoices was
     * over 90 days old, and booking any of them would have sent a driver to
     * collect something long since delivered.
     */
    public const MAX_AGE_DAYS = 7;

    public function store(Request $request, EmxShipmentService $emx)
    {
        $expected = (string) config('services.emx_bridge.key');

        if ($expected === '') {
            return response()->json(['status' => 'disabled', 'message' => 'Booking from v2 is switched off.'], 503);
        }

        if (! hash_equals($expected, (string) $request->header('X-Roze-Emx-Key'))) {
            Log::channel('order_emx')->warning('EMX bridge: refused a request with a wrong or missing key', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['status' => 'unauthorized', 'message' => 'Not allowed.'], 401);
        }

        $data = $request->validate([
            'order_id'      => 'required|integer|min:1',
            'box_dimension' => 'nullable|in:' . implode(',', EmxShipmentService::BOXES),
            'dry_run'       => 'nullable|boolean',
            'requested_by'  => 'required|string|max:120',
        ]);

        $orderId = (int) $data['order_id'];
        $dryRun  = (bool) ($data['dry_run'] ?? false);

        /* In this app a shipment is only ever booked as part of converting the
           order to an invoice. v2 books it afterwards, so the same line is
           drawn here: an invoice has to exist, and a cancelled or returned
           one must never call a courier out. */
        $invoice = Invoice::where('order_id', $orderId)->first();

        if (! $invoice) {
            return response()->json([
                'status'  => 'no_invoice',
                'message' => 'This order has not been converted to an invoice yet, so it cannot be shipped.',
            ], 422);
        }

        if (in_array($invoice->status, ['Cancelled', 'Returned'], true)) {
            return response()->json([
                'status'  => 'invoice_closed',
                'message' => "This invoice is {$invoice->status}, so it cannot be shipped.",
            ], 422);
        }

        /* A dry run is only a look, so it is allowed at any age. A real
           booking is not. */
        $converted = $invoice->converted_to_invoice_at ?? $invoice->created_at;
        if (! $dryRun && $converted && now()->diffInDays($converted) > self::MAX_AGE_DAYS) {
            return response()->json([
                'status'  => 'too_old',
                'message' => 'This invoice is more than ' . self::MAX_AGE_DAYS . ' days old. An order this old with no AWB was almost certainly sent some other way - book it in the EMX portal if it really still needs to go.',
            ], 422);
        }

        $source = 'v2:' . $data['requested_by'];

        Log::channel('order_emx')->info('EMX bridge request', [
            'order_id' => $orderId,
            'dry_run'  => $dryRun,
            'by'       => $data['requested_by'],
            'ip'       => $request->ip(),
        ]);

        $result = $emx->ship($orderId, $data['box_dimension'] ?? 'Small', $dryRun, $source);

        return response()->json($result);
    }
}
