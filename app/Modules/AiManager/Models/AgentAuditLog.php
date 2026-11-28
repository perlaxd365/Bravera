<?php

namespace App\Modules\AiManager\Models;

use Illuminate\Database\Eloquent\Model;

class AgentAuditLog extends Model
{
    protected $fillable = [
        'actor',
        'action',
        'entity_type',
        'entity_id',
        'before',
        'after',
        'ip',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }
}
