<?php

namespace App\Modules\AiManager\Models;

use App\Modules\AiManager\Enums\ConversationMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class WaConversation extends Model
{
    protected $fillable = [
        'wa_contact_id',
        'mode',
        'status',
        'window_expires_at',
        'last_message_at',
        'message_count',
        'handoff_at',
    ];

    protected function casts(): array
    {
        return [
            'mode' => ConversationMode::class,
            'window_expires_at' => 'datetime',
            'last_message_at' => 'datetime',
            'handoff_at' => 'datetime',
            'message_count' => 'integer',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(WaContact::class, 'wa_contact_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WaMessage::class);
    }

    public function memory(): HasOne
    {
        return $this->hasOne(AgentMemory::class);
    }

    public function isWithinServiceWindow(): bool
    {
        return $this->window_expires_at !== null
            && $this->window_expires_at->isFuture();
    }
}
