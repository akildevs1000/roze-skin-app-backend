<?php

namespace App\Console\Commands;

use App\Services\EmxShipmentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Show exactly what EMX would receive for an order - without sending it.
 *
 * This used to assemble its own copy of the request, and the copy had drifted
 * from the real one in six places: AWBOnly instead of AWBAndLabel, a
 * placeholder reference instead of the order number, a COD amount on prepaid
 * orders, no declared value or commodity, the wrong shipper zip, and the
 * customer's current address instead of the one frozen on the order. A check
 * that passes on a request nobody sends proves nothing, so it now runs the
 * real booking path in dry-run mode: the same decisions (not EMX, already
 * booked) and the same request body, stopped before anything leaves.
 */
class TestEMXOrderPayload extends Command
{
    protected $signature = 'test:emx-payload {order_id} {box_dimension=Small}';
    protected $description = 'Show the EMX request for an order without sending it';

    public function handle(EmxShipmentService $emx)
    {
        $orderId = (int) $this->argument('order_id');
        $box = (string) $this->argument('box_dimension');

        $this->info('DRY RUN - nothing is sent to EMX.');

        $result = $emx->ship($orderId, $box, true, 'artisan test:emx-payload');

        $this->line("Result: {$result['status']} - {$result['message']}");

        if ($result['awb']) {
            $this->line("AWB on the order: {$result['awb']}");
        }

        if (isset($result['payload'])) {
            $json = json_encode($result['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->line($json);

            Log::channel('order_emx')->info('TEST EMX PAYLOAD (NO API CALL):');
            Log::channel('order_emx')->info($json);
        }

        return 0;
    }
}
