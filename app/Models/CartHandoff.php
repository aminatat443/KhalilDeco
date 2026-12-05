<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartHandoff extends Model
{
    protected $fillable = [
        'token_hash',
        'guest_cart_id',
        'user_id',
        'items',
        'destination',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function guestCart(): BelongsTo
    {
        return $this->belongsTo(GuestCart::class);
    }
}
