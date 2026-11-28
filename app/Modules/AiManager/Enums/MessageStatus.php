<?php

namespace App\Modules\AiManager\Enums;

enum MessageStatus: string
{
    case RECEIVED = 'received';
    case QUEUED = 'queued';
    case SENT = 'sent';
    case DELIVERED = 'delivered';
    case READ = 'read';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';

    public function isFinal(): bool
    {
        return in_array($this, [
            self::SENT,
            self::DELIVERED,
            self::READ,
            self::FAILED,
            self::SKIPPED,
        ], true);
    }
}
