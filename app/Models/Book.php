<?php

namespace App\Models;

use App\Services\Dashboard\DashboardCacheService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Book extends Model
{
    /** @use HasFactory<\Database\Factories\BookFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'title',
        'sub_title',
        'slug',
        'author_id',
        'description',
        'isbn',
        'product_id',
        'audio_product_id',
        'table_of_contents',
        'tags',
        'category',
        'genres',
        'publication_date',
        'language',
        'cover_image',
        'format',
        'files',
        'target_audience',
        'pricing',
        'actual_price',
        'discounted_price',
        'currency',
        'availability',
        'views_count',
        'file_size',
        'archived',
        'deleted',
        'stock_quantity',
        'stock_reserved',
        'drm_info',
        'meta_data',
        'publisher',
        'visibility',
        'status',
        'approved_at',
        'approved_by',
        'review_notes',
        'rejection_note',
        'expired_at',
        'audio_status',
        'audio_url',
        'audio_duration',
        'audio_segments',
        'audio_sample_url',
        'elevenlabs_project_id',
        'text_content',
        'is_featured',
        'ranking',
        'audio_price',
        'audio_chapters',
        'ai_review_status',
        'ai_review_notes',
        'ai_review_confidence',
        'ai_reviewed_at',
        'ios_available',
        'physical_price',
        'has_physical',
        'physical_pricing',
        'preorder_url',
        'is_preorder',
        'release_at',
        'is_bookstore',
        'display_author',
        'bookstore_ref',
        'cover_file',
    ];

    /**
     * Name of the global scope that keeps SBA Reads Bookstore (printed, website-only) books out of
     * every ebook and app listing. Bookstore code opts out with withoutGlobalScope(Book::CATALOGUE).
     */
    public const CATALOGUE = 'ebook_catalogue';

    /** Bookstore books, which are hidden from ordinary queries. */
    public static function bookstore(): \Illuminate\Database\Eloquent\Builder
    {
        return static::withoutGlobalScope(self::CATALOGUE)->where('books.is_bookstore', true);
    }

    public function bookstoreFormats(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(BookstoreFormat::class)->orderBy('position')->orderBy('id');
    }

    protected $hidden = [
        'text_content',
        'files',
        'audio_url',
        'audio_segments',
    ];

    /** Whether the readable book file (PDF) has been uploaded. A preorder can be listed before it. */
    public function hasBookFile(): bool
    {
        return ! empty($this->files);
    }

    /**
     * A preorder stays unreleased until its release date AND until the book file is uploaded, so
     * buyers never get an empty book if the date passes before the author uploads it.
     */
    public function isUnreleasedPreorder(): bool
    {
        if (! $this->is_preorder) {
            return false;
        }

        return ($this->release_at && $this->release_at->isFuture()) || ! $this->hasBookFile();
    }

    /**
     * What a buyer pays: the discounted price when it is a real discount, otherwise the list price.
     */

    public function sellingPrice(): float
    {
        $actual = (float) $this->actual_price;
        $discounted = (float) $this->discounted_price;

        return $discounted > 0 && $discounted < $actual ? $discounted : $actual;
    }

    /**
     * Get the attributes that should be casted
     *
     * @return array<string, string>
     */
    protected function casts()
    {
        return [
            'table_of_contents' => 'array',
            'tags' => 'array',
            'category' => 'array',
            'genres' => 'array',
            'publication_date' => 'date',
            'approved_at' => 'date',
            'expired_at' => 'date',
            'language' => 'array',
            'cover_image' => 'json',
            'files' => 'array',
            'target_audience' => 'array',
            'pricing' => 'json',
            'availability' => 'array',
            'actual_price' => 'float',
            'discounted_price' => 'float',
            'drm_info' => 'json',
            'meta_data' => 'json',
            'archived' => 'boolean',
            'deleted' => 'boolean',
            'stock_quantity' => 'integer',
            'stock_reserved' => 'integer',
            'audio_duration' => 'integer',
            'audio_segments' => 'array',
            'is_featured'    => 'boolean',
            'ios_available'   => 'boolean',
            'ranking'         => 'integer',
            'audio_price'     => 'float',
            'audio_chapters'  => 'array',
            'physical_price'   => 'float',
            'has_physical'     => 'boolean',
            'physical_pricing' => 'array',
            'is_preorder'      => 'boolean',
            'release_at'       => 'datetime',
            'is_bookstore'     => 'boolean',
        ];
    }

    protected $with = [
        'author',
        'authors',
    ];

    public function media()
    {
        return $this->morphMany(MediaUpload::class, 'mediable');
    }

    public function coverImage()
    {
        return $this->morphOne(MediaUpload::class, 'mediable')->where('context', 'book_cover');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'book_authors', 'book_id', 'author_id');
    }

    // Bookmarks
    public function bookmarkedBy()
    {
        return $this->belongsToMany(User::class, 'book_user_bookmarks', 'book_id', 'user_id')->withTimestamps();
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'book_categories');
    }

    public function purchasers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'book_user', 'book_id', 'user_id')->withTimestamps();
    }

    // public function files()
    // {
    //     return $this->hasMany(BookFile::class);
    // }

    public function reviews()
    {
        return $this->hasMany(BookReviews::class);
    }

    // Use this for listings — caps at 5 so eager loads never pull thousands of rows.
    public function reviewsPreview()
    {
        return $this->hasMany(BookReviews::class)->latest()->limit(5);
    }

    // public function pricing()
    // {
    //     return $this->belongsTo(BookPricing::class);
    // }

    // Reading Progess records
    public function readingProgress()
    {
        return $this->hasMany(ReadingProgress::class);
    }

    // Analytics records
    public function analytics()
    {
        return $this->hasOne(BookMetaDataAnalytics::class);
        // return $this->hasMany(BookMetaDataAnalytics::class);
    }

    protected function asJson($value, $flags = 0): string|false
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | $flags);
    }

    protected static function booted(): void
    {
        // Bookstore books are sold only on the website's Bookstore; nothing else lists them.
        // (Checked once per process so that a deploy that runs before its migration doesn't break every book query.)
        static::addGlobalScope(self::CATALOGUE, function (\Illuminate\Database\Eloquent\Builder $builder) {
            static $ready;
            $ready ??= \Illuminate\Support\Facades\Schema::hasColumn('books', 'is_bookstore');
            if ($ready) {
                $builder->where('books.is_bookstore', false);
            }
        });

        // Exclude text_content (potentially megabytes per book) from every query that
        // doesn't set its own SELECT. Opt out with withoutGlobalScope('without_text_content').
        static::addGlobalScope('without_text_content', function (\Illuminate\Database\Eloquent\Builder $builder) {
            if ($builder->getQuery()->columns === null) {
                static $safe;
                $safe ??= array_values(array_diff(
                    \Illuminate\Support\Facades\Schema::getColumnListing('books'),
                    ['text_content']
                ));
                $builder->select(array_map(fn ($col) => 'books.' . $col, $safe));
            }
        });

        static::created(function ($book) {
            DashboardCacheService::clearAdminDashboard();
            foreach ($book->authors as $author) {
                DashboardCacheService::clearAuthorDashboard($author->id);
            }
        });

        static::updated(function ($book) {
            DashboardCacheService::clearAdminDashboard();
            foreach ($book->authors as $author) {
                DashboardCacheService::clearAuthorDashboard($author->id);
            }
        });
    }
}
