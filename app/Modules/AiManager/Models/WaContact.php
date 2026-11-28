<?php

namespace App\Modules\AiManager\Models;

use App\Modules\AiManager\Enums\ContactRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WaContact extends Model
{
    protected $fillable = [
        'wa_id',
        'phone',
        'name',
        'role',
        'is_authorized',
        'is_personal',
        'opt_in',
        'opt_out_at',
        'blocked_at',
        'last_message_at',
    ];

    protected function casts(): array
    {
        return [
            'role' => ContactRole::class,
            'is_authorized' => 'boolean',
            'is_personal' => 'boolean',
            'opt_in' => 'boolean',
            'opt_out_at' => 'datetime',
            'blocked_at' => 'datetime',
            'last_message_at' => 'datetime',
        ];
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(WaConversation::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === ContactRole::ADMIN && $this->is_authorized;
    }

    public function scopeAuthorized($query)
    {
        return $query->where('is_authorized', true);
    }
}
