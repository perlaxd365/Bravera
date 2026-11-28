<?php

namespace App\Modules\AiManager\Models;

use App\Modules\AiManager\Enums\RunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentRun extends Model
{
    protected $fillable = [
        'wa_message_id',
        'status',
        'attempts',
        'lease_owner',
        'lease_until',
        'model',
        'tokens_in',
        'tokens_out',
        'cost',
        'latency_ms',
        'error',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'attempts' => 'integer',
            'lease_until' => 'datetime',
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
            'cost' => 'decimal:6',
            'latency_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WaMessage::class, 'wa_message_id');
    }

    public function toolCalls(): HasMany
    {
        return $this->hasMany(AgentToolCall::class);
    }

    public function scopePending($query)
    {
        return $query->where('status', RunStatus::PENDING->value);
    }

    public function isLeasable(): bool
    {
        return $this->status === RunStatus::PENDING
            && ($this->lease_until === null || $this->lease_until->isPast());
    }
}
