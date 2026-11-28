<?php

namespace App\Modules\AiManager\Enums;

enum ConversationMode: string
{
    case ADMIN = 'admin';
    case COMMERCIAL = 'commercial';

    public function label(): string
    {
        return $this === self::ADMIN ? 'Administración' : 'Comercial';
    }
}
