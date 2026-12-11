<?php

namespace App\Http\Controllers\Book;

use App\Http\Controllers\Controller;
use App\Http\Resources\Book\BookResource;
use App\Http\Resources\ReadingProgress\ReadingProgressResource;
use App\Jobs\BackfillAudioChapterPagesJob;
use App\Jobs\NotifyReadersOfNewBookJob;
use App\Jobs\ProcessBookAIReviewJob;
use App\Mail\Book\BookApproved;
use App\Mail\Book\BookDeclined;
use App\Mail\Book\BookDeleted;
use App\Mail\Books\BookCreatedNotification;
use App\Mail\Generic\GenericAppNotification;
use App\Models\Book;
use App\Models\BookReviews;
use App\Models\AudioBookPurchase;
use App\Models\DigitalBookPurchase;
use App\Models\DigitalBookPurchaseItem;
use App\Models\ReadingProgress;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\Book\Milestone\MilestoneReachedNotification;
use App\Services\Book\BookPurchaseService;
use App\Services\Book\BookService;
use App\Services\Book\PdfTocExtractorService;
use App\Services\Cloudinary\CloudinaryMediaUploadService;
use App\Services\Paystack\CurrencyConversionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Http\JsonResponse;

// use App\Services\Notification\NotificationService;

// use App\Traits\ApiResponse;

class BookController extends Controller
{
    protected BookService $service;

    public ?CloudinaryMediaUploadService $cloudinaryService;

    private CurrencyConversionService $currencyConversionService;

    private $rules;

    private $messages;

    // use ApiResponse;

    public function __construct(BookService $service, CloudinaryMediaUploadService $cloudinaryService, CurrencyConversionService $currencyConversionService)
    {
        // $this->middleware('auth:sanctum');
        // $this->middleware('role:admin')->except(['index','show']);
        $this->service = $service;
        $this->cloudinaryService = $cloudinaryService;
        $this->currencyConversionService = $currencyConversionService;

        $this->messages = [
            'books.required'                          => 'No books were submitted. Please try again.',
            'books.array'                             => 'Invalid book data format.',
            'books.min'                               => 'Please include at least one book.',
            'books.*.title.required'                  => 'Please enter a title for your book.',
            'books.*.title.string'                    => 'The book title must be plain text.',
            'books.*.title.max'                       => 'Your book title is too long (max 255 characters).',
            'books.*.description.required'            => 'Please add a description for your book.',
            'books.*.description.string'              => 'The book description must be plain text.',
            'books.*.author_id.required'              => 'Author information is missing. Please log in again.',
            'books.*.author_id.exists'                => 'The author account could not be verified.',
            'books.*.authors.required'                => 'Authors list is required.',
            'books.*.authors.array'                   => 'Invalid authors format.',
            'books.*.authors.*.required'              => 'One or more author entries are invalid.',
            'books.*.authors.*.exists'                => 'One or more selected authors do not exist.',
            'books.*.isbn.string'                     => 'The ISBN must be a text value.',
            'books.*.isbn.unique'                     => 'This ISBN is already registered to another book. Leave the ISBN field blank if you\'re unsure.',
            'books.*.table_of_contents.json'          => 'The table of contents format is invalid.',
            'books.*.tags.*.max'                      => 'Each tag must be 50 characters or fewer.',
            'books.*.genres.*.max'                    => 'Each genre name must be 50 characters or fewer.',
            'books.*.cover_image.required'            => 'Please upload a cover image for your book.',
            'books.*.cover_image.file'                => 'The cover image must be a valid file.',
            'books.*.cover_image.mimes'               => 'The cover image must be a JPG, JPEG, or PNG file.',
            'books.*.cover_image.max'                 => 'The cover image is too large. Please use an image under 5 MB.',
            'books.*.files.required'                  => 'Please upload your book file (PDF).',
            'books.*.files.array'                     => 'Invalid book files format.',
            'books.*.files.*.file'                    => 'One or more uploaded files are invalid.',
            'books.*.files.*.mimes'                   => 'Book files must be in PDF, JPG, JPEG, or PNG format.',
            'books.*.files.*.max'                     => 'Your book file is too large. Maximum allowed size is 200 MB.',
            'books.*.pricing.actual_price.required_with' => 'Please enter a price for your book.',
            'books.*.pricing.actual_price.numeric'    => 'The book price must be a number.',
            'books.*.pricing.actual_price.min'        => 'The book price cannot be negative.',
            'books.*.pricing.discounted_price.numeric' => 'The discounted price must be a number.',
            'books.*.pricing.discounted_price.min'    => 'The discounted price cannot be negative.',
            'books.*.meta_data.pages.required'        => 'The number of pages is required.',
            'books.*.meta_data.pages.numeric'         => 'The number of pages must be a number.',
            'books.*.meta_data.pages.min'             => 'The page count cannot be negative.',
            'books.*.publication_date.date'           => 'Please enter a valid publication date.',
            'books.*.language.*.max'                  => 'Each language entry must be 50 characters or fewer.',
            'books.*.target_audience.*.max'           => 'Each audience entry must be 50 characters or fewer.',
        ];

        $this->rules = [
            'books' => 'required|array|min:1',
            'books.*.title' => 'required|string|max:255',
            'books.*.sub_title' => 'nullable|string|max:255',
            'books.*.description' => 'required|string',
            'books.*.author_id' => 'required|exists:users,id',
            'books.*.authors' => 'required|array',
            'books.*.authors.*' => 'required|exists:users,id',
            'books.*.isbn' => 'nullable|string|unique:books,isbn',
            'books.*.table_of_contents' => 'nullable|json',
            'books.*.tags' => 'nullable|array',
            'books.*.tags.*' => 'string|max:50',
            'books.*.category' => 'nullable|array',
            'books.*.categories' => 'nullable|array',
            'books.*.category.*' => 'exists:categories,id',
            'books.*.categories.*' => 'exists:categories,id',
            'books.*.genres' => 'nullable|array',
            'books.*.genres.*' => 'string|max:50',
            'books.*.publication_date' => 'nullable|date',
            'books.*.language' => 'nullable|array',
            'books.*.language.*' => 'string|max:50',
            'books.*.cover_image' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
            // 'books.*.cover_image.url'            => 'nullable|url',
            // 'books.*.cover_image.public_id'      => 'nullable|string',
            'books.*.format' => 'nullable|string|max:50',
            'books.*.files'        => 'sometimes|array',
            'books.*.files.*'      => 'sometimes|file|mimes:jpg,jpeg,png,pdf|max:204800',
            'books.*.file_s3_key'  => 'sometimes|nullable|string|max:500',
            'books.*.target_audience' => 'nullable|array',
            'books.*.target_audience.*' => 'string|max:50',
            'books.*.pricing' => 'nullable|array',
            'books.*.pricing.actual_price' => 'required_with:books.*.pricing|numeric|min:0',
            'books.*.pricing.discounted_price' => 'nullable|numeric|min:0',
            'books.*.actual_price' => 'nullable|numeric|min:0',
            'books.*.discounted_price' => 'nullable|numeric|min:0',
            'books.*.currency' => 'nullable|string|size:3',
            'books.*.availability' => 'nullable|array',
            'books.*.availability.*' => 'string',
            'books.*.file_size' => 'nullable|string|max:50',
            'books.*.drm_info' => 'nullable|json',
            'books.*.meta_data' => 'nullable|array',
            'books.*.meta_data.pages' => 'required|numeric|min:0',
            'books.*.publisher' => 'nullable|string|max:255',
            'books.*.archived' => 'boolean',
            'books.*.deleted' => 'boolean',
            'books.*.physical_price'     => 'nullable|numeric|min:0',
            'books.*.has_physical'       => 'nullable|boolean',
            'books.*.physical_pricing'   => 'nullable|array',
            'books.*.physical_pricing.*' => 'nullable|numeric|min:0',
            'books.*.is_preorder'        => 'nullable|boolean',
            'books.*.release_at'         => 'nullable|date|after:today',
            'books.*.preorder_url'       => 'nullable|url|max:2048',
        ];
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $safeColumns = collect(\Illuminate\Support\Facades\Schema::getColumnListing('books'))
            ->reject(fn ($c) => $c === 'text_content')
            ->map(fn ($c) => 'books.' . $c)
            ->all();

        // Filter for visible books (public visibility and any status except rejected)
        $query = Book::query()
            ->select($safeColumns)
            ->where('visibility', 'public')
            ->where('archived', false)
            ->whereIn('status', ['pending', 'approved', 'published'])
            ->when(
                strtolower($request->header('x-platform', '')) === 'ios',
                fn ($q) => $q->where('ios_available', true)
            );

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Handle classification parameter
        if ($request->filled('classification')) {
            $query = $this->applyClassification($query, $request->classification);
        }

        // Search filter
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(title) LIKE ?', ['%' . strtolower($search) . '%'])
                    ->orWhereRaw('LOWER(description) LIKE ?', ['%' . strtolower($search) . '%'])
                    ->orWhereRaw('LOWER(isbn) LIKE ?', ['%' . strtolower($search) . '%']);
            });
        }

        // Sorting â€” qualify with table name to avoid ambiguity when a join is present (e.g. trending classification)
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        if (! str_contains($sortBy, '.')) {
            $sortBy = 'books.' . $sortBy;
        }
        $query->orderBy($sortBy, $sortDir);

        $books = $query->with([
            'categories',
            'reviews' => fn ($q) => $q->select('id', 'book_id', 'rating', 'comment', 'user_id', 'created_at')->latest()->limit(5)->with('user:id,name,profile_picture'),
        ])->paginate($request->get('items_per_page', 10));

        if ($books->isEmpty()) {
            return $this->success([
                'data' => [],
                'current_page' => $books->currentPage(),
                'last_page' => $books->lastPage(),
                'per_page' => $books->perPage(),
                'total' => $books->total(),
                'from' => $books->firstItem(),
                'to' => $books->lastItem(),
            ], 'No books found for the specified criteria');
        }

        // Extract items from paginator first, then create Resource collection to avoid double nesting
        $resourceCollection = BookResource::collection($books->getCollection());

        return $this->success([
            'data' => $resourceCollection->toArray(request()),
            'current_page' => $books->currentPage(),
            'last_page' => $books->lastPage(),
            'per_page' => $books->perPage(),
            'total' => $books->total(),
            'from' => $books->firstItem(),
            'to' => $books->lastItem(),
        ], 'Books retrieved successfully');
    }

    public function recommended(Request $request)
    {
        $user = $request->user();
        $preferences = is_array($user->preferences) ? $user->preferences : [];
        $interests = $preferences['interests'] ?? [];

        if (empty($interests)) {
            return $this->success([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => 10,
                'total' => 0,
                'from' => null,
                'to' => null,
            ], 'No preferences set');
        }

        $safeColumns = collect(\Illuminate\Support\Facades\Schema::getColumnListing('books'))
            ->reject(fn ($c) => $c === 'text_content')
            ->map(fn ($c) => 'books.' . $c)
            ->all();

        $query = Book::query()
            ->select($safeColumns)
            ->where('visibility', 'public')
            ->where('archived', false)
            ->whereIn('status', ['pending', 'approved', 'published'])
            ->when(
                strtolower($request->header('x-platform', '')) === 'ios',
                fn ($q) => $q->where('ios_available', true)
            )
            ->where(function ($q) use ($interests) {
                foreach ($interests as $interest) {
                    $q->orWhereRaw("genres @> ?::jsonb", [json_encode([$interest])]);
                }
            })
            ->orderBy('books.created_at', 'desc');

        $books = $query->with([
            'categories',
            'reviews' => fn ($q) => $q->select('id', 'book_id', 'rating', 'comment', 'user_id', 'created_at')->latest()->limit(5)->with('user:id,name,profile_picture'),
        ])->paginate($request->get('items_per_page', 10));

        $resourceCollection = BookResource::collection($books->getCollection());

        return $this->success([
            'data' => $resourceCollection->toArray(request()),
            'current_page' => $books->currentPage(),
            'last_page' => $books->lastPage(),
            'per_page' => $books->perPage(),
            'total' => $books->total(),
            'from' => $books->firstItem(),
            'to' => $books->lastItem(),
        ], 'Recommended books retrieved successfully');
    }

    private function applyClassification($query, $classification)
    {
        switch ($classification) {
            case 'new_arrivals':
                return $query->orderBy('created_at', 'desc');

            case 'trending':
                $trendingColumns = collect(\Illuminate\Support\Facades\Schema::getColumnListing('books'))
                    ->reject(fn ($c) => $c === 'text_content')
                    ->map(fn ($c) => 'books.' . $c)
                    ->all();
                return $query
                    ->leftJoin('book_meta_data_analytics as a', 'books.id', '=', 'a.book_id')
                    ->orderByRaw('COALESCE(a.views, 0) DESC')
                    ->orderBy('books.id', 'asc')
                    ->select($trendingColumns);

            case 'top_picks':
                return $query->whereIn('id', function ($subquery) {
                    $subquery->select('book_id')
                        ->from('book_reviews')
                        ->where('rating', '>=', 4.0)
                        ->groupBy('book_id')
                        ->havingRaw('AVG(rating) >= 4.0');
                })->orderBy('id');

            default:
                return $query->inRandomOrder();
        }
    }

    /**
     * Generate a pre-signed S3 PUT URL so the app can upload the book PDF
     * directly to S3 without routing the file through the server.
     */
    public function uploadCredentials(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->kyc_status !== 'verified') {
            return $this->error(
                'Your account must be KYC-verified before you can upload books.',
                403
            );
        }

        $extension   = strtolower($request->input('extension', 'pdf'));
        $extension   = in_array($extension, ['pdf', 'docx'], true) ? $extension : 'pdf';
        $contentType = $extension === 'pdf'
            ? 'application/pdf'
            : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

        $s3Key = 'books/content/' . date('Y/m/d') . '/' . \Illuminate\Support\Str::uuid() . '.' . $extension;

        try {
            $result = Storage::disk('s3')->temporaryUploadUrl(
                $s3Key,
                now()->addMinutes(15),
                ['ContentType' => $contentType]
            );

            // Flysystem returns ['url' => '...', 'headers' => [...]] for S3.
            // Older versions may return a plain string. Normalise either to a URL string.
            $uploadUrl     = is_array($result) ? ($result['url'] ?? '') : (string) $result;
            // Strip the Host header â€” the HTTP client sets it automatically from the URL.
            $rawHeaders    = is_array($result) ? ($result['headers'] ?? []) : [];
            $uploadHeaders = array_filter(
                $rawHeaders,
                fn ($key) => strtolower($key) !== 'host',
                ARRAY_FILTER_USE_KEY
            );

            if (empty($uploadUrl)) {
                Log::error('temporaryUploadUrl returned an empty URL', ['s3_key' => $s3Key]);
                return $this->error('Could not generate upload URL. Please try again.', 500);
            }

            return $this->success([
                'upload_url'     => $uploadUrl,
                'upload_headers' => $uploadHeaders,
                's3_key'         => $s3Key,
                'content_type'   => $contentType,
                'expires_at'     => now()->addMinutes(15)->toIso8601String(),
            ], 'Upload credentials generated');
        } catch (\Throwable $e) {
            Log::error('Failed to generate S3 upload credentials: ' . $e->getMessage());
            return $this->error('Could not generate upload URL. Please try again.', 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user();

            if ($user->kyc_status !== 'verified') {
                return $this->error(
                    'Your account must be KYC-verified before you can upload books. Please complete your identity verification.',
                    403
                );
            }

            // Allow the same author to reuse an ISBN they already own (re-submission
            // after rejection, edit-then-reupload, etc.) while still blocking a
            // different author from registering the same ISBN.
            $authorId = $request->input('books.0.author_id');
            $rules = $this->rules;
            $rules['books.*.isbn'] = [
                'nullable', 'string',
                Rule::unique('books', 'isbn')
                    ->where(function ($query) use ($authorId) {
                        $query->where('author_id', '!=', $authorId)
                              ->whereNull('deleted_at');
                    }),
            ];

            $validator = Validator::make($request->all(), $rules, $this->messages);

            if ($validator->fails()) {
                return $this->error('Some required information is missing or incorrect. Please review your submission.', 400, $validator->errors());
            }

            $validatedBooks = $validator->validated()['books'];

            // Each book needs either an uploaded file or a pre-uploaded S3 key, except a preorder with a
            // release date: it can be listed first and the file uploaded later (buyers get access only
            // once the file is there).
            foreach ($validatedBooks as $bookData) {
                $hasFile    = ! empty($bookData['files']);
                $hasS3Key   = ! empty($bookData['file_s3_key']);
                $isPreorder = filter_var($bookData['is_preorder'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if (! $hasFile && ! $hasS3Key) {
                    if (! $isPreorder) {
                        return $this->error('Please upload your book file (PDF).', 400);
                    }
                    if (empty($bookData['release_at'])) {
                        return $this->error('Please set a release date for your preorder, or upload your book file (PDF).', 400);
                    }
                }
            }

            foreach ($validatedBooks as $bookData) {
                $titleExists = Book::where('author_id', $bookData['author_id'])
                    ->whereRaw('LOWER(title) = ?', [strtolower($bookData['title'])])
                    ->exists();

                if ($titleExists) {
                    return $this->error(
                        "You have already uploaded a book titled \"{$bookData['title']}\". Please use a different title or edit the existing book.",
                        409
                    );
                }
            }

            $created = $this->service->createMultiple($validatedBooks);

            foreach ($created as $book) {
                try {
                    $author = User::find($book->author_id);
                    if ($author) {
                        $this->notifier()->send(
                            $author,
                            'New Book Created',
                            'Your book "' . $book->title . '" has been created successfully.',
                            ['in-app', 'email'],
                            $book,
                            new BookCreatedNotification($book, $author->name ?? 'Author'),
                        );
                    }
                } catch (\Throwable $e) {
                    Log::error('Failed to send book creation notification: ' . $e->getMessage(), [
                        'book_id' => $book->id,
                        'author_id' => $book->author_id,
                    ]);
                }
                // Queue AI review â€” must never block the book creation response.
                // If QUEUE_CONNECTION=sync the job runs inline; a Claude API failure
                // or queue driver misconfiguration must not roll back the author's upload.
                try {
                    ProcessBookAIReviewJob::dispatch($book->id)->onQueue('ai');
                } catch (\Throwable $e) {
                    Log::error('Failed to dispatch AI review job for book ' . $book->id . ': ' . $e->getMessage());
                }
                try {
                    Mail::to(config('services.admin_requests.notify_email'))->queue(new GenericAppNotification(
                        'New book submitted â€” ' . $book->title,
                        "\"{$book->title}\" (book #{$book->id}) was submitted by " . ($author->email ?? 'an author') . ".\n\n" .
                        "Log in to the admin panel and open Books to review it."
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Book submission admin email failed: ' . $e->getMessage());
                }
            }

            return $this->success(
                BookResource::collection($created),
                'Books created successfully!',
                201
            );
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('DB error creating books: ' . $e->getMessage());
            return $this->error(
                'An error occurred while creating books.',
                500,
                null,
                $e
            );
        } catch (\Throwable $e) {
            Log::error('Error creating books: ' . $e->getMessage());
            return $this->error(
                'An error occurred while creating books.',
                500,
                null,
                $e
            );
        }
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        try {
            $book = Book::with([
                'authors',
                'categories',
                'reviews.user:id,name,profile_picture',
                'analytics',
                'bookmarkedBy:id',
                'purchasers:id',
            ])->findOrFail($id);

            // Count the view â€” skip for the book's own author
            $viewerId = auth()->id();
            $isOwner  = $viewerId && (
                $book->author_id === $viewerId ||
                $book->authors->contains('id', $viewerId)
            );
            if (! $isOwner) {
                $book->increment('views_count');
            }

            // Auto-heal: ensure any user with a legitimate paid purchase record
            // (Paystack/Stripe DigitalBookPurchase OR Apple IAP Transaction) is
            // reflected in book_user. This fixes older purchases that completed
            // payment but never reached addBooksToUserLibrary due to webhook
            // failures or receipt validation bugs.
            if ($viewerId) {
                $alreadyOwned = $book->purchasers->contains('id', $viewerId);

                if (! $alreadyOwned) {
                    // Android / Stripe: paid DigitalBookPurchase that contains this book.
                    // 'completed' covers legacy records predating the 'paid' standardisation.
                    $hasDigitalPurchase = DigitalBookPurchaseItem::where('book_id', $book->id)
                        ->whereHas('digitalBookPurchase', function ($q) use ($viewerId) {
                            $q->where('user_id', $viewerId)->whereIn('status', ['paid', 'completed']);
                        })
                        ->exists();

                    // IAP: Apple or Google Play transaction recorded but book not in library.
                    // Must use whereRaw with PostgreSQL ->> operator; Laravel's arrow syntax
                    // generates MySQL JSON_EXTRACT which does not exist on PostgreSQL.
                    $hasIapTransaction = ! $hasDigitalPurchase && Transaction::where('user_id', $viewerId)
                        ->whereIn('payment_provider', ['apple', 'google_play'])
                        ->whereIn('status', ['success', 'succeeded'])
                        ->whereRaw("(meta_data->>'book_id')::integer = ?", [$book->id])
                        ->exists();

                    if ($hasDigitalPurchase || $hasIapTransaction) {
                        try {
                            app(BookPurchaseService::class)->addBooksToUserLibrary(
                                auth()->user(),
                                [$book->id]
                            );
                            // Reload purchasers so BookResource reflects the healed state
                            $book->load('purchasers:id');
                        } catch (\Throwable $healEx) {
                            Log::error("show() heal failed for user {$viewerId} book {$book->id}: " . $healEx->getMessage());
                        }
                    }
                }
            }

            // Auto-backfill: if the book has audio chapters but page numbers are
            // missing, dispatch a background job to populate them. Throttled to
            // once per 24 h per book so it doesn't re-queue on every request.
            if (
                $book->audio_status === 'ready'
                && ! empty($book->audio_chapters)
                && collect($book->audio_chapters)->contains(fn ($ch) => ($ch['page'] ?? null) === null)
                && ! Cache::has("audio_chapter_backfill_{$book->id}")
            ) {
                Cache::put("audio_chapter_backfill_{$book->id}", true, now()->addHours(24));
                BackfillAudioChapterPagesJob::dispatch($book)->onQueue('audio');
                // When QUEUE_CONNECTION=sync the job runs inline above and writes
                // updated page numbers to the DB â€” refresh so BookResource serves
                // the new data in this same response rather than stale in-memory values.
                $book->refresh();
            }

            // Fetch similar books (by shared categories)
            $similarBooks = Book::whereHas('categories', function ($q) use ($book) {
                $q->whereIn('categories.id', $book->categories->pluck('id'));
            })
                ->where('id', '<>', $book->id)
                ->take(5)
                ->get();

            return $this->success(
                [
                    'book' => new BookResource($book),
                    'similar_books' => BookResource::collection($similarBooks),
                ],
                'Book details retrieved successfully.',
                200
            );
        } catch (\Exception $e) {
            Log::info('Error retrieving book details: ' . $e->getMessage());

            return $this->error(
                'Failed to retrieve book details.' . $e->getMessage(),
                500,
                null,
                $e->getMessage()
            );
        }
    }

    /**
     * For authors: get books authored by the current user.
     */
    public function myBooks(Request $request)
    {
        $user = $request->user();

        $query = Book::whereHas('authors', function ($q) use ($user) {
            $q->where('users.id', $user->id);
        });

        // Search filter
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('description', 'ilike', "%{$search}%")
                    ->orWhere('isbn', 'ilike', "%{$search}%");
            });
        }

        // Status filter
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Visibility filter
        if ($request->filled('visibility')) {
            $query->where('visibility', $request->input('visibility'));
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $query->orderBy($sortBy, $sortDir);

        $books = $query->with([
            'authors',
            'categories',
            'analytics',
        ])->paginate($request->input('per_page', 20));

        if ($books->isEmpty()) {
            return $this->success([], 'No books found for the specified criteria');
        }

        return $this->success(
            BookResource::collection($books),
            'Books authored by you retrieved successfully.',
            200
        );
    }

    /**
     * Start or update reading progress.
     */
    public function startReading(Request $request, $bookId)
    {
        $user = $request->user();

        // Check if user has purchased the book (cross-account: also checks linked accounts).
        // If not in any linked library, check for a successful IAP transaction and heal
        // on-the-fly so a missed webhook never permanently blocks a paid reader.
        $purchaseService = app(BookPurchaseService::class);
        if (! $purchaseService->userOwnsBook($user, (int) $bookId)) {
            $hasIap = Transaction::where('user_id', $user->id)
                ->whereIn('payment_provider', ['apple', 'google_play'])
                ->whereIn('status', ['success', 'succeeded'])
                ->whereRaw("(meta_data->>'book_id')::integer = ?", [(int) $bookId])
                ->exists();

            if ($hasIap) {
                $purchaseService->addBooksToUserLibrary($user, [(int) $bookId]);
            } else {
                return $this->error(
                    'You must purchase the book before reading it.',
                    403
                );
            }
        }

        $validator = Validator::make($request->all(), [
            // 'progress' => 'required|integer|min:0|max:100',
            'page' => 'required|string',
            'bookmarks' => 'nullable|array',
            'session_duration' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return $this->error(
                'Validation failed',
                400,
                $validator->errors()
            );
        }

        $validated = $validator->validated();

        // Check if the book exists
        $book = Book::findOrFail($bookId);

        if (! $book) {
            return $this->error(
                'Book not found',
                404
            );
        }

        // Total pages count from book; fall back to 0 if not set (progress will be 0)
        $totalPages = (int) ($book->meta_data['pages'] ?? 0);

        $progress = $totalPages > 0
            ? min(round((intval($validated['page']) / $totalPages) * 100), 100)
            : 0;

        // Only fields that were sent are written, so a page save can't blank what another client stored.
        $changes = [
            'progress' => $progress,
            'page' => $validated['page'] ?? '',
            'last_accessed' => now(),
            'last_read_at' => now(),
        ];
        if (array_key_exists('bookmarks', $validated)) {
            $changes['bookmarks'] = json_encode($validated['bookmarks'] ?? []);
        }
        if (array_key_exists('session_duration', $validated)) {
            $changes['session_duration'] = json_encode($validated['session_duration'] ?? []);
        }

        $record = $book->readingProgress()->updateOrCreate(
            ['book_id' => $bookId, 'user_id' => $user->id],
            $changes
        );

        // Trigger milestone logic
        $this->handleMilestoneNotification($user, $book, $progress);

        return $this->success(
            new ReadingProgressResource($record),
            'Reading progress updated successfully.',
            200
        );
    }

    private function handleMilestoneNotification($user, $book, $progress)
    {
        $milestones = [25, 50, 100];
        foreach ($milestones as $milestone) {
            $key = "milestone_{$milestone}_notified";
            $progressKey = "book_{$book->id}_{$key}";

            if ($progress >= $milestone && ! cache()->has($progressKey)) {
                // TODO: Send notification (Firebase, email, etc.)
                $this->notifier()->send(
                    $user,
                    "{$milestone}% Milestone Reached in '{$book->title}'!",
                    "Congratulations! You've reached {$milestone}% of '{$book->title}'. Keep going!",
                    ['in-app', 'email'],
                    $book,
                    new MilestoneReachedNotification($book, $milestone)
                );
                // Notification::route('mail', $user->email)->notify(new MilestoneReachedNotification($book, $milestone));

                cache()->put($progressKey, true, now()->addDays(30)); // prevent spamming
            }
        }
    }

    public function userProgress(Request $request)
    {
        try {
            $user = $request->user();
            $cacheKey = 'user_reading_progress_' . $user->id . '_' . md5(json_encode($request->all()));

            $progress = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($user, $request) {
                $query = ReadingProgress::with([
                    'book.authors',
                    'book.categories',
                    'book.analytics',
                ])
                    ->where('user_id', $user->id)
                    ->whereHas('book');

                if ($request->filled('search')) {
                    $search = $request->input('search');
                    $query->whereHas('book', function ($q) use ($search) {
                        $q->where('title', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%");
                    });
                }

                if ($request->input('sort_by') === 'recommended') {
                    $query->leftJoin('book_meta_data_analytics as a', 'reading_progress.book_id', '=', 'a.book_id')
                        ->orderByRaw('COALESCE(a.likes, 0) + COALESCE(a.views, 0) DESC')
                        ->select('reading_progress.*');
                } elseif ($request->input('sort_by') === 'progress') {
                    $query->orderBy('progress', 'desc');
                } else {
                    $query->orderBy('last_accessed', 'desc');
                }

                return $query->paginate($request->input('items_per_page', 15));
            });

            return $this->success(
                ReadingProgressResource::collection($progress),
                'Reading progress fetched successfully',
                200
            );
        } catch (\Exception $e) {
            // dd($e);
            return $this->error(
                'Failed to fetch reading progress',
                500,
                null,
                $e
            );
        }
    }

    /**
     * Post a review for a book.
     */
    public function postReview(Request $request, $bookId)
    {
        $user_id = $request->user()->id;
        $validation = Validator::make($request->all(), [
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string',
        ]);

        if ($validation->fails()) {
            return $this->error(
                'Validation failed',
                400,
                $validation->errors()
            );
        }

        // Check if the book exists
        $book = Book::find($bookId);
        if (! $book) {
            return $this->error(
                'Book not found',
                404
            );
        }

        // Do not allow reviewing own book
        if ($book->author_id == $user_id) {
            return $this->error(
                'You cannot review your own book',
                403
            );
        }

        // Check if the user has already reviewed this book
        $existingReview = BookReviews::where('user_id', $user_id)
            ->where('book_id', $bookId)
            ->first();

        if ($existingReview) {
            return $this->error(
                'You have already reviewed this book',
                409
            );
        }

        $review = BookReviews::create([
            'user_id' => $user_id,
            'book_id' => $bookId,
            'rating' => $request->input('rating'),
            'comment' => $request->input('comment'),
        ]);

        // Notify the author about the new review
        $this->notifier()->send(
            User::find($book->author_id),
            'New Review on Your Book',
            "Your book '{$book->title}' has received a new review.",
            ['in-app', 'email'], // push notifications can be added later(push)
            $book,
            // new \App\Notifications\Book\BookReviewed($review)
        );

        return $this->success(
            $review,
            'Review posted successfully',
            201
        );
    }

    /**
     * Bookmark a book.
     * Assumes a many-to-many relationship 'bookmarks' is defined on User.
     */
    public function bookmark(Request $request, $bookId)
    {
        $user = $request->user();

        // Do not allow use to bookmark their own book
        $book = Book::find($bookId);
        if (! $book) {
            return $this->error(
                'Book not found',
                404
            );
        }

        if ($book->author_id == $user->id) {
            return $this->error(
                'You cannot bookmark your own book',
                403
            );
        }

        // Check if the user has already bookmarked this book
        $existingBookmark = $user->bookmarks()->where('book_id', $bookId)->first();
        if ($existingBookmark) {
            return $this->error(
                'You have already bookmarked this book',
                409
            );
        }

        $user->bookmarks()->syncWithoutDetaching([$bookId]);

        return response()->json([
            'data' => [
                'book_id' => (int) $bookId,
                'user_id' => $user->id,
                'bookmarked' => true,
            ],
            'code' => 200,
            'message' => 'Book bookmarked successfully',
        ]);
    }

    /**
     * All bookmarks.
     */
    public function getAllBookmarks(Request $request)
    {
        try {
            $user = $request->user();
            $perPage = $request->input('items_per_page', 10);
            $search = $request->input('search');
            $sortBy = $request->input('sort_by', 'recommended');

            $query = Book::query()
                ->whereHas('bookmarkedBy', function ($q) use ($user) {
                    $q->where('user_id', $user->id);
                })
                ->with([
                    'categories',
                    'analytics:id,book_id,views,downloads,likes',
                    'readingProgress' => fn($q) => $q->where('user_id', $user->id),
                ]);

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%");
                });
            }

            if ($sortBy === 'recommended') {
                $query->leftJoin('book_meta_data_analytics as a', 'books.id', '=', 'a.book_id')
                    ->orderByDesc('a.likes')
                    ->orderByDesc('a.views')
                    ->select('books.*');
            } else {
                $query->orderBy('books.created_at', 'desc');
            }

            $books = $query->paginate($perPage);

            return $this->success(
                [
                    'books' => BookResource::collection($books),
                    'meta' => [
                        'current_page' => $books->currentPage(),
                        'last_page' => $books->lastPage(),
                        'total' => $books->total(),
                    ],
                ],
                'Bookmarks retrieved successfully',
                200
            );
        } catch (\Throwable $th) {
            return $this->error(
                'Failed to fetch bookmarks',
                500,
                null,
                $th
            );
        }
    }

    // remove from bookmark
    public function removeBookmark(Request $request, $bookId)
    {
        try {
            $user = $request->user();

            // Check if the book exists
            $book = Book::find($bookId);
            if (! $book) {
                return $this->error(
                    'Book not found',
                    404
                );
            }

            // Check if the user has already bookmarked this book
            $existingBookmark = $user->bookmarks()->where('book_id', $bookId)->first();
            if (! $existingBookmark) {
                return $this->error(
                    'You have not bookmarked this book',
                    409
                );
            }

            $user->bookmarks()->detach($bookId);

            return response()->json([
                'data' => [
                    'book_id' => (int) $bookId,
                    'user_id' => $user->id,
                    'bookmarked' => false,
                ],
                'code' => 200,
                'message' => 'Bookmark removed successfully',
            ]);
        } catch (\Throwable $th) {
            return $this->error(
                'Failed to remove bookmark',
                500,
                null,
                $th
            );
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Book $book)
    {
        try {
            $user = $request->user();

            // Authorization: Only book authors (original creator or co-authors) or admins can update books
            $isOriginalAuthor = $book->author_id === $user->id;
            $isCoAuthor = $book->authors()->where('users.id', $user->id)->exists();
            if (! $isOriginalAuthor && ! $isCoAuthor && ! $user->hasRole(['admin', 'superadmin'])) {
                return $this->error('Unauthorized. You can only update your own books.', 403);
            }

            // Validation rules for updating a book
            $rules = [
                'title' => 'sometimes|string|max:255',
                'sub_title' => 'sometimes|nullable|string|max:255',
                'description' => 'sometimes|string',
                'isbn' => 'sometimes|string|unique:books,isbn,' . $book->id,
                'table_of_contents' => 'sometimes|array',
                'tags' => 'sometimes|nullable|array',
                'tags.*' => 'string|max:50',
                'categories' => 'sometimes|nullable|array',
                'categories.*' => 'exists:categories,id',
                'genres' => 'sometimes|nullable|array',
                'genres.*' => 'string|max:50',
                'publication_date' => 'sometimes|nullable|date',
                'language' => 'sometimes|nullable|array',
                'language.*' => 'string|max:50',
                'cover_image' => 'sometimes|file|mimes:jpg,jpeg,png|max:5120',
                'format' => 'sometimes|nullable|string|max:50',
                'target_audience' => 'sometimes|nullable|array',
                'target_audience.*' => 'string|max:50',
                'actual_price' => 'sometimes|nullable|numeric|min:0',
                'discounted_price' => 'sometimes|nullable|numeric|min:0',
                'currency' => 'sometimes|nullable|string|size:3',
                'availability' => 'sometimes|nullable|array',
                'availability.*' => 'string',
                'file_size' => 'sometimes|nullable|string|max:50',
                'publisher' => 'sometimes|nullable|string|max:255',
                'meta_data' => 'sometimes|nullable|array',
                'physical_price' => 'sometimes|nullable|numeric|min:0',
                'has_physical' => 'sometimes|nullable|boolean',
                'preorder_url' => 'sometimes|nullable|url|max:2048',
                'is_preorder'  => 'sometimes|nullable|boolean',
                'release_at'   => 'sometimes|nullable|date',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return $this->error('Validation failed', 400, $validator->errors());
            }

            $validated = $validator->validated();

            // Handle cover_image upload
            if ($request->hasFile('cover_image')) {
                // Delete old cover image if exists
                if ($book->cover_image && is_array($book->cover_image) && isset($book->cover_image['public_id'])) {
                    $this->cloudinaryService->delete($book->cover_image['public_id']);
                }

                // Upload new cover image
                $upload = $this->cloudinaryService->upload($request->file('cover_image'), 'book_cover');

                if ($upload instanceof JsonResponse) {
                    $errorData = $upload->getData(true);
                    throw new \Exception('Failed to upload cover image: ' . ($errorData['error'] ?? 'Unknown error'));
                }

                $validated['cover_image'] = [
                    'public_url' => (string) $upload['url'],
                    'public_id' => $upload['public_id'],
                ];

                // Attach media to book
                \App\Models\MediaUpload::where('public_id', $upload['public_id'])->update([
                    'mediable_type' => 'book',
                    'mediable_id' => $book->id,
                ]);
            }

            // Handle book file (PDF) replacement
            if ($request->hasFile('files')) {
                $fileValidator = Validator::make($request->all(), [
                    'files.*' => 'file|mimes:pdf,doc,docx|max:102400',
                ]);
                if ($fileValidator->fails()) {
                    return $this->error('File validation failed', 400, $fileValidator->errors());
                }

                $uploadedFiles = [];
                foreach ($request->file('files') as $file) {
                    if ($file instanceof \Illuminate\Http\UploadedFile) {
                        $ext      = $file->getClientOriginalExtension() ?: 'pdf';
                        $fileName = \Illuminate\Support\Str::uuid() . '.' . $ext;
                        $s3Dir    = 'books/content/' . now()->format('Y/m/d');
                        $s3Key    = $s3Dir . '/' . $fileName;

                        $uploaded = \Illuminate\Support\Facades\Storage::disk('s3')->putFileAs($s3Dir, $file, $fileName);

                        if (! $uploaded) {
                            throw new \RuntimeException("Failed to upload book file to S3: {$fileName}");
                        }

                        $uploadedFiles[] = [
                            'public_url' => \Illuminate\Support\Facades\Storage::disk('s3')->url($s3Key),
                            'public_id'  => $s3Key,
                        ];
                    }
                }
                if (! empty($uploadedFiles)) {
                    $validated['files'] = $uploadedFiles;
                }
            }

            // Handle categories relationship separately
            $categories = null;
            if (isset($validated['categories'])) {
                $categories = $validated['categories'];
                unset($validated['categories']);
            }

            // Update the book with validated data
            $book->update($validated);

            // Update categories relationship if provided
            if ($categories !== null) {
                $book->categories()->sync($categories);
            }

            // Reload the book with relationships
            $book->load(['authors', 'categories', 'reviews', 'analytics']);

            return $this->success(
                new BookResource($book),
                'Book updated successfully.'
            );
        } catch (\Throwable $th) {
            return $this->error('Failed to update book', 500, null);
        }
    }

    /**
     * Toggle book visibility between public and private.
     */
    public function toggleVisibility(Request $request, Book $book)
    {
        try {
            $user = $request->user();

            // Authorization: Only book authors (original creator or co-authors) or admins can toggle visibility
            $isOriginalAuthor = $book->author_id === $user->id;
            $isCoAuthor = $book->authors()->where('users.id', $user->id)->exists();
            if (! $isOriginalAuthor && ! $isCoAuthor && ! $user->hasRole(['admin', 'superadmin'])) {
                return $this->error('Unauthorized. You can only toggle visibility of your own books.', 403);
            }

            // Validation for visibility value
            $validator = Validator::make($request->all(), [
                'visibility' => 'sometimes|in:public,private',
            ]);

            if ($validator->fails()) {
                return $this->error('Validation failed', 400, $validator->errors());
            }

            // If visibility is provided in request, use it; otherwise toggle
            if ($request->has('visibility')) {
                $newVisibility = $request->input('visibility');
            } else {
                // Toggle between public and private
                $newVisibility = $book->visibility === 'public' ? 'private' : 'public';
            }

            // Update the book visibility
            $book->update(['visibility' => $newVisibility]);

            // Reload the book with relationships
            $book->load(['authors', 'categories', 'reviews', 'analytics']);

            return $this->success(
                [
                    'book' => new BookResource($book),
                    'previous_visibility' => $book->visibility === 'public' ? 'private' : 'public',
                    'current_visibility' => $newVisibility,
                ],
                "Book visibility updated to {$newVisibility} successfully."
            );
        } catch (\Throwable $th) {
            return $this->error('Failed to toggle book visibility', 500, null);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Book $book, Request $request)
    {
        try {
            $user = $request->user();

            // Authorization: Only book authors (original creator or co-authors) or admins can delete books
            $isOriginalAuthor = $book->author_id === $user->id;
            $isCoAuthor = $book->authors()->where('users.id', $user->id)->exists();
            if (! $isOriginalAuthor && ! $isCoAuthor && ! $user->hasRole(['admin', 'superadmin'])) {
                return $this->error('Unauthorized. You can only delete your own books.', 403);
            }

            // Check if user is admin/superadmin
            $isAdmin = $user->hasRole(['admin', 'superadmin']);

            if ($isAdmin) {
                $reason = $request->input('reason', 'Admin deleted book');
            } else {
                $reason = 'Author requested deletion';
            }

            $deleted = $this->service->deleteBook($book, $reason);

            if ($deleted) {
                // Only send reason in notification if provided
                $notificationReason = $request->input('reason') ? ' Reason: ' . $request->input('reason') : '';

                $this->notifier()->send(
                    User::find($book->author_id),
                    'Book Deleted',
                    'Your book "' . $book->title . '" has been deleted.' . $notificationReason,
                    ['in-app', 'email'],
                    $book,
                    new BookDeleted(
                        $book,
                        $reason,
                        User::find($book->author_id)
                    ),
                );

                return $this->success(null, 'Book deleted successfully.');
            }

            return $this->error('Failed to delete book.', 500);
        } catch (\Throwable $th) {
            return $this->error('Failed to delete book: ' . $th->getMessage(), 500, null);
        }
    }

    /**
     * Extracts preview details (such as table of contents) from an uploaded PDF book file.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function extractPreview(Request $request)
    {
        try {
            // dd($request->all());
            $validator = Validator::make($request->all(), [
                'book' => 'required|file|mimes:pdf|max:204800', // max 200MB
            ]);

            if ($validator->fails()) {
                return $this->error('Validation error', 400, $validator->errors());
            }

            $file = $request->file('book');
            $path = $file->store('books_uploads');

            $absolutePath = storage_path("app/private/{$path}");

            $pdfService = new PdfTocExtractorService;
            $extracted = $pdfService->extractBookDetails(storage_path("app/private/{$path}"));

            // Delete temp file after processing
            Storage::delete($absolutePath);

            return $this->success($extracted, 'Extraction successful');
        } catch (\Throwable $th) {
            // dd($th);
            return $this->error($th->getMessage(), 500, null);
        }
    }

    /**
     * Get all books for admin with pagination, filtering, sorting, and searching.
     */
    public function getAllBooks(Request $request)
    {
        try {
            $query = Book::with(['authors', 'categories', 'reviews.user', 'analytics']);

            // Apply filters
            if ($request->filled('status')) {
                $query->where('status', $request->input('status'));
            }

            if ($request->filled('visibility')) {
                $query->where('visibility', $request->input('visibility'));
            }

            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('isbn', 'like', "%{$search}%");
                });
            }

            // Sorting
            $sortBy = $request->input('sort_by', 'created_at');
            $sortDir = strtolower($request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
            $query->orderBy($sortBy, $sortDir);

            // Pagination
            $perPage = $request->input('items_per_page', 25);
            $books = $query->paginate($perPage);

            // return BookResource::collection($books)
            //     ->additional([
            //         'code' => 200,
            //         'message' => 'Books retrieved successfully!',
            //         'error' => null,
            //     ]);
            return $this->success(
                BookResource::collection($books),
                'Books retrieved successfully!',
                200
            );
        } catch (\Exception $e) {
            return $this->error('Failed to retrieve books: ' . $e->getMessage(), 500, null, $e);
        }
    }

    // ================================================================================================================================================
    // ====================                                            BOOK AUDIT TRAILS                                           ====================
    // ================================================================================================================================================
    /**
     * Handle book audit actions: request review changes, approve, or decline a book.
     *
     * @param  int  $bookId
     * @return \Illuminate\Http\JsonResponse
     */
    public function auditAction(Request $request, $action, $bookId)
    {
        try {
            $user = $request->user(); // Admin user
            // $action = $request->input('action'); // 'request_changes', 'approve', 'decline', 'decline_with_review'
            $note = $request->input('note');
            $reviewNotes = $request->input('review_notes');
            $rejectionNote = $request->input('rejection_note');

            // Correct way:
            $book = Book::with(['authors', 'categories'])->findOrFail($bookId);

            if ($action === 'request_changes') {
                if ($book->status !== 'needs_changes') {
                    $book->status = 'needs_changes';
                    $book->save();
                }

                // Create BookAudit record
                $audit = \App\Models\BookAudit::create([
                    'admin_id' => $user->id,
                    'book_id' => $book->id,
                    'action' => 'requested_changes',
                    'note' => $note,
                    'acted_at' => now(),
                ]);

                // Notify all authors of the book
                foreach ($book->authors as $author) {
                    $this->notifier()->send(
                        $author,
                        'Book Changes Requested',
                        "Changes have been requested for your book '{$book->title}'. Please review the feedback provided.",
                        ['in-app', 'email'],
                        $book
                    );
                    // $author->notify(new BookChangesRequested($book, $note));
                }

                $book->refresh();

                return $this->success(['audit' => $audit, 'book' => $book], 'Requested changes for the book.');
            }

            if ($action === 'approve') {
                $book->status      = 'approved';
                $book->visibility  = 'public';
                $book->approved_by = $user->id;
                $book->approved_at = now();
                if ($reviewNotes) {
                    $book->review_notes = $reviewNotes;
                }

                $book->save();

                // dd($book);
                // Ensure authors are loaded
                if ($book->authors->isEmpty()) {
                    return $this->error('No authors found for this book.', 404);
                }

                foreach ($book->authors as $author) {
                    $this->notifier()->send(
                        $author,
                        'Book Approved',
                        "Your book '{$book->title}' has been approved and is now live.",
                        ['in-app', 'email', 'push'],
                        $book,
                        new BookApproved($book)
                    );
                    // $author->notify(new BookApproved($book));
                }

                // Notify all readers that a new book is available.
                // Runs in the background so the admin response is instant.
                NotifyReadersOfNewBookJob::dispatch($book);

                $book->authors->transform(function ($author) {
                    return [
                        'id' => $author->id,
                        'name' => $author->name,
                        'email' => $author->email,
                    ];
                });

                $book->refresh();

                return $this->success($book, 'Book approved successfully.');
            }

            if ($action === 'decline' || $action === 'decline_with_review') {
                if (! $reviewNotes && ! $rejectionNote) {
                    return $this->error('Review notes or rejection note are required to decline a book.');
                }
                $book->status = 'declined';
                $book->review_notes = $reviewNotes;
                $book->rejection_note = $rejectionNote;
                $book->save();

                if ($action === 'decline_with_review') {
                    $audit = \App\Models\BookAudit::create([
                        'admin_id' => $user->id,
                        'book_id' => $book->id,
                        'action' => 'declined',
                        'note' => $reviewNotes,
                        'acted_at' => now(),
                    ]);
                }

                $reason = $reviewNotes ?? $note ?? "Your book, '{$book->title}' submission has been declined. Please review the feedback provided.";

                // Ensure authors are loaded
                if ($book->authors->isEmpty()) {
                    return $this->error('No authors found for this book.', 404);
                }

                // Notify all authors of the book
                foreach ($book->authors as $author) {
                    $this->notifier()->send(
                        $author,
                        'Book Declined',
                        $reason,
                        ['in-app', 'email', 'push'],
                        $book,
                        new BookDeclined($book, $reason)
                    );
                    // $author->notify(new BookDeclined($reason));
                }
                // Notification::send($book->authors, new BookDeclined($reason));

                // $book->author->notify(new BookDeclined($reason));
                $book->authors->transform(function ($author) {
                    return [
                        'id' => $author->id,
                        'name' => $author->name,
                        'email' => $author->email,
                    ];
                });

                $book->refresh();

                return $this->success(['audit' => $audit ?? null, 'book' => $book], 'Book declined.');
            }

            return $this->error('Invalid action.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error('Book not found.', 400, $e->getMessage(), $e);
        } catch (\Exception $e) {
            return $this->error('An error occurred while processing the audit action.', 400, $e->getMessage(), $e);
        }
    }

    public function purchaseBooks(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'books'         => 'required|array|min:1',
                'books.*'       => 'required|integer|exists:books,id',
                'currency'      => 'required|string|size:3|in:USD,EUR,GBP,CAD,AUD,NGN,GHS,KES,ZAR',
                'discount_code' => 'nullable|string|max:64',
                'checkout'      => 'nullable|in:web',
                'return_path'   => 'nullable|string|max:200',
            ]);

            if ($validator->fails()) {
                return $this->error('Validation failed.', 422, $validator->errors());
            }

            $user     = $request->user();
            $bookIds  = array_unique($request->input('books'));
            $currency = strtoupper($request->input('currency'));
            $provider = $this->getPaymentProvider($currency);
            $webCheckout = $this->stripeWebCheckout($request, $provider);

            // Deduplication: block a second request for the same books within 60 seconds.
            // Protects against double-taps and network retries creating duplicate
            // pending purchases before the client can disable its button.
            $recentDuplicate = DigitalBookPurchase::where('user_id', $user->id)
                ->where('status', 'pending')
                ->where('currency', $currency)
                ->where('created_at', '>=', now()->subSeconds(60))
                ->whereHas('items', fn ($q) => $q->whereIn('book_id', $bookIds))
                ->exists();

            if ($recentDuplicate) {
                return $this->error(
                    'A payment for this book is already in progress. Please wait a moment before trying again.',
                    429
                );
            }

            // Note: the DB check constraint only allows 'pending', 'paid', 'failed'
            // for digital_book_purchases.status â€” 'cancelled' is not valid.

            // Reject if user already owns any of the requested books (cross-account aware).
            $purchaseService = app(BookPurchaseService::class);
            $alreadyOwnedIds = collect($bookIds)
                ->filter(fn ($id) => $purchaseService->userOwnsBook($user, (int) $id))
                ->values()
                ->toArray();

            if (! empty($alreadyOwnedIds)) {
                if (empty(array_diff($bookIds, $alreadyOwnedIds))) {
                    return $this->error('You already own all the selected books.', 409);
                }
                $conflictingTitles = Book::whereIn('id', $alreadyOwnedIds)->pluck('title')->implode(', ');
                return $this->error('You already own the following book(s): ' . $conflictingTitles, 409);
            }

            $alreadyPreorderedIds = array_values(array_intersect($bookIds, $purchaseService->preorderedBookIds($user)));
            if (! empty($alreadyPreorderedIds)) {
                $titles = Book::whereIn('id', $alreadyPreorderedIds)->pluck('title')->implode(', ');
                return $this->error('You have already pre-ordered: ' . $titles, 409);
            }

            $books = Book::whereIn('id', $bookIds)->get();

            // A missing price is unfinished data, not a free book.
            if ($books->contains(fn (Book $book) => $book->actual_price === null)) {
                return $this->error('One or more of these books is not available to buy yet.', 400);
            }

            $totalAmount = $books->sum(fn (Book $book) => $book->sellingPrice());

            // Apply discount code if provided
            $discountCodeModel = null;
            $rawCode = $request->input('discount_code');
            if ($rawCode) {
                $discountCodeModel = \App\Models\DiscountCode::where('code', strtoupper(trim($rawCode)))
                    ->where(function ($q) use ($bookIds) {
                        $q->whereIn('book_id', $bookIds)->orWhereNull('book_id');
                    })
                    ->first();

                if ($discountCodeModel && $discountCodeModel->isUsable()) {
                    $discounted = match ($discountCodeModel->type) {
                        'free'    => 0.0,
                        'percent' => max(0, $totalAmount - ($totalAmount * $discountCodeModel->value / 100)),
                        'fixed'   => max(0, $totalAmount - $discountCodeModel->value),
                        default   => $totalAmount,
                    };
                    $totalAmount = $discounted;
                }
            }

            if ($totalAmount <= 0) {
                // Discount makes the book(s) free â€” grant or pre-order
                $purchaseService = app(BookPurchaseService::class);
                $grantedIds   = [];
                $preorderedIds = [];

                foreach ($bookIds as $bookId) {
                    if ($purchaseService->userOwnsBook($user, (int) $bookId)) {
                        continue;
                    }

                    $book             = $books->find($bookId);
                    $isUnreleased     = $book && $book->isUnreleasedPreorder();

                    if ($isUnreleased) {
                        // Record preorder claim; scheduler grants access on release date
                        $alreadyPreordered = DigitalBookPurchase::where('user_id', $user->id)
                            ->where('status', 'preordered')
                            ->whereHas('items', fn ($q) => $q->where('book_id', $bookId))
                            ->exists();

                        if (! $alreadyPreordered) {
                            $purchase = DigitalBookPurchase::create([
                                'user_id'             => $user->id,
                                'total_amount'        => 0.0,
                                'platform_fee_amount' => 0.0,
                                'currency'            => 'USD',
                                'status'              => 'preordered',
                                'discount_code_id'    => $discountCodeModel?->id,
                            ]);
                            $purchase->items()->create([
                                'book_id'                  => $bookId,
                                'author_id'                => $book->author_id,
                                'quantity'                 => 1,
                                'price_at_purchase'        => 0.0,
                                'price_at_purchase_usd'    => 0.0,
                                'author_payout_amount'     => 0.0,
                                'author_payout_amount_usd' => 0.0,
                                'platform_fee_amount'      => 0.0,
                                'platform_fee_amount_usd'  => 0.0,
                                'payout_status'            => 'pending',
                                'currency'                 => 'USD',
                            ]);
                            $preorderedIds[] = $bookId;
                        }
                    } else {
                        DB::table('book_user')->insertOrIgnore([
                            'user_id'    => $user->id,
                            'book_id'    => $bookId,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        // Record the free acquisition for author analytics
                        $freePurchase = DigitalBookPurchase::create([
                            'user_id'             => $user->id,
                            'total_amount'        => 0.0,
                            'platform_fee_amount' => 0.0,
                            'currency'            => 'USD',
                            'status'              => 'paid',
                            'discount_code_id'    => $discountCodeModel?->id,
                        ]);
                        $freePurchase->items()->create([
                            'book_id'                  => $bookId,
                            'author_id'                => $book->author_id,
                            'quantity'                 => 1,
                            'price_at_purchase'        => 0.0,
                            'price_at_purchase_usd'    => 0.0,
                            'author_payout_amount'     => 0.0,
                            'author_payout_amount_usd' => 0.0,
                            'platform_fee_amount'      => 0.0,
                            'platform_fee_amount_usd'  => 0.0,
                            'payout_status'            => 'pending',
                            'currency'                 => 'USD',
                        ]);
                        $grantedIds[] = $bookId;
                    }
                }

                if ($discountCodeModel && (count($grantedIds) + count($preorderedIds)) > 0) {
                    $discountCodeModel->increment('used_count');
                }

                if (! empty($preorderedIds) && empty($grantedIds)) {
                    $releaseAt = $books->whereIn('id', $preorderedIds)->min('release_at');
                    return $this->success([
                        'granted'       => false,
                        'preordered'    => true,
                        'preordered_ids'=> $preorderedIds,
                        'release_at'    => $releaseAt?->toISOString(),
                    ], 'Pre-order confirmed. Access will be granted on release.');
                }

                return $this->success([
                    'granted'       => true,
                    'preordered'    => ! empty($preorderedIds),
                    'preordered_ids'=> $preorderedIds,
                    'granted_ids'   => $grantedIds,
                ], 'Books granted via discount code.');
            }

            $platformFeePercent  = config('payments.digital_books.platform_fee_percent', 0.25);
            $authorPayoutPercent = config('payments.digital_books.author_payout_percent', 0.75);
            $platformFeeAmount   = $totalAmount * $platformFeePercent;

            $payableAmount = $currency !== 'USD'
                ? (float) $this->currencyConversionService->convert((float) $totalAmount, 'USD', $currency)
                : (float) $totalAmount;

            return DB::transaction(function () use (
                $user, $bookIds, $books, $totalAmount, $platformFeeAmount,
                $authorPayoutPercent, $currency, $provider, $payableAmount, $discountCodeModel, $webCheckout
            ) {
                $purchase = DigitalBookPurchase::create([
                    'user_id'             => $user->id,
                    'total_amount'        => (float) $this->currencyConversionService->convert((float) $totalAmount, 'USD', $currency),
                    'platform_fee_amount' => (float) $this->currencyConversionService->convert((float) $platformFeeAmount, 'USD', $currency),
                    'currency'            => $currency,
                    'status'              => 'pending',
                    'discount_code_id'    => $discountCodeModel?->id,
                ]);

                foreach ($bookIds as $bookId) {
                    $book              = $books->find($bookId);
                    $sellingPriceUsd   = $book->sellingPrice();
                    $authorPayoutUsd   = round($sellingPriceUsd * $authorPayoutPercent, 2);
                    $platformFeeUsd    = round($sellingPriceUsd - $authorPayoutUsd, 2);

                    DigitalBookPurchaseItem::create([
                        'digital_book_purchase_id' => $purchase->id,
                        'book_id'                  => $bookId,
                        'author_id'                => $book->author_id,
                        'quantity'                 => 1,
                        'price_at_purchase'        => (float) $this->currencyConversionService->convert($sellingPriceUsd, 'USD', $currency),
                        'price_at_purchase_usd'    => $sellingPriceUsd,
                        'author_payout_amount'     => (float) $this->currencyConversionService->convert($authorPayoutUsd, 'USD', $currency),
                        'author_payout_amount_usd' => $authorPayoutUsd,
                        'platform_fee_amount'      => (float) $this->currencyConversionService->convert($platformFeeUsd, 'USD', $currency),
                        'platform_fee_amount_usd'  => $platformFeeUsd,
                        'payout_status'            => 'pending',
                        'payment_provider'         => $provider,
                        'provider_transfer_id'     => null,
                        'currency'                 => $currency,
                    ]);
                }

                $transaction = app(\App\Services\Payments\PaymentService::class)->createPayment([
                    'amount'      => $payableAmount,
                    'currency'    => $currency,
                    'description' => 'Digital books purchase',
                    'purpose'     => 'digital_book_purchase',
                    'purpose_id'  => $purchase->id,
                    'stripe_checkout' => $webCheckout,
                    'meta_data'   => [
                        'book_ids'         => $bookIds,
                        'user_id'          => $user->id,
                        'purchase_id'      => $purchase->id,
                        'provider'         => $provider,
                        'amount_usd'       => (float) $totalAmount,
                        'amount_converted' => $payableAmount,
                    ],
                ], $user);

                // Throw so the DB::transaction rolls back purchase records on payment failure
                if ($transaction instanceof \Illuminate\Http\JsonResponse) {
                    $body = $transaction->getData(true);
                    throw new \RuntimeException($body['error'] ?? 'Payment initialization failed.');
                }

                // Discount usage is tracked at payment initiation (not on completion)
                // so the code cannot be reused while a payment is in-flight.
                if ($discountCodeModel) $discountCodeModel->increment('used_count');

                return $this->success([
                    // Without the author relation: a buyer's response must not carry the author's account data.
                    'purchase'           => $purchase->load(['items.book' => fn ($q) => $q->without(['author', 'authors'])]),
                    'transaction'        => $transaction,
                    'currency'           => $currency,
                    'provider'           => $provider,
                    'total_amount'       => $totalAmount,
                    'platform_fee_amount'=> $platformFeeAmount,
                    'status'             => 'pending',
                    'payment_intent_id'  => $transaction->payment_intent_id,
                    // Paystack's page, or Stripe's card page for website buyers paying in dollars.
                    'authorization_url'  => ($provider === 'paystack' || $webCheckout) ? $transaction->payment_client_secret : null,
                ], 'Book purchase initiated successfully. Complete payment to access books.');
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error('One or more books not found.', 404, $e->getMessage(), $e);
        } catch (\Exception $e) {
            Log::error('purchaseBooks error: ' . $e->getMessage(), ['exception' => $e]);
            return $this->error('An error occurred while initiating the books purchase process.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Return books ordered by their admin-assigned ranking (lower number = higher priority).
     */
    public function topRanking(Request $request): JsonResponse
    {
        try {
            $safeColumns = collect(\Illuminate\Support\Facades\Schema::getColumnListing('books'))
                ->reject(fn ($c) => $c === 'text_content')
                ->map(fn ($c) => 'books.' . $c)
                ->all();

            $books = Book::select($safeColumns)
                ->where('visibility', 'public')
                ->where('archived', false)
                ->whereIn('status', ['pending', 'approved', 'published'])
                ->when(
                    strtolower($request->header('x-platform', '')) === 'ios',
                    fn ($q) => $q->where('ios_available', true)
                )
                ->whereNotNull('ranking')
                ->orderBy('ranking')
                ->limit(50)
                ->with(['categories',
                    'reviews' => fn ($q) => $q->select('id', 'book_id', 'rating', 'comment', 'user_id', 'created_at')->latest()->limit(5)->with('user:id,name,profile_picture'),
                ])->get();

            return $this->success(BookResource::collection($books), 'Top ranking books retrieved successfully.');
        } catch (\Exception $e) {
            return $this->error('Failed to retrieve top ranking books.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Bulk approve / decline / archive / feature a set of books in one request.
     * Processes each book individually so a single failure does not roll back
     * the rest. Returns a summary of succeeded and failed IDs.
     */
    public function bulkAction(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'ids'    => 'required|array|min:1|max:200',
            'ids.*'  => 'required|integer|exists:books,id',
            'action' => 'required|string|in:approve,decline,archive,unarchive,feature,unfeature',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed.', 422, $validator->errors());
        }

        ['ids' => $ids, 'action' => $action] = $validator->validated();
        $succeeded = [];
        $failed    = [];

        foreach ($ids as $bookId) {
            try {
                $book = Book::findOrFail($bookId);

                match ($action) {
                    'approve'   => tap($book, fn($b) => $b->update([
                                        'status'      => 'approved',
                                        'visibility'  => 'public',
                                        'approved_by' => auth()->id(),
                                        'approved_at' => now(),
                                    ])),
                    'decline'   => tap($book, fn($b) => $b->update(['status' => 'declined'])),
                    'archive'   => tap($book, fn($b) => $b->update(['archived' => true])),
                    'unarchive' => tap($book, fn($b) => $b->update(['archived' => false])),
                    'feature'   => tap($book, fn($b) => $b->update(['is_featured' => true])),
                    'unfeature' => tap($book, fn($b) => $b->update(['is_featured' => false])),
                };

                $succeeded[] = $bookId;
            } catch (\Throwable $e) {
                $failed[] = ['id' => $bookId, 'reason' => $e->getMessage()];
                Log::warning("bulkAction book {$bookId} failed: " . $e->getMessage());
            }
        }

        $msg = count($succeeded) . ' book(s) updated.';
        if (count($failed) > 0) {
            $msg .= ' ' . count($failed) . ' failed.';
        }

        return $this->success(['succeeded' => $succeeded, 'failed' => $failed], $msg);
    }

    /**
     * Return books ranked by paid purchase count within a rolling window.
     * Counts both Paystack/Stripe purchases (digital_book_purchase_items)
     * AND iOS/Android IAP purchases (transactions.meta_data->>'book_id').
     * Default: last 60 days. Pass ?period=month for 30 days, ?period=all_time for all-time.
     */
    public function bestSellers(Request $request): JsonResponse
    {
        try {
            $period = $request->input('period', 'week');
            $since = match ($period) {
                'month'    => now()->subDays(30),
                'all_time' => null,
                default    => now()->subDays(60),
            };

            // Safe to inline: $since comes only from the match() above, never user input.
            $sinceStr = $since ? $since->toDateTimeString() : null;
            $dpDate   = $sinceStr ? " AND dp2.created_at >= '{$sinceStr}'" : '';
            $txDate   = $sinceStr ? " AND t2.created_at  >= '{$sinceStr}'" : '';

            // Combined correlated subquery used for both SELECT and ORDER BY.
            $salesCountSql = "
                (SELECT COALESCE(COUNT(*),0)
                 FROM digital_book_purchase_items dbpi2
                 JOIN digital_book_purchases dp2
                   ON dbpi2.digital_book_purchase_id = dp2.id
                 WHERE dp2.status = 'paid'
                   AND dbpi2.book_id = books.id{$dpDate})
                +
                (SELECT COALESCE(COUNT(*),0)
                 FROM transactions t2
                 WHERE t2.type      = 'purchase'
                   AND t2.direction = 'debit'
                   AND t2.status   IN ('iap_pending','succeeded','success')
                   AND (t2.meta_data->>'book_id')::integer = books.id{$txDate})
            ";

            $books = Book::where('books.visibility', 'public')
                ->where('books.archived', false)
                ->whereIn('books.status', ['approved', 'published'])
                ->when(
                    strtolower($request->header('x-platform', '')) === 'ios',
                    fn ($q) => $q->where('books.ios_available', true)
                )
                // Only show books with at least one purchase from either source.
                ->where(function ($q) use ($sinceStr) {
                    $q->whereExists(function ($sq) use ($sinceStr) {
                        $sq->select(DB::raw(1))
                            ->from('digital_book_purchase_items as dbpi')
                            ->join('digital_book_purchases as dp', 'dbpi.digital_book_purchase_id', '=', 'dp.id')
                            ->where('dp.status', 'paid')
                            ->whereColumn('dbpi.book_id', 'books.id')
                            ->when($sinceStr, fn ($q) => $q->where('dp.created_at', '>=', $sinceStr));
                    })
                    ->orWhereExists(function ($sq) use ($sinceStr) {
                        $sq->select(DB::raw(1))
                            ->from('transactions as t')
                            ->where('t.type', 'purchase')
                            ->where('t.direction', 'debit')
                            ->whereIn('t.status', ['iap_pending', 'succeeded', 'success'])
                            ->whereRaw("(t.meta_data->>'book_id')::integer = books.id")
                            ->when($sinceStr, fn ($q) => $q->where('t.created_at', '>=', $sinceStr));
                    });
                })
                ->select(array_merge(
                    collect(\Illuminate\Support\Facades\Schema::getColumnListing('books'))
                        ->reject(fn ($c) => $c === 'text_content')
                        ->map(fn ($c) => 'books.' . $c)
                        ->all(),
                    [\Illuminate\Support\Facades\DB::raw("({$salesCountSql}) as sales_count")]
                ))
                ->orderByRaw("({$salesCountSql}) DESC")
                ->with(['categories',
                    'reviews' => fn ($q) => $q->select('id', 'book_id', 'rating', 'comment', 'user_id', 'created_at')->latest()->limit(5)->with('user:id,name,profile_picture'),
                ])->limit(50)
                ->get();

            return $this->success(BookResource::collection($books), 'Best sellers retrieved successfully.');
        } catch (\Exception $e) {
            return $this->error('Failed to retrieve best sellers.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Return books marked as featured.
     */
    public function featured(Request $request): JsonResponse
    {
        try {
            $safeColumns = collect(\Illuminate\Support\Facades\Schema::getColumnListing('books'))
                ->reject(fn ($c) => $c === 'text_content')
                ->map(fn ($c) => 'books.' . $c)
                ->all();

            $books = Book::select($safeColumns)
                ->where('is_featured', true)
                ->when(
                    strtolower($request->header('x-platform', '')) === 'ios',
                    fn ($q) => $q->where('ios_available', true)
                )
                ->orderBy('ranking')
                ->orderByDesc('updated_at')
                ->limit(50)
                ->get();

            return $this->success(BookResource::collection($books), 'Featured books retrieved successfully.');
        } catch (\Exception $e) {
            return $this->error('Failed to retrieve featured books.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Toggle a book's featured status (admin only).
     */
    public function setFeatured(Request $request, Book $book): JsonResponse
    {
        try {
            $book->update(['is_featured' => !$book->is_featured]);

            return $this->success(['is_featured' => $book->is_featured], 'Book featured status updated.');
        } catch (\Exception $e) {
            return $this->error('Failed to update featured status.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Toggle iOS availability for a book (admin only).
     *
     * When ios_available = false the book is hidden from requests that send
     * x-platform: ios (i.e. App Store / IAP pending approval) but remains
     * fully visible and purchasable on Android via Paystack / Stripe.
     */
    public function toggleIosAvailability(Request $request, Book $book): JsonResponse
    {
        try {
            $book->update(['ios_available' => ! $book->ios_available]);

            $status = $book->ios_available ? 'visible on iOS' : 'hidden from iOS (Android unaffected)';

            Log::info('Admin toggled iOS availability', [
                'book_id'       => $book->id,
                'ios_available' => $book->ios_available,
                'admin_id'      => $request->user()->id,
            ]);

            return $this->success([
                'id'            => $book->id,
                'title'         => $book->title,
                'ios_available' => $book->ios_available,
            ], "Book is now {$status}.");
        } catch (\Exception $e) {
            return $this->error('Failed to update iOS availability.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Set a book's ad/placement ranking (admin only). Lower number = higher priority.
     */
    public function setRanking(Request $request, Book $book): JsonResponse
    {
        try {
            $validated = $request->validate([
                'ranking' => 'nullable|integer|min:0|max:65535',
            ]);

            $book->update(['ranking' => $validated['ranking']]);

            return $this->success(['ranking' => $book->ranking], 'Book ranking updated.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->error('Validation failed.', 422, $e->errors());
        } catch (\Exception $e) {
            return $this->error('Failed to update ranking.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Set the USD audio purchase price for a book (admin only).
     */
    public function setAudioPrice(Request $request, Book $book): JsonResponse
    {
        try {
            $validated = $request->validate([
                'audio_price' => 'required|numeric|min:0|max:9999.99',
            ]);

            $book->update(['audio_price' => $validated['audio_price']]);

            return $this->success(['audio_price' => $book->audio_price], 'Audio price updated.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->error('Validation failed.', 422, $e->errors());
        } catch (\Exception $e) {
            return $this->error('Failed to update audio price.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Purchase the audio version of a single book at the flat $10 rate.
     * Split: 30% author, 70% platform.
     */
    public function purchaseAudio(Request $request, $id): JsonResponse
    {
        try {
            $user = $request->user();
            $book = Book::with('authors')->findOrFail($id);

            if (empty($book->audio_url) && empty($book->audio_segments)) {
                return $this->error('This book does not have an audio version available.', 422);
            }

            // Same rule the apps show: audio is an add-on to a book the reader owns.
            if (! app(BookPurchaseService::class)->userOwnsBook($user, $book->id)) {
                return $this->error('Buy the book first to unlock its audio version.', 422);
            }

            $alreadyPurchased = AudioBookPurchase::where('user_id', $user->id)
                ->where('book_id', $book->id)
                ->where('status', 'paid')
                ->exists();

            if ($alreadyPurchased) {
                return $this->error('You already own the audio version of this book.', 409);
            }

            $currency           = strtoupper($request->input('currency', 'USD'));
            $provider           = $this->getPaymentProvider($currency);
            $webCheckout        = $this->stripeWebCheckout($request, $provider);
            $priceUsd           = (float) ($book->audio_price ?? 10.00);
            $authorCutPercent   = config('payments.audio_books.author_payout_percent', 0.30);
            $platformCutPercent = config('payments.audio_books.platform_fee_percent', 0.70);
            $authorCut          = round($priceUsd * $authorCutPercent, 2);
            $platformCut        = round($priceUsd * $platformCutPercent, 2);

            $priceConverted = $priceUsd;
            if ($currency !== 'USD') {
                try {
                    $priceConverted = (float) $this->currencyConversionService->convert($priceUsd, 'USD', $currency);
                } catch (\Exception $e) {
                    return $this->error('Unable to convert currency at this time. Please try USD.', 500, $e->getMessage());
                }
            }

            // Resolve primary author â€” fall back to first book_authors pivot entry
            $authorId = $book->author_id ?? $book->authors->first()?->id;
            if (!$authorId) {
                return $this->error('This book has no author assigned.', 422);
            }

            return DB::transaction(function () use (
                $user, $book, $authorId, $priceUsd, $authorCut, $platformCut,
                $priceConverted, $currency, $provider, $webCheckout
            ) {
                // Reuse an existing pending record to avoid duplicate records on retry
                $purchase = AudioBookPurchase::where('user_id', $user->id)
                    ->where('book_id', $book->id)
                    ->where('status', 'pending')
                    ->first();

                if ($purchase) {
                    $purchase->update([
                        'price_converted'  => $priceConverted,
                        'currency'         => $currency,
                        'payment_provider' => $provider,
                    ]);
                } else {
                    $purchase = AudioBookPurchase::create([
                        'user_id'              => $user->id,
                        'book_id'              => $book->id,
                        'author_id'            => $authorId,
                        'price'                => $priceUsd,
                        'author_payout_amount' => $authorCut,
                        'platform_fee_amount'  => $platformCut,
                        'price_converted'      => $priceConverted,
                        'currency'             => $currency,
                        'status'               => 'pending',
                        'payout_status'        => 'pending',
                        'payment_provider'     => $provider,
                    ]);
                }

                $transaction = app(\App\Services\Payments\PaymentService::class)->createPayment([
                    'amount'      => $priceConverted,
                    'currency'    => $currency,
                    'description' => 'Audio book purchase: ' . $book->title,
                    'purpose'     => 'audio_book_purchase',
                    'purpose_id'  => $purchase->id,
                    'stripe_checkout' => $webCheckout,
                    'meta_data'   => [
                        'book_id'          => $book->id,
                        'user_id'          => $user->id,
                        'purchase_id'      => $purchase->id,
                        'provider'         => $provider,
                        'amount_usd'       => $priceUsd,
                        'amount_converted' => $priceConverted,
                    ],
                ], $user);

                // Throw so the transaction rolls back the purchase record on payment failure
                if ($transaction instanceof \Illuminate\Http\JsonResponse) {
                    $body = $transaction->getData(true);
                    throw new \RuntimeException($body['error'] ?? 'Payment initialization failed.');
                }

                return $this->success([
                    'purchase'          => $purchase->load('book'),
                    'transaction'       => $transaction,
                    'currency'          => $currency,
                    'provider'          => $provider,
                    'price_usd'         => $priceUsd,
                    'price_converted'   => $priceConverted,
                    'author_payout'     => $authorCut,
                    'platform_fee'      => $platformCut,
                    'status'            => 'pending',
                    'payment_intent_id' => $transaction->payment_intent_id,
                    'authorization_url' => ($provider === 'paystack' || $webCheckout)
                        ? $transaction->payment_client_secret
                        : null,
                ], 'Audio purchase initiated. Complete payment to unlock audio.');
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->error('Book not found.', 404, $e->getMessage(), $e);
        } catch (\Exception $e) {
            Log::error('purchaseAudio error: ' . $e->getMessage(), ['exception' => $e]);
            return $this->error('An error occurred while initiating the audio purchase.', 500, $e->getMessage(), $e);
        }
    }

    /**
     * Get reviews for a specific book.
     */
    public function getReviews(Request $request, $bookId)
    {
        try {
            $book = Book::findOrFail($bookId);

            $query = BookReviews::with('user:id,name,profile_picture')
                ->where('book_id', $bookId);

            // Filter by rating
            if ($request->filled('rating')) {
                $query->where('rating', $request->input('rating'));
            }

            // Search in comments
            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where('comment', 'ilike', "%{$search}%");
            }

            // Sorting
            $sortBy = $request->input('sort_by', 'created_at');
            $sortDir = $request->input('sort_dir', 'desc');
            $query->orderBy($sortBy, $sortDir);

            $reviews = $query->paginate($request->input('per_page', 15));

            return $this->success(
                $reviews,
                'Reviews retrieved successfully.',
                200
            );
        } catch (\Exception $e) {
            return $this->error(
                'Failed to retrieve reviews.',
                500,
                null,
                $e->getMessage()
            );
        }
    }

    /**
     * Website card payments (Stripe): a hosted card page that returns the buyer to our website.
     * Only the path comes from the request; the site address is ours, so the return can't be sent elsewhere.
     */
    private function stripeWebCheckout(Request $request, string $provider): ?array
    {
        if ($provider !== 'stripe' || $request->input('checkout') !== 'web') {
            return null;
        }

        return \App\Support\WebCheckout::urls((string) $request->input('return_path', '/library'));
    }

    /**
     * Determine the appropriate payment provider based on currency
     */
    private function getPaymentProvider(string $currency): string
    {
        $currency = strtoupper($currency);

        // Provider currency mapping
        $stripeSupported = ['USD', 'EUR', 'GBP', 'CAD', 'AUD'];
        $paystackSupported = ['NGN', 'USD', 'GHS', 'KES', 'ZAR'];

        // African currencies prioritize Paystack
        $africanCurrencies = ['NGN', 'GHS', 'KES', 'ZAR'];
        if (in_array($currency, $africanCurrencies)) {
            return 'paystack';
        }

        // For USD, prefer Stripe for global use
        if ($currency === 'USD') {
            return 'stripe';
        }

        // Check Stripe support first
        if (in_array($currency, $stripeSupported)) {
            return 'stripe';
        }

        // Check Paystack support
        if (in_array($currency, $paystackSupported)) {
            return 'paystack';
        }

        // Default to Stripe for unsupported currencies
        return 'stripe';
    }

    /**
     * Toggle archived status for a book (admin only).
     * Archived books are hidden from all public listings.
     */
    public function toggleArchive(Request $request, Book $book)
    {
        try {
            $newState = ! $book->archived;
            $book->update(['archived' => $newState]);

            return $this->success(
                ['archived' => $newState, 'book_id' => $book->id],
                $newState ? 'Book has been archived and hidden from public listings.' : 'Book has been unarchived and is now visible.'
            );
        } catch (\Throwable $th) {
            return $this->error('Failed to update archive status.', 500, null);
        }
    }

    /**
     * Update printed book stock quantity (admin only).
     */
    public function updateStock(Request $request, Book $book)
    {
        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:0',
        ], [
            'quantity.required' => 'Please provide a stock quantity.',
            'quantity.integer'  => 'Stock quantity must be a whole number.',
            'quantity.min'      => 'Stock quantity cannot be negative.',
        ]);

        if ($validator->fails()) {
            return $this->error('Invalid stock value.', 400, $validator->errors());
        }

        try {
            $book->update(['stock_quantity' => $request->quantity]);
            $book->refresh();

            return $this->success(
                [
                    'book_id'        => $book->id,
                    'stock_quantity' => $book->stock_quantity,
                    'stock_reserved' => $book->stock_reserved,
                    'stock_available' => max(0, $book->stock_quantity - $book->stock_reserved),
                ],
                'Stock updated successfully.'
            );
        } catch (\Throwable $th) {
            return $this->error('Failed to update stock.', 500, null);
        }
    }

    // Get my purchased books
    public function myPurchasedBooks(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'items_per_page' => 'sometimes|integer|min:1|max:100000',
                'search' => 'sometimes|string|max:255',
                'sort_by' => 'sometimes|string|in:title,purchase_date,created_at',
                'sort_dir' => 'sometimes|string|in:asc,desc',
            ]);
            if ($validator->fails()) {
                return $this->error('Validation failed.', 422, $validator->errors());
            }
            $user = $request->user();

            // Bulk auto-heal: catch any paid purchases that never reached book_user
            // (webhook failures, receipt validation races, etc.) so the library is
            // always consistent regardless of which platform the user opens first.
            // Wrapped in its own try/catch so a heal failure never hides books the
            // user already owns â€” it logs and continues rather than returning 500.
            try {
                $ownedBookIds = DB::table('book_user')->where('user_id', $user->id)->pluck('book_id')->all();

                // 'paid' is the current status; 'completed' covers legacy records created
                // before the webhook services were standardised.
                $paidDigitalIds = DigitalBookPurchaseItem::whereHas('digitalBookPurchase', fn ($q) =>
                    $q->where('user_id', $user->id)->whereIn('status', ['paid', 'completed'])
                )->pluck('book_id')->all();

                // Released preorders: preordered purchases where the book's release_at has passed
                // and the book file has been uploaded.
                $releasedPreorderIds = DigitalBookPurchaseItem::whereHas('digitalBookPurchase', fn ($q) =>
                    $q->where('user_id', $user->id)->where('status', 'preordered')
                )->whereHas('book', fn ($q) =>
                    $q->where(function ($bq) {
                        $bq->whereNull('release_at')->orWhere('release_at', '<=', now());
                    })->where(fn ($bq) => $bq->where('is_preorder', false)
                        ->orWhereRaw("books.files IS NOT NULL AND books.files::text NOT IN ('null', '[]')"))
                )->pluck('book_id')->all();

                // PostgreSQL JSON extraction: prefer meta_data->>'book_id'; fall back to
                // purpose_id so transactions created before meta_data was standardised are
                // still healed (both fields hold the same book_id in modern records).
                $paidIapIds = Transaction::where('user_id', $user->id)
                    ->whereIn('payment_provider', ['apple', 'google_play'])
                    ->whereIn('status', ['success', 'succeeded'])
                    ->where(function ($q) {
                        $q->whereRaw("meta_data->>'book_id' IS NOT NULL")
                          ->orWhereNotNull('purpose_id');
                    })
                    ->get(['meta_data', 'purpose_id'])
                    ->map(fn ($t) =>
                        (is_array($t->meta_data) && ! empty($t->meta_data['book_id']))
                            ? (int) $t->meta_data['book_id']
                            : (int) $t->purpose_id
                    )
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $paidAudioIds = \App\Models\AudioBookPurchase::where('user_id', $user->id)
                    ->whereIn('status', ['paid', 'completed'])
                    ->pluck('book_id')
                    ->all();

                $missingIds = array_values(array_diff(
                    array_unique(array_merge($paidDigitalIds, $releasedPreorderIds, $paidIapIds, $paidAudioIds)),
                    $ownedBookIds
                ));

                // A paid preorder (e.g. bought on iPhone) only opens once it is released and its file is uploaded.
                if (! empty($missingIds)) {
                    $unreleasedIds = Book::whereIn('id', $missingIds)->where('is_preorder', true)
                        ->where(fn ($q) => $q->where('release_at', '>', now())
                            ->orWhereRaw("books.files IS NULL OR books.files::text IN ('null', '[]')"))
                        ->pluck('id')->all();
                    $missingIds = array_values(array_diff($missingIds, $unreleasedIds));
                }

                if (! empty($missingIds)) {
                    app(BookPurchaseService::class)->addBooksToUserLibrary($user, $missingIds);
                    Log::info("myPurchasedBooks bulk-healed {$user->id}: " . implode(',', $missingIds));
                }
            } catch (\Throwable $healEx) {
                Log::error("myPurchasedBooks heal failed for user {$user->id}: " . $healEx->getMessage());
            }
            $perPage = (int) $request->input('items_per_page', 500);
            // $search = $request->input('search');
            // $sortBy = $request->input('sort_by', 'purchase_date');
            // $sortDir = strtolower($request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

            $query = Book::query()
                ->join('book_user as bu', function ($join) use ($user) {
                    $join->on('books.id', '=', 'bu.book_id')
                         ->where('bu.user_id', '=', $user->id);
                })
                ->orderByDesc('bu.created_at')
                ->select('books.*')
                ->with([
                    'categories',
                    'analytics:id,book_id,views,downloads,likes',
                    'readingProgress' => fn($q) => $q->where('user_id', $user->id),
                    'reviews' => fn ($q) => $q->select('id', 'book_id', 'rating', 'comment', 'user_id', 'created_at')->latest()->limit(5)->with('user:id,name,profile_picture'),
                    'bookmarkedBy:id',
                    'purchasers:id',
                ]);

            $books = $query->paginate($perPage);

            return $this->success(
                [
                    'books' => BookResource::collection($books),
                    // 'meta' => [
                    //     'current_page' => $books->currentPage(),
                    //     'last_page' => $books->lastPage(),
                    //     'total' => $books->total(),
                    // ],
                ],
                'Purchased books retrieved successfully',
                200
            );
        } catch (\Exception $e) {
            return $this->error('Failed to retrieve purchased books: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Admin-only: force-heal a specific user's library by ensuring all paid
     * purchases (digital, IAP, audio) are reflected in book_user.
     * POST /admin/users/{userId}/heal-library
     */
    public function adminHealUserLibrary(int $userId): JsonResponse
    {
        $user = User::find($userId);
        if (! $user) {
            return $this->error('User not found.', 404);
        }

        $ownedBookIds = DB::table('book_user')->where('user_id', $user->id)->pluck('book_id')->all();

        $paidDigitalIds = DigitalBookPurchaseItem::whereHas('digitalBookPurchase', fn ($q) =>
            $q->where('user_id', $user->id)->whereIn('status', ['paid', 'completed'])
        )->pluck('book_id')->all();

        $paidIapIds = Transaction::where('user_id', $user->id)
            ->whereIn('payment_provider', ['apple', 'google_play'])
            ->whereIn('status', ['success', 'succeeded'])
            ->whereRaw("meta_data->>'book_id' IS NOT NULL")
            ->pluck(DB::raw("(meta_data->>'book_id')::integer"))
            ->all();

        $paidAudioIds = AudioBookPurchase::where('user_id', $user->id)
            ->whereIn('status', ['paid', 'completed'])
            ->pluck('book_id')
            ->all();

        $allPaidIds = array_values(array_unique(array_merge($paidDigitalIds, $paidIapIds, $paidAudioIds)));
        $missingIds = array_values(array_diff($allPaidIds, $ownedBookIds));

        if (! empty($missingIds)) {
            app(BookPurchaseService::class)->addBooksToUserLibrary($user, $missingIds);
            Log::info("Admin healed library for user {$userId}: added books " . implode(',', $missingIds));
        }

        return $this->success([
            'user_id'         => $userId,
            'already_owned'   => count($ownedBookIds),
            'paid_total'      => count($allPaidIds),
            'healed_book_ids' => $missingIds,
            'healed_count'    => count($missingIds),
        ], empty($missingIds)
            ? 'Library is already in sync â€” nothing to heal.'
            : 'Library healed successfully.');
    }

    /**
     * Admin-only: return the books currently in a user's library (book_user table)
     * along with a breakdown of their paid purchases so the admin can spot gaps.
     * GET /admin/users/{userId}/library
     */
    public function adminGetUserLibrary(int $userId): JsonResponse
    {
        $user = User::find($userId);
        if (! $user) {
            return $this->error('User not found.', 404);
        }

        // What the user currently owns (book_user pivot)
        $ownedBooks = DB::table('book_user')
            ->where('user_id', $user->id)
            ->join('books', 'books.id', '=', 'book_user.book_id')
            ->select('books.id', 'books.title', 'books.status', 'book_user.created_at as added_at')
            ->orderByDesc('book_user.created_at')
            ->get();

        // Paid digital purchases
        $paidDigitalIds = DigitalBookPurchaseItem::whereHas('digitalBookPurchase', fn ($q) =>
            $q->where('user_id', $user->id)->whereIn('status', ['paid', 'completed'])
        )->pluck('book_id')->all();

        // Paid IAP purchases
        $paidIapIds = Transaction::where('user_id', $user->id)
            ->whereIn('payment_provider', ['apple', 'google_play'])
            ->whereIn('status', ['success', 'succeeded'])
            ->whereRaw("meta_data->>'book_id' IS NOT NULL")
            ->pluck(DB::raw("(meta_data->>'book_id')::integer"))
            ->all();

        $allPaidIds  = array_values(array_unique(array_merge($paidDigitalIds, $paidIapIds)));
        $ownedIds    = $ownedBooks->pluck('id')->all();
        $missingIds  = array_values(array_diff($allPaidIds, $ownedIds));

        return $this->success([
            'user'         => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'library'      => $ownedBooks,
            'owned_count'  => $ownedBooks->count(),
            'paid_count'   => count($allPaidIds),
            'missing_ids'  => $missingIds,
        ], 'Library fetched successfully.');
    }

    /**
     * Admin-only: heal ALL users' libraries in one pass.
     * Finds every user who has paid purchases not reflected in book_user
     * and syncs them. Safe to run multiple times â€” addBooksToUserLibrary
     * is idempotent.
     * POST /admin/heal-all-libraries
     */
    public function adminHealAllLibraries(): JsonResponse
    {
        // Lift the PHP execution time limit â€” this endpoint may need to process
        // many users and must not be killed mid-run, leaving partial state.
        set_time_limit(0);

        $healedUsers  = 0;
        $healedBooks  = 0;
        $errors       = [];

        // Collect every user_id that has at least one paid purchase of any kind.
        $userIds = collect()
            ->merge(
                DigitalBookPurchase::whereIn('status', ['paid', 'completed'])
                    ->pluck('user_id')
            )
            ->merge(
                Transaction::whereIn('payment_provider', ['apple', 'google_play'])
                    ->whereIn('status', ['success', 'succeeded'])
                    ->whereRaw("meta_data->>'book_id' IS NOT NULL")
                    ->pluck('user_id')
            )
            ->merge(
                AudioBookPurchase::whereIn('status', ['paid', 'completed'])
                    ->pluck('user_id')
            )
            ->unique()
            ->values();

        foreach ($userIds as $uid) {
            try {
                $user = User::find($uid);
                if (! $user) {
                    continue;
                }

                $ownedIds = DB::table('book_user')->where('user_id', $uid)->pluck('book_id')->all();

                $digitalIds = DigitalBookPurchaseItem::whereHas('digitalBookPurchase', fn ($q) =>
                    $q->where('user_id', $uid)->whereIn('status', ['paid', 'completed'])
                )->pluck('book_id')->all();

                $iapIds = Transaction::where('user_id', $uid)
                    ->whereIn('payment_provider', ['apple', 'google_play'])
                    ->whereIn('status', ['success', 'succeeded'])
                    ->whereRaw("meta_data->>'book_id' IS NOT NULL")
                    ->pluck(DB::raw("(meta_data->>'book_id')::integer"))
                    ->all();

                $audioIds = AudioBookPurchase::where('user_id', $uid)
                    ->whereIn('status', ['paid', 'completed'])
                    ->pluck('book_id')
                    ->all();

                $missingIds = array_values(array_diff(
                    array_unique(array_merge($digitalIds, $iapIds, $audioIds)),
                    $ownedIds
                ));

                if (! empty($missingIds)) {
                    app(BookPurchaseService::class)->addBooksToUserLibrary($user, $missingIds);
                    Log::info("adminHealAllLibraries healed user {$uid}: books " . implode(',', $missingIds));
                    $healedUsers++;
                    $healedBooks += count($missingIds);
                }
            } catch (\Throwable $e) {
                Log::error("adminHealAllLibraries failed for user {$uid}: " . $e->getMessage());
                $errors[] = $uid;
            }
        }

        return $this->success([
            'users_checked'  => $userIds->count(),
            'users_healed'   => $healedUsers,
            'books_added'    => $healedBooks,
            'failed_user_ids' => $errors,
        ], $healedUsers > 0
            ? "Healed {$healedBooks} missing book(s) across {$healedUsers} user(s)."
            : 'All libraries are already in sync.');
    }
}
