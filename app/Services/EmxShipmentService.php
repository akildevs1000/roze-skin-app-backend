<?php

namespace App\Services;

use App\Http\Controllers\OrderController;
use App\Jobs\SendEmail;
use App\Models\Order;
use App\Models\Template;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Booking an EMX shipment for an order - the one place it happens.
 *
 * This used to live inside InvoiceController::handleEMXOrder(), reachable only
 * by converting an order to an invoice in this app. The new panel at
 * v2.rozeskin.com reads the same database and needs to book shipments too.
 * Copying the code across would have given two implementations to keep in
 * step, and - worse - two apps booking against the same orders with nothing
 * coordinating them. Both apps now come here: this app directly, v2 through
 * EmxShipmentController.
 *
 * The coordination is the reason this exists. The old flow was
 * check-then-act: read tracking_number, and if it was empty, spend a few
 * seconds calling EMX, then save the AWB. Two requests for the same order
 * inside that window both saw "no AWB" and both booked one - two AWBs, two
 * pickups, two drivers at the door and the courier charge twice. With one
 * app that needed a double-click; with two apps working the same orders it
 * becomes ordinary. ship() now takes a PostgreSQL advisory lock on the order
 * and checks tracking_number again only once it holds the lock, so exactly
 * one request can ever book a given order.
 */
class EmxShipmentService
{
    /**
     * Advisory lock namespace for EMX bookings. The lock is taken as the pair
     * (this, order id), so it cannot collide with any other advisory lock that
     * uses a different first number. Nothing else in this database uses one.
     */
    public const LOCK_NAMESPACE = 71770;

    /** Results of ship(). Every caller maps these to its own wording. */
    public const CREATED   = 'created';    // booked now; AWB saved on the order
    public const EXISTING  = 'existing';   // already had an AWB; nothing sent to EMX
    public const DRY_RUN   = 'dry_run';    // request built and returned, nothing sent
    public const NOT_FOUND = 'not_found';
    public const NOT_EMX   = 'not_emx';    // delivery service is not EMX
    public const BUSY      = 'busy';       // another request is booking this order right now
    public const REJECTED  = 'rejected';   // EMX answered with an error
    public const FAILED    = 'failed';     // could not reach EMX, or its answer was unusable

    public const BOXES = ['Small', 'Medium', 'Large'];

    /**
     * Book the order with EMX unless it already has a shipment.
     *
     * @return array{status:string, awb:?string, message:string, payload?:array}
     */
    public function ship(int $orderId, string $box = 'Small', bool $dryRun = false, string $source = 'invoice-app'): array
    {
        $box = in_array($box, self::BOXES, true) ? $box : 'Small';

        $this->log()->info("EMX Payload Start: $orderId", ['source' => $source, 'dry_run' => $dryRun]);

        $order = Order::with(['delivery_service', 'customer'])->find($orderId);

        if (! $order) {
            $this->log()->info("Order not found: $orderId");
            return $this->result(self::NOT_FOUND, null, "Order $orderId was not found.");
        }

        if (optional($order->delivery_service)->name !== 'EMX') {
            return $this->result(self::NOT_EMX, null, 'This order does not ship with EMX.');
        }

        if (self::hasAwb($order->tracking_number)) {
            $this->log()->info("Skipping EMX Shipment because awbNumber is already sent to EMX: {$order->tracking_number}");
            return $this->result(self::EXISTING, (string) $order->tracking_number, 'This order already has an EMX shipment.');
        }

        if ($dryRun) {
            $payload = $this->buildPayload($order, $box);
            $this->log()->info("EMX dry run - nothing sent: $orderId", ['source' => $source]);

            return $this->result(self::DRY_RUN, null, 'Checked only - nothing was sent to EMX.') + ['payload' => $payload];
        }

        /* Non-blocking on purpose: a second request is told the booking is in
           progress rather than queued up behind it, so it cannot go on to book
           the same order the moment the first one lets go. */
        if (! $this->lock($orderId)) {
            $this->log()->warning("EMX booking already in progress for order $orderId - refused a second one", ['source' => $source]);
            return $this->result(self::BUSY, null, 'A shipment for this order is being created right now. Try again in a moment.');
        }

        try {
            /* The check that makes the lock worth having. Read fresh from the
               database, not from $order: another request may have booked and
               saved an AWB between our first look and getting the lock. */
            $current = Order::whereKey($orderId)->value('tracking_number');
            if (self::hasAwb($current)) {
                $this->log()->info("Order $orderId was booked by another request while this one waited - not booking again: $current");
                return $this->result(self::EXISTING, (string) $current, 'This order already has an EMX shipment.');
            }

            return $this->book($order, $box, $source);
        } finally {
            $this->unlock($orderId);
        }
    }

    /** Send the order to EMX and save the AWB it returns. Caller holds the lock. */
    private function book(Order $order, string $box, string $source): array
    {
        $orderId = $order->id;
        $data = $this->buildPayload($order, $box);

        $this->log()->info('EMX Payload');
        $this->log()->info(json_encode($data, JSON_PRETTY_PRINT));

        try {
            $response = Http::withOptions([
                'max_body_length'    => -1,
                'max_content_length' => -1,
            ])->withHeaders([
                'Content-Type' => 'application/json',
                'x-api-key'    => env('EMX_ORDER_CREATE_API_KEY'),
            ])->post(env('EMX_BASE_URL') . '/Shipments/create', $data);
        } catch (\Throwable $e) {
            $this->log()->error('EMX API request failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $this->log()->info("EMX Payload End: $orderId");

            return $this->result(self::FAILED, null, 'The EMX request failed, so no shipment was created.');
        }

        if (! $response->successful()) {
            $this->log()->error('EMX API returned an error', ['status' => $response->status(), 'body' => $response->body()]);
            $this->log()->info("EMX Payload End: $orderId");

            return $this->result(self::REJECTED, null, 'EMX rejected the shipment request, so no shipment was created.');
        }

        $body = $response->json() ?? [];
        $this->log()->info('EMX API request successful', ['response' => json_encode($body)]);
        $this->log()->info("EMX Payload End: $orderId");

        $awb = trim((string) ($body['awbNumber'] ?? ''));

        /* tracking_number is a bigint column. An AWB that is missing or not
           digits cannot be stored - and EMX may still have booked it. That is
           the one outcome worth shouting about: the raw answer is logged so
           the shipment can be traced and entered by hand. */
        if (! ctype_digit($awb)) {
            $this->log()->critical("EMX accepted order $orderId but returned no usable AWB - check EMX before booking again", [
                'awbNumber' => $body['awbNumber'] ?? null,
                'response'  => $body,
                'source'    => $source,
            ]);

            return $this->result(self::FAILED, null, 'EMX answered without an AWB number. Check the EMX portal before trying again - it may already be booked.');
        }

        /* Conditional write as a second safety net: only fill an empty slot,
           never overwrite an AWB that is already there. */
        $saved = Order::whereKey($orderId)
            ->where(fn ($q) => $q->whereNull('tracking_number')->orWhere('tracking_number', 0))
            ->update(['tracking_number' => $awb]);

        if (! $saved) {
            $this->log()->critical("EMX booked order $orderId as $awb but the order already had an AWB - possible duplicate shipment", [
                'existing' => Order::whereKey($orderId)->value('tracking_number'),
                'new_awb'  => $awb,
                'source'   => $source,
            ]);
        }

        $order->tracking_number = $awb;

        $this->log()->info('📦 EMX Shipment Created', [
            'awb'      => $awb,
            'labelUrl' => $body['labelUrl'] ?? null,
            'source'   => $source,
        ]);

        $this->sendDispatchEmail($order->customer, $order);

        return $this->result(self::CREATED, $awb, "EMX shipment created - AWB $awb.");
    }

    /**
     * The request body EMX receives. Public so the dry run and the
     * test:emx-payload command show exactly what a real booking would send.
     */
    public function buildPayload(Order $order, string $box = 'Small'): array
    {
        $customer = $order->customer;
        // Address frozen onto this order; fall back to the customer's current one.
        $shipTo = $order->shippingAddress ?? optional($customer)->shipping_address;
        $isCod  = self::isCod($order);

        return [
            'weight' => [
                'value' => 250,
                'unit'  => 'Grams',
            ],

            'shipper' => [
                'contact' => [
                    'name'         => 'Roze Skincare',
                    'mobileNumber' => '0529048025',
                    'phoneNumber'  => '0529048025',
                    'emailAddress' => 'rozeskincaredubai@gmail.com',
                    'companyName'  => 'Roze Skincare',
                ],
                'address' => [
                    'line1'       => "DRS JAFFER'S BLDG - SHOP NO 4 - Al Nahdha street - 83481 - Al Souq Al Kabeer",
                    'city'        => 'Dubai',
                    'countryCode' => 'AE',
                    'zipCode'     => '83481',
                ],
            ],

            /* Both of the customer's numbers go across as separate contacts,
               so the driver has a second way to reach them. */
            'consignee' => [
                'contact' => [
                    'name'         => optional($customer)->full_name,
                    'mobileNumber' => optional($customer)->whatsapp,
                    'phoneNumber'  => optional($customer)->phone,
                    'emailAddress' => optional($customer)->email ?? 'test@test.com',
                    'companyName'  => optional($customer)->full_name,
                ],
                'address' => [
                    'line1'       => $this->consigneeAddress($shipTo?->address_1 ?? 'No Address given', $order->special_instructions),
                    'city'        => $shipTo?->city ?? 'No City given',
                    'countryCode' => 'AE',
                    'zipCode'     => '00000',
                ],
            ],

            'dimensions' => $this->boxDimensions($box),

            'account' => [
                'number' => env('EMX_ACCOUNT_NO'),
            ],

            'productCode'      => 'Domestic',
            'serviceType'      => 'None',
            'printType'        => 'AWBAndLabel', // LabelOnly (not working), AWBOnly, AWBAndLabel, None
            'numberOfPieces'   => 1,
            'referenceNumber1' => (string) ($order->order_id ?? ''),
            'specialNotes'     => $order->special_instructions ?? 'Fragile handle with care',
            'deliveryType'     => 'DoorToDoor',
            'contentType'      => 'NonDocument',

            'isCod' => $isCod,

            'commodityDescription' => 'Medicine',

            'declaredValue' => [
                'amount'   => $order->total,
                'currency' => $order->currency ?? 'AED',
            ],

            'coDAmount' => [
                'amount'   => $isCod ? $order->total : '00.00',
                'currency' => $order->currency ?? 'AED',
            ],
        ];
    }

    /** The delivery address with any special instructions in brackets after it. */
    public function consigneeAddress($address, $specialInstructions): string
    {
        $specialInstructions = trim((string) $specialInstructions);

        if ($specialInstructions === '') {
            return (string) $address;
        }

        return "{$address} ({$specialInstructions})";
    }

    /** Box sizes as EMX wants them; anything unrecognised is treated as Small. */
    public function boxDimensions($box = 'Small'): array
    {
        $sizes = [
            'Small'  => ['length' => 23, 'width' => 14, 'height' => 4,  'unit' => 'Centimetre'],
            'Medium' => ['length' => 35, 'width' => 20, 'height' => 15, 'unit' => 'Centimetre'],
            'Large'  => ['length' => 75, 'width' => 35, 'height' => 35, 'unit' => 'Centimetre'],
        ];

        return $sizes[$box] ?? $sizes['Small'];
    }

    /** Tell the customer their order is on its way. */
    public function sendDispatchEmail($customer, $order): void
    {
        $templates = Template::whereActionId(['action_id' => Template::ORDER_DISPATCHED])->orderBy('id', 'desc')->get();

        if (! count($templates)) {
            return;
        }

        $messageData = (new OrderController)->prepareMessage($templates, $customer, $order);

        if (empty($messageData['email'])) {
            return;
        }

        $recipient = trim((string) optional($customer)->email);

        /* Addresses get typed in by hand and arrive with stray spaces -
           "rekha.Nirbhay @gmail.com" is a real one from this shop's data.
           Gmail answers 553 and the mailer throws, which used to take the
           whole convert-to-invoice down with it. An address nobody can send
           to is a customer-record problem, not a reason to refuse to invoice
           the order, so it is logged and skipped. */
        if ($recipient === '' || ! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $this->log()->warning('Dispatch email skipped - address is not usable', [
                'order_id'  => optional($order)->order_id,
                'recipient' => $recipient,
            ]);
            return;
        }

        $emailPayload = [
            'recipient' => $recipient,
            'text'      => $messageData['email'],
            'subject'   => 'Order Dispatched',
        ];

        SendEmail::dispatch($emailPayload);

        $this->log()->info('EMX API Email Dispatch Request', $emailPayload);
    }

    public static function isCod(Order $order): bool
    {
        return in_array($order->payment_method, ['COD', 'cod'], true);
    }

    /**
     * Whether a tracking_number holds a real AWB. The column is a bigint, and
     * InvoiceController::update() writes 0 when the field is left blank, so 0
     * means "none" exactly as NULL does.
     */
    public static function hasAwb($value): bool
    {
        $value = trim((string) $value);

        return $value !== '' && $value !== '0';
    }

    private function lock(int $orderId): bool
    {
        $row = DB::selectOne('SELECT pg_try_advisory_lock(?, ?) AS got', [self::LOCK_NAMESPACE, $orderId]);

        return (bool) ($row->got ?? false);
    }

    private function unlock(int $orderId): void
    {
        try {
            DB::selectOne('SELECT pg_advisory_unlock(?, ?)', [self::LOCK_NAMESPACE, $orderId]);
        } catch (\Throwable $e) {
            // The lock belongs to this connection and goes with it when the
            // request ends, so a failed unlock cannot strand the order.
            $this->log()->warning("Could not release EMX lock for order $orderId: " . $e->getMessage());
        }
    }

    private function result(string $status, ?string $awb, string $message): array
    {
        return ['status' => $status, 'awb' => $awb, 'message' => $message];
    }

    private function log()
    {
        return Log::channel('order_emx');
    }
}
