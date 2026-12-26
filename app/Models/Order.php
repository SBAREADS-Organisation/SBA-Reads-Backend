<?php

namespace App\Models;

use App\Services\Dashboard\DashboardCacheService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Order extends Model
{
    /** @use HasFactory<\Database\Factories\OrderFactory> */
    use HasFactory;

    public static function generateTrackingNumber()
    {
        return 'TRK-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(6));
    }

    protected $fillable = [
        'user_id',
        'total_amount',
        'platform_fee_amount',
        'status',
        'payout_status',
        'transaction_id',
        'tracking_number',
        'delivery_address_id',
        'delivered_at',
        'currency',
        'delivery_type',
        'contact_name',
        'contact_phone',
        'delivery_state',
        'delivery_country',
        'shipping_cost',
        'shipping_cost_usd',
        'channel',
        'shipped_at',
        'shipping_note',
        'refunded_at',
        'cancel_reason',
        'paid_at',
        'ships_from',
        'qc_passed_at',
        'late_alerted_at',
        'print_kind',
        'print_meta',
    ];

    /** Orders placed in the website's SBA Reads Bookstore. */
    public function isBookstore(): bool
    {
        return $this->channel === 'bookstore';
    }

    /** Printed paperbacks of authors' books, printed at the SBA Reads hub. */
    public function isPrint(): bool
    {
        return $this->channel === \App\Services\Print\PrintOrders::CHANNEL;
    }

    protected function casts(): array
    {
        return [
            'transaction_id' => 'string',
            'delivered_at' => 'datetime',
            'shipped_at' => 'datetime',
            'refunded_at' => 'datetime',
            'paid_at' => 'datetime',
            'ships_from' => 'date',
            'qc_passed_at' => 'datetime',
            'late_alerted_at' => 'datetime',
            'print_meta' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function transaction()
    {
        return $this->belongsTo(Transaction::class, 'transaction_id', 'id');
    }

    public function deliveryAddress()
    {
        return $this->belongsTo(Address::class);
    }

    protected static function booted()
    {
        static::created(function ($order) {
            DashboardCacheService::clearAdminDashboard();
        });

        static::updated(function ($order) {
            DashboardCacheService::clearAdminDashboard();
            foreach ($order->items as $item) {
                foreach ($item->book->authors as $author) {
                    DashboardCacheService::clearAuthorDashboard($author->id);
                }
            }
        });
    }
}
