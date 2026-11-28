<?php

namespace App\Http\Controllers;

use App\Http\Requests\Invoice\ValidationRequest;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Services\BundleContentsService;
use App\Services\EmxShipmentService;
use App\Services\StockSyncService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class InvoiceController extends Controller
{
    public function dropDown()
    {
        return Invoice::orderByDesc('id')->get();
    }

    public function index()
    {
        $search = trim(request('search'));

        $status = request('status');

        // The invoice's own status is Paid / Unpaid / Cancelled. This is the
        // order's progress - processing, completed, cancelled, returned -
        // which is what people mean when they ask for "completed invoices".
        $order_status = request('order_status');

        $payment_method = request('payment_method');

        $customer_id = request('customer_id');

        $delivery_service_id = request('delivery_service_id');

        $from = request('from') ? request('from') . " 00:00:00" : date("Y-m-d 00:00:00");
        $to   = request('to') ? request('to') . " 23:59:59" : date("Y-m-d 23:59:59");

        $dates = [$from, $to];

        $perPage = min((int) request('per_page', 15), 100); // Limit max results per page

        return Invoice::with([
            'customer.shipping_address',
            'customer.billing_address',
            'payments.payment_mode',
            'order.delivery_service',
            'order.business_source',
        ])

            ->when($search, function ($q) use ($search) {

                $order_id = Order::where("order_id", $search)->value("id");

                if ($order_id) {
                    $q->where('order_id', $order_id);
                } else {
                    // check it value is less then 1000 and remove all the zeros
                    $q->where('id', env("WILD_CARD") ?? 'ILIKE', '%' . ltrim($search, '0') . '%')
                        ->orWhereHas('order', function ($q2) use ($search) {
                            $q2->where('tracking_number', $search);
                        });
                }
            })

            ->when($customer_id, function ($q) use ($customer_id) {
                $q->whereHas('order', function ($q) use ($customer_id) {
                    $q->where('customer_id', $customer_id);
                });
            })

            ->when($delivery_service_id, function ($q) use ($delivery_service_id) {
                $q->whereHas('order', function ($q) use ($delivery_service_id) {
                    $q->where('delivery_service_id', $delivery_service_id);
                });
            })

            ->when($payment_method, function ($q) use ($payment_method) {
                $q->whereHas('order', function ($q) use ($payment_method) {
                    // See App\Support\PaymentMethod - the stored spellings vary.
                    $q->whereIn('payment_method', \App\Support\PaymentMethod::variants($payment_method));
                });
            })

            ->when($order_status, function ($q) use ($order_status) {
                $q->whereHas('order', function ($q) use ($order_status) {
                    $q->where('order_status', $order_status);
                });
            })

            ->when($status, function ($q) use ($status) {
                $q->where('status', $status);
            })

            // Skip the date window when searching so an invoice can be looked up
            // by id / order ref / tracking regardless of when it was created
            // (e.g. opening it directly from the inventory history drill-down).
            ->when(! $search, fn ($q) => $q->whereBetween('created_at', $dates))

            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function stats()
    {
        $now          = Carbon::now();
        $currentMonth = $now->month;

        // Last month stats (cached). The key is versioned because the cached
        // value used to carry an income figure as well: a day-old entry of the
        // old shape would otherwise keep that number alive after this change.
        $lastMonthStats = Cache::remember(
            'invoice_stats_last_month_v2',
            now()->addDay(),
            function () use ($now) {
                $lastMonth = $now->copy()->subMonth()->month;

                return [
                    'invoices' => Invoice::whereMonth('created_at', $lastMonth)->count(),
                ];
            }
        );

        // Current month
        $ordersThisMonth = Invoice::whereMonth('created_at', $currentMonth)->count();

        $totalOrders = Invoice::count();

        return [
            [
                'label' => 'Last Month / Current Month (Invoice)',
                'icon'  => 'mdi-cart-outline',
                'value' => "{$lastMonthStats['invoices']} / $ordersThisMonth",
                'color' => 'blue',
            ],
            [
                'label' => 'Total Orders',
                'icon'  => 'mdi-calendar-today',
                'value' => $totalOrders,
                'color' => 'indigo',
            ],
            // The two income cards were removed on request. Dropped from the
            // response rather than hidden in the page, so the figures are not
            // sitting in the browser's network tab for anyone looking over a
            // shoulder - which is the usual reason for taking them off screen.
        ];
    }


    public function store(ValidationRequest $request)
    {
        $validated = $request->validated();

        DB::beginTransaction();

        try {
            // Prepare invoice payload
            $invoiceData = [
                'customer_id'             => $validated['customer_id'],
                'order_id'                => $validated['order_id'],
                'status'                  => $validated['status'],
                'converted_to_invoice_at' => now(),
            ];

            // Create or update the invoice
            $invoice = Invoice::updateOrCreate(
                ['order_id' => $validated['order_id']],
                $invoiceData
            );

            Order::where('id', $validated['order_id'])->update([
                // 'total' => $validated['total'] ?? 0,
                // 'discount' => $validated['discount'] ?? 0,
                'order_status' => "completed",
                "delivery_service_id" => $request->delivery_service_id,
            ]);

            // Persist any address edits made in the convert-to-invoice dialog.
            // Keyed on order_id, so this updates this order's own frozen copy.
            Customer::storeOrderAddresses(
                $validated['customer_id'],
                $validated['order_id'],
                $request->shipping_address ?? [],
                $request->billing_address ?? []
            );

            // Sync inventory: decrement stock for each mapped order line.
            // Never let a stock/mapping issue block the conversion itself.
            try {
                $sync = app(StockSyncService::class)->deductForInvoice($invoice);
                if (! empty($sync['unmapped'])) {
                    Log::warning("Invoice #{$invoice->id}: order lines with no inventory mapping", $sync['unmapped']);
                }
            } catch (\Throwable $e) {
                Log::error("Invoice #{$invoice->id}: stock deduction failed - " . $e->getMessage());
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            /* This used to fail silently: the catch returned the message to
               the browser and wrote nothing anywhere, so "An error occurred
               while storing the invoice" was all anyone ever had to go on and
               there was no way to find out why afterwards. */
            Log::error('Invoice store failed for order ' . ($validated['order_id'] ?? '?') . ': ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file'      => $e->getFile() . ':' . $e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while storing the invoice.',
                'error'   => $e->getMessage(),
            ], 500);
        }

        /* Everything past this point is after the invoice is saved: booking
           the EMX shipment, printing the label, notifying the customer.

           It is deliberately outside the transaction and outside that catch.
           Before, a failure here ran DB::rollBack() on an already-committed
           transaction - which does nothing - and then told the user the
           invoice had not been stored, when in fact it had. Staff then tried
           again and got a second shipment, or gave up on an invoice that
           existed. A courier or mail problem is not a reason to disown a
           financial record that is already written. */
        try {
            return $this->handleEMXOrder($request->order_id, $request->box_dimension);
        } catch (\Throwable $e) {
            Log::error("Invoice #{$invoice->id}: saved, but the shipping step failed - " . $e->getMessage(), [
                'exception' => get_class($e),
                'file'      => $e->getFile() . ':' . $e->getLine(),
            ]);

            return response()->json([
                'success' => true,
                'label'   => false,
                'message' => 'Invoice saved. The shipping label could not be created - ' . $e->getMessage(),
                'data'    => $invoice,
            ], 200);
        }
    }

    /**
     * Which company address/letterhead block to print on this invoice
     * (Analyse/Invoice screens let the user pick one of a few registered
     * business addresses per invoice). Separate from update() so this one
     * field can be changed without the full invoice-edit validation.
     */
    public function updateCompanyProfile(Request $request, Invoice $Invoice)
    {
        $validated = $request->validate([
            'company_profile' => 'required|string|in:1,2,3',
        ]);

        $Invoice->update($validated);

        return response()->json($Invoice);
    }

    public function update(Request $request, Invoice $Invoice)
    {
        // Validate incoming request data
        $validated = $request->validate([
            'business_source_id'   => 'required|integer|exists:business_sources,id',
            'delivery_service_id'  => 'required|integer|exists:delivery_services,id',
            'tracking_number'      => 'nullable|max:255',
            'payment_method'       => 'required|string|max:100',
            'payment_method_title' => 'nullable|string|max:255',
            'paid_amount'          => 'required|numeric|min:0',
            'order_id'             => 'required',
            'status'               => 'required',
        ]);

        $orderPayload = [
            "business_source_id"   => $validated['business_source_id'],
            "delivery_service_id"  => $validated['delivery_service_id'],
            "tracking_number"      => $validated['tracking_number'] ?? 0,
            "payment_method"       => $validated['payment_method'],
            "payment_method_title" => $validated['payment_method_title'],
            "paid_amount"          => $validated['paid_amount'],
        ];

        Order::where("id", $validated['order_id'])->update($orderPayload);

        $Invoice->update(['status' => $validated['status']]);

        return $Invoice;
    }

    public function destroy(Invoice $Invoice)
    {
        $Invoice->delete();

        return response()->json();
    }

    /**
     * Book the EMX shipment for a freshly converted order and hand back its
     * label. The booking itself is EmxShipmentService::ship() - shared with
     * the v2 panel, and the only place that talks to EMX - so this method is
     * just the convert-to-invoice screen's wording for each outcome.
     *
     * Every non-label answer has to be JSON, not a bare string / false / null.
     * The caller requests this response as a blob and saves it straight to
     * disk as invoice.pdf, so anything that is not real PDF bytes used to
     * download as an unopenable "PDF".
     */
    public function handleEMXOrder($order_id, $box_dimension = "Small")
    {
        $box = $box_dimension ?: 'Small';
        $result = app(EmxShipmentService::class)->ship((int) $order_id, $box, false, 'invoice-app');

        switch ($result['status']) {
            case EmxShipmentService::CREATED:
            case EmxShipmentService::EXISTING:
                return $this->show(Order::with('delivery_service')->find($order_id), $box);

            case EmxShipmentService::NOT_FOUND:
                $message = "Invoice saved. Order $order_id was not found, so no shipping label was created.";
                break;

            case EmxShipmentService::NOT_EMX:
                $message = 'Invoice saved. This order does not ship with EMX, so there is no shipping label to print.';
                break;

            case EmxShipmentService::BUSY:
                $message = 'Invoice saved. A shipment for this order is being created right now - try again in a moment.';
                break;

            case EmxShipmentService::REJECTED:
                $message = 'Invoice saved, but EMX rejected the shipment request, so no label was produced.';
                break;

            default:
                $message = 'Invoice saved, but ' . lcfirst($result['message']);
        }

        return response()->json(['label' => false, 'message' => $message]);
    }

    /** Kept for show() and older callers; the logic lives in EmxShipmentService. */
    public function addressWithSpecialInstructions($address, $specialInstructions)
    {
        return app(EmxShipmentService::class)->consigneeAddress($address, $specialInstructions);
    }

    /** Kept for show() and older callers; the logic lives in EmxShipmentService. */
    public function getBoxDimension($box = "Small")
    {
        return app(EmxShipmentService::class)->boxDimensions($box);
    }

    public function printLabel($awb, $labelUrl = null)
    {
        $apiKey = env("EMX_ORDER_CREATE_API_KEY");

        if (!$apiKey) {
            Log::channel('order_emx')->error("❌ EMX API Key missing.");
            return false;
        }

        // EMX returns full URL; use it if provided
        $url = $labelUrl ?? "https://local.epservices.ae/api/Label/print?awb={$awb}";

        Log::channel('order_emx')->info("📄 Fetching EMX Label", [
            'awb' => $awb,
            'url' => $url,
        ]);

        try {
            $response = Http::withoutVerifying()->withHeaders([
                'x-api-key' => $apiKey,
                'Accept'    => 'application/pdf',
            ])->get($url);
        } catch (\Exception $e) {
            Log::channel('order_emx')->error("❌ Failed EMX label API call", [
                'error' => $e->getMessage()
            ]);
            return false;
        }

        if (!$response->successful()) {
            Log::channel('order_emx')->error("❌ EMX Label Download Failed", [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);
            return false;
        }

        // return PDF to your browser for download
        $fileName = $awb ? $awb . '.pdf' : 'invoice.pdf';

        Log::channel('order_emx')->error("FileName $fileName");

        return response($response->body())
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition');


        // Define folder path inside Downloads
        $folderName = "EMX_AWB_NUMBERS"; // folder name
        $folderPath = getenv("USERPROFILE") . "\\Downloads\\{$folderName}";

        // Create folder if it doesn't exist
        if (!is_dir($folderPath)) {
            mkdir($folderPath, 0777, true); // true = recursive
        }

        // File path inside the folder
        $downloadsPath = $folderPath . "\\{$awb}.pdf";

        // Save PDF
        file_put_contents($downloadsPath, $response->body());

        Log::channel('order_emx')->info("📥 Label auto-downloaded: $downloadsPath");
        Log::channel('order_emx')->info("Label auto-downloaded", ['path' => $downloadsPath]);

        return true;
    }

    public function show($order, $box_dimension = "Small")
    {
        $awb = $order->tracking_number;

        $customer =  $order->customer;
        // Address frozen onto this order; fall back to the customer's current one.
        $shipTo = $order->shippingAddress ?? optional($customer)->shipping_address;

        $isCod = $order->payment_method == 'COD' || $order->payment_method == 'cod';

        $dimensions = $this->getBoxDimension($box_dimension ?? "Small");

        $data = [
            // Top Info
            'printed_on' => now()->format('d-M-Y H:i:s') . ' (UTC+04:00) Gulf Standard Time (Dubai)',
            'account_number' => env("EMX_ACCOUNT_NO"),
            'tracking_number' => $awb,

            // Shipper Info
            'shipper_name' => 'Roze Skincare',
            'shipper_country' => 'AE',
            'shipper_city' => 'Dubai',
            'shipper_address' => "DRS JAFFER'S BLDG - SHOP NO 4 - Al Nahdha street - 83481 - Al Souq Al Kabeer",
            'shipper_phone' => '0529048025 0529048025',


            // Receiver Info
            'receiver_name' => $customer->full_name,
            'receiver_country' => 'AE',
            'receiver_city' => $shipTo?->city ?? 'Dubai',
            'receiver_address' =>  $this->addressWithSpecialInstructions($shipTo?->address_1 ?? "No Address given", $order->special_instructions),
            'receiver_phone' => $customer->whatsapp . " " . $customer->phone,

            // Content Details
            'content_type' => 'NonDocument',
            'weight' => '250.0',
            'length' => $dimensions["length"] . '.0',
            'width' => $dimensions["width"] . '.0',
            'height' => $dimensions["height"] . '.0',

            // Shipment & Other Info
            'reference' => (string) ($order->order_id ?? ""),
            // 'payment_type' => 'COD',
            'declared_value' => $order->total,
            'cod_value' => $isCod ? $order->total : "00.00",
            'special_notes' => $order->special_instructions ?? "Fragile handle with care",
            'service_type' => 'None',
            'items' => $order->items,

            /*
             * What each fixed bundle holds - Glow Routine, Combo Pack and the
             * rest. The label already listed the contents of an Any 3 / Any 4
             * from the order line's bundle_note, but a fixed bundle carries no
             * note, so it printed as one line and the packer had no way of
             * knowing what went in the box.
             */
            'bundle_contents' => app(BundleContentsService::class)->all(),
        ];

        $pdf = Pdf::loadView('pdf.awb', compact('data'))->setPaper('A4', 'portrait');

        $content = $pdf->output(); // raw PDF binary

        $fileName = $awb ? $awb . '.pdf' : 'invoice.pdf';

        return response($content)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->header('Access-Control-Expose-Headers', 'Content-Disposition');
    }

    /** Kept for the dispatch:mail command; the logic lives in EmxShipmentService. */
    public function dispatchOrderEmail($customer, $order): void
    {
        app(EmxShipmentService::class)->sendDispatchEmail($customer, $order);
    }
}
