<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    /** @use HasFactory<\Database\Factories\OrderItemFactory> */
    use HasFactory;

    protected $fillable = [
        'order_id',
        'book_id',
        'author_id',
        'quantity',
        'unit_price',
        'total_price',
        'author_payout_amount',
        'platform_fee_amount',
        'payout_status', // 'pending', 'paid', 'failed'
        'payout_error', // Error message if payout fails
        'total_price_usd',
        'author_payout_amount_usd',
        'platform_fee_amount_usd',
        'bookstore_format_id',
        'format_name',
        'print_edition_id',
        'unit_print_cost',
        'print_files',
        'discount_amount',
        'affiliate_user_id',
        'affiliate_amount',
    ];

    protected $casts = [
        'unit_price' => 'float',
        'print_files' => 'array',
        'discount_amount' => 'float',
        'affiliate_amount' => 'float',
        'total_price' => 'float',
        'author_payout_amount' => 'float',
        'platform_fee_amount' => 'float',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function printEdition()
    {
        return $this->belongsTo(PrintEdition::class);
    }

    public function book()
    {
        // An order line can be a printed Bookstore book, which ordinary book queries leave out.
        return $this->belongsTo(Book::class)->withoutGlobalScope(Book::CATALOGUE);
    }

    public function bookstoreFormat()
    {
        return $this->belongsTo(BookstoreFormat::class);
    }


    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
