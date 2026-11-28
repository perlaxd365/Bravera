<?php

namespace App\Modules\AiManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentMemory extends Model
{
    protected $fillable = [
        'wa_conversation_id',
        'summary',
        'facts',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'facts' => 'array',
            'version' => 'integer',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }
}
