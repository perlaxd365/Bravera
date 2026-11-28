<?php

namespace App\Modules\AiManager\Models;

use App\Modules\AiManager\Enums\ToolRisk;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentToolCall extends Model
{
    protected $fillable = [
        'agent_run_id',
        'tool',
        'risk',
        'arguments',
        'status',
        'idempotency_key',
        'duration_ms',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'risk' => ToolRisk::class,
            'arguments' => 'array',
            'duration_ms' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'agent_run_id');
    }
}
