<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use App\Services\Dashboard\DashboardCacheService;


class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected $guard_name = 'api';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'default_login',
        'first_name',
        'username',
        'bio',
        'pronouns',
        'last_name',
        'status',
        'account_type',
        'settings',
        'preferences',
        'profile_picture',
        'kyc_account_id',
        'kyc_customer_id',
        'kyc_provider',
        'kyc_metadata',
        'kyc_status',
        'profile_info',
        'last_login_at',
        'mfa_secret',
        'mfa_recovery_codes',
        'deleted',
        'archived',
        'device_token',
        'voice_sample_url',
        'elevenlabs_voice_id',
        'voice_status',
        'paystack_recipient_code',
        'payout_method',
        'bank_name',
        'bank_account_name',
        'bank_account_number',
        'bank_code',
        'ai_review_status',
        'ai_review_notes',
        'ai_review_confidence',
        'ai_reviewed_at',
        'wallet_balance',
        'date_of_birth',
        'referred_by_code',
        'weekly_payout',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
        'mfa_recovery_codes',
        'device_token',
        'roles',
        'permissions',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'profile_info' => 'array',
            'last_login_at' => 'datetime',
            'settings' => 'array',
            'preferences' => 'array',
            'profile_picture' => 'array',
            'kyc_metadata' => 'array',
            'mfa_recovery_codes' => 'array',
            'ai_reviewed_at' => 'datetime',
            'weekly_payout' => 'boolean',
        ];
    }

    protected $with = [];

    public function media()
    {
        return $this->morphMany(MediaUpload::class, 'mediable');
    }

    public function avatar()
    {
        return $this->morphOne(MediaUpload::class, 'mediable')->where('context', 'user_avatar');
    }

    public function kycInfo()
    {
        return $this->hasOne(UserKycInfo::class);
    }

    /**
     * Get the professional profile associated with the user.
     */
    public function professionalProfile()
    {
        return $this->hasOne(ProfessionalProfile::class);
    }

    // One-to-many relationship: User has many payment methods
    public function paymentMethods()
    {
        return $this->hasMany(PaymentMethod::class);
    }

    public function bookmarks()
    {
        return $this->belongsToMany(Book::class, 'book_user_bookmarks')->withTimestamps();
    }

    public function authoredBooks()
    {
        return $this->belongsToMany(Book::class, 'book_authors', 'author_id', 'book_id');
    }

    public function books()
    {
        return $this->belongsToMany(Book::class, 'book_authors', 'author_id', 'book_id')->withTimestamps();
    }

    /**
     * Get the social accounts associated with the user.
     */
    public function socialAccounts()
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function activeSubscription()
    {
        return $this->hasOne(UserSubscription::class)->where('status', 'active');
    }

    public function subscriptions()
    {
        return $this->hasMany(UserSubscription::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function deliveryAddresses()
    {
        return $this->hasMany(Address::class);
    }

    /**
     * The user's “default” delivery address.
     */
    public function defaultDeliveryAddress()
    {
        return $this->deliveryAddresses()->where('is_default', true)->first();
    }

    public function linkedAccount(): HasOne
    {
        return $this->hasOne(LinkedAccount::class, 'user_id');
    }

    /**
     * Is user an author?
     */
    public function isAuthor(): bool
    {
        return $this->account_type === 'author';
    }

    /**
     * Is user an admin?
     */
    public function isAdmin(): bool
    {
        return in_array($this->account_type, ['admin', 'manager']);
    }

    /**
     * Is user an superadmin?
     */
    public function isSuperAdmin(): bool
    {
        return $this->account_type === 'superadmin';
    }

    /**
     * Is user a reader?
     */
    public function isReader(): bool
    {
        return $this->account_type === 'reader';
    }

    /**
     * Get all payments/transactions for the user.
     */
    public function payments()
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Optionally, get only successful payments (helper relationship).
     */
    public function successfulPayments()
    {
        return $this->payments()->where('status', 'succeeded');
    }

    /**
     * Optionally, get only failed payments (helper relationship).
     */
    public function failedPayments()
    {
        return $this->payments()->where('status', 'failed');
    }

    /**
     * Automatically hash password when setting it
     */
    // public function setPasswordAttribute($value)
    // {
    //     $this->attributes['password'] = $value;
    // }

    public function kycVerifications(): HasMany
    {
        return $this->hasMany(KYCVerification::class);
    }

    public function digitalBookPurchases(): HasMany
    {
        return $this->hasMany(DigitalBookPurchase::class);
    }

    public function purchasedBooks(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_user', 'user_id', 'book_id')->withTimestamps();
    }

    //readingProgress
    public function readingProgress(): HasMany
    {
        return $this->hasMany(ReadingProgress::class);
    }

    /**
     * Get all Stripe payouts for the user.
     */
    public function stripePayouts(): HasMany
    {
        return $this->hasMany(StripePayout::class);
    }

    /**
     * Get successful Stripe payouts.
     */
    public function successfulStripePayouts(): HasMany
    {
        return $this->stripePayouts()->where('status', 'paid');
    }

    /**
     * Get pending Stripe payouts.
     */
    public function pendingStripePayouts(): HasMany
    {
        return $this->stripePayouts()->where('status', 'pending');
    }

    /**
     * Get failed Stripe payouts.
     */
    public function failedStripePayouts(): HasMany
    {
        return $this->stripePayouts()->where('status', 'failed');
    }

    protected static function booted()
    {
        static::created(function ($user) {
            try {
                DashboardCacheService::clearAdminDashboard();
            } catch (\Throwable) {}
        });

        static::updated(function ($user) {
            try {
                DashboardCacheService::clearAdminDashboard();
                if ($user->account_type === 'author') {
                    DashboardCacheService::clearAuthorDashboard($user->id);
                }
            } catch (\Throwable) {}
        });
    }
}
