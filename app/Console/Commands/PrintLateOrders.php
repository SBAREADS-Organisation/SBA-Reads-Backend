<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Creators\CreatorAlerts;
use App\Services\Print\PrintOrders;
use Illuminate\Console\Command;

/**
 * Tells the team about paperback orders that have passed the promised delivery time (Lagos 72 hours, elsewhere
 * 7 business days, from payment or a pre-order's release date) and still aren't delivered. Each order once.
 */
class PrintLateOrders extends Command
{
    protected $signature = 'print:late-orders';

    protected $description = 'Alert the team about paperback orders that are late';

    public function handle(): int
    {
        $late = PrintOrders::late()->whereNull('late_alerted_at')->values();
        if ($late->isEmpty()) {
            $this->info('No late paperback orders.');

            return self::SUCCESS;
        }
        $lines = $late->map(function (Order $o) {
            $stage = $o->status === 'paid' ? 'not started' : ($o->shipped_at ? 'shipped, not delivered' : ($o->qc_passed_at ? 'packed, not shipped' : 'printing'));

            return $o->tracking_number . ' (' . $o->delivery_state . ', ' . $stage . ', due ' . PrintOrders::dueBy($o)->format('j M H:i') . ')';
        });
        CreatorAlerts::send($late->count() . ' paperback ' . ($late->count() === 1 ? 'order is' : 'orders are') . ' past the promised delivery time', [
            'orders' => $lines->implode('; '),
            'what to do' => 'Open Print jobs in the admin (Late tab), move them on, and contact the readers if needed.',
        ]);
        Order::whereIn('id', $late->pluck('id'))->update(['late_alerted_at' => now()]);
        $this->info('Alerted about ' . $late->count() . ' late orders.');

        return self::SUCCESS;
    }
}
