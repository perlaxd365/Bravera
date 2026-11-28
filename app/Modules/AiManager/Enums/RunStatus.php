<?php

namespace App\Modules\AiManager\Enums;

enum RunStatus: string
{
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case DONE = 'done';
    case FAILED = 'failed';
    case SKIPPED = 'skipped';
}
