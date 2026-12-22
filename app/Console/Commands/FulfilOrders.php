<?php

namespace App\Console\Commands;

use App\Actions\Shipping\AutoCouriers;
use App\Actions\Shipping\AutoFulfil;
use Illuminate\Console\Command;
use Throwable;

/** Book a courier for every confirmed order nobody has fulfilled yet. */
class FulfilOrders extends Command
{
    protected $signature = 'orders:auto-fulfil';

    protected $description = 'Fulfil confirmed orders and book their couriers';

    public function handle(AutoFulfil $fulfil): int
    {
        $due = $fulfil->due();

        if ($due === null || AutoCouriers::get()->isEmpty()) {
            $this->components->info('Automatic fulfilment is off.');

            return self::SUCCESS;
        }

        $booked = 0;

        foreach ($due->get() as $order) {
            try {
                $booked += $fulfil->handle($order) ? 1 : 0;
            } catch (Throwable $e) {
                // One bad order must not hold up the rest.
                report($e);
            }
        }

        $this->components->info("Fulfilled {$booked} order(s).");

        return self::SUCCESS;
    }
}
