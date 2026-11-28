<?php

namespace App\Modules\AiManager\Enums;

enum ContactRole: string
{
    case ADMIN = 'admin';
    case CUSTOMER = 'customer';
    case LOGISTICS = 'logistics';

    public function isStaff(): bool
    {
        return $this === self::ADMIN || $this === self::LOGISTICS;
    }

    public function conversationMode(): ConversationMode
    {
        return $this === self::ADMIN
            ? ConversationMode::ADMIN
            : ConversationMode::COMMERCIAL;
    }
}
