<?php

namespace App\Modules\AiManager\Enums;

enum ToolRisk: string
{
    case READ = 'read';
    case ORDINARY = 'ordinary';
    case SENSITIVE = 'sensitive';
}
