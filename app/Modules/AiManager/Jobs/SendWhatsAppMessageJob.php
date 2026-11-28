<?php

namespace App\Modules\AiManager\Jobs;

use App\Modules\AiManager\Models\WaMessage;
use App\Modules\AiManager\Services\OutboxService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(OutboxService $outbox): void
    {
        $message = WaMessage::query()->find($this->messageId);

        if ($message === null) {
            return;
        }

        $outbox->deliver($message);
    }
}
