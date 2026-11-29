<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\ShalomTrackingService;
use Illuminate\Console\Command;

class SyncShalomTracking extends Command
{
    protected $signature = 'shalom:sync {--limit=200}';

    protected $description = 'Actualiza el seguimiento (tracking) de los pedidos con datos de Shalom.';

    public function handle(ShalomTrackingService $service): int
    {
        $orders = Order::query()
            ->whereNotNull('shalom_order_number')
            ->whereNotNull('shalom_order_code')
            ->whereNull('shalom_stage_override')
            ->where(function ($query) {
                $query->whereNull('shalom_arrived_at')
                    ->orWhereNull('shalom_tracking_checked_at')
                    ->orWhere('shalom_tracking_checked_at', '<', now()->subHours(2));
            })
            ->latest('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $updated = 0;
        $failed = 0;

        foreach ($orders as $order) {
            $tracking = $service->track($order->shalom_order_number, $order->shalom_order_code);

            if ($tracking === null) {
                $failed++;

                continue;
            }

            $order->updateQuietly([
                'shalom_tracking' => $tracking,
                'shalom_tracking_checked_at' => now(),
                'shalom_arrived_at' => in_array($tracking['stage'], ['destino', 'entregado'], true) && ! $order->shalom_arrived_at
                    ? now()
                    : $order->shalom_arrived_at,
            ]);

            $updated++;
            usleep(500000);
        }

        $this->info("Seguimiento Shalom: {$updated} actualizados, {$failed} fallidos.");

        return self::SUCCESS;
    }
}
