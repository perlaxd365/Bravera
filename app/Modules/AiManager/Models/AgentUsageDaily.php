<?php

namespace App\Modules\AiManager\Models;

use Illuminate\Database\Eloquent\Model;

class AgentUsageDaily extends Model
{
    protected $table = 'agent_usage_daily';

    protected $fillable = [
        'usage_date',
        'provider',
        'model',
        'runs',
        'tokens_in',
        'tokens_out',
        'cost',
    ];

    protected function casts(): array
    {
        return [
            'usage_date' => 'date',
            'runs' => 'integer',
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
            'cost' => 'decimal:6',
        ];
    }
}
