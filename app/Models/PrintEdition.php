<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paperback edition of an author's book, printed on demand at the SBA Reads hub. */
class PrintEdition extends Model
{
    public const DRAFT = 'draft';
    public const LIVE = 'live';
    public const PAUSED = 'paused';

    protected $fillable = [
        'book_id', 'user_id', 'size', 'pages', 'interior_key', 'interior_check', 'cover_key', 'cover_check',
        'price', 'isbn', 'status', 'terms_accepted_at', 'published_at',
        'release_at', 'affiliate_percent', 'isbn_source',
    ];

    protected $casts = [
        'pages' => 'integer',
        'interior_check' => 'array',
        'cover_check' => 'array',
        'price' => 'decimal:2',
        'terms_accepted_at' => 'datetime',
        'published_at' => 'datetime',
        'release_at' => 'datetime',
        'affiliate_percent' => 'integer',
    ];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** A pre-order: readers can order now and copies are printed from the release date. */
    public function isPreorder(): bool
    {
        return $this->release_at !== null && $this->release_at->isFuture();
    }

    public function discounts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PrintDiscount::class);
    }

    public function interiorPassed(): bool
    {
        return $this->interior_key && ($this->interior_check['passed'] ?? false);
    }

    public function coverPassed(): bool
    {
        return $this->cover_key && ($this->cover_check['passed'] ?? false);
    }
}
