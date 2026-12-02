<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One printed edition of a bookstore book (Paperback, Hardback...), with its prices and stock. */
class BookstoreFormat extends Model
{
    protected $fillable = ['book_id', 'name', 'price_ngn', 'price_usd', 'stock_quantity', 'stock_reserved', 'position'];

    protected function casts(): array
    {
        return [
            'price_ngn' => 'float',
            'price_usd' => 'float',
            'stock_quantity' => 'integer',
            'stock_reserved' => 'integer',
            'position' => 'integer',
        ];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class)->withoutGlobalScope(Book::CATALOGUE);
    }

    /** Copies that can still be bought right now. */
    public function available(): int
    {
        return max(0, $this->stock_quantity - $this->stock_reserved);
    }
}
