<?php

namespace App\Modules\AiManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentApproval extends Model
{
    protected $fillable = [
        'wa_contact_id',
        'action',
        'payload',
        'code_hash',
        'status',
        'expires_at',
        'confirmed_at',
        'confirmed_by',
    ];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(WaContact::class, 'wa_contact_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending' && $this->expires_at->isFuture();
    }
}
