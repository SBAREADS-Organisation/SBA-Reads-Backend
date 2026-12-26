<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A discount code an author made for their paperback: a percentage off the cover price. */
class PrintDiscount extends Model
{
    protected $fillable = ['print_edition_id', 'code', 'percent', 'max_uses', 'used_count', 'expires_at', 'active'];

    protected $casts = [
        'percent' => 'integer',
        'max_uses' => 'integer',
        'used_count' => 'integer',
        'expires_at' => 'datetime',
        'active' => 'boolean',
    ];

    public function edition(): BelongsTo
    {
        return $this->belongsTo(PrintEdition::class, 'print_edition_id');
    }

    /** Why the code can't be used now, or null when it can. */
    public function problem(): ?string
    {
        if (! $this->active) {
            return 'This discount code is switched off.';
        }
        if ($this->expires_at && $this->expires_at->isPast()) {
            return 'This discount code has expired.';
        }
        if ($this->max_uses !== null && $this->used_count >= $this->max_uses) {
            return 'This discount code has been used up.';
        }

        return null;
    }
}
