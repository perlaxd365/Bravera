<?php

namespace App\Modules\AiManager\Models;

use App\Modules\AiManager\Enums\MessageDirection;
use App\Modules\AiManager\Enums\MessageStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WaMessage extends Model
{
    protected $fillable = [
        'wa_conversation_id',
        'wa_message_id',
        'direction',
        'type',
        'body',
        'media',
        'status',
        'error',
        'raw',
        'sent_at',
        'delivered_at',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'status' => MessageStatus::class,
            'media' => 'array',
            'raw' => 'array',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }

    public function run(): HasOne
    {
        return $this->hasOne(AgentRun::class);
    }

    public function scopeInbound($query)
    {
        return $query->where('direction', MessageDirection::INBOUND->value);
    }

    public function scopeOutbound($query)
    {
        return $query->where('direction', MessageDirection::OUTBOUND->value);
    }
}
