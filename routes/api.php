<?php

use App\Http\Controllers\Address\AddressController;
use App\Http\Controllers\Admin\AppVersion\AppVersionController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Analytics\AnalyticsController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Author\AuthorDashboardController;
use App\Http\Controllers\Book\BookController;
use App\Http\Controllers\Book\BookDraftController;
use App\Http\Controllers\Book\DiscountCodeController;
use App\Http\Controllers\Category\CategoryController;
use App\Http\Controllers\IAP\AppStorePurchaseController;
use App\Http\Controllers\KYC\AdminKYCController;
use App\Http\Controllers\KYC\KYCController;
use App\Http\Controllers\Notification\NotificationsController;
use App\Http\Controllers\Order\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\Socials\SocialAuthController;
use App\Http\Controllers\Stripe\StripeWebhookController;
use App\Http\Controllers\Subscription\SubscriptionController;
use App\Http\Controllers\Transaction\TransactionsController;
use App\Http\Controllers\Withdrawal\StripeWithdrawalController;
use App\Http\Controllers\Withdrawal\WithdrawalController;
use App\Http\Controllers\AI\BookAIController;
use App\Http\Controllers\Audio\AudioController;
use App\Http\Controllers\Audio\AudioBookmarkController;
use App\Http\Controllers\Referral\ReferralCodeController;
use App\Http\Controllers\User\LinkedAccountController;
use App\Http\Controllers\User\UserController;
use App\Models\WebhookEvent;
use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\Exception\ApiError;
use Cloudinary\Configuration\Configuration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Stripe\StripeClient;
use App\Services\Paystack\CurrencyConversionService;

// Authentication Routes
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1')->name('login');
    Route::post('login/verify-otp', [AuthController::class, 'verifyLoginOtp'])->middleware('throttle:10,5')->name('login.verify-otp');
    Route::post('login/resend-otp', [AuthController::class, 'resendLoginOtp'])->middleware('throttle:3,5')->name('login.resend-otp');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:3,5')->name('forgot-password');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,5');
    Route::post('verify-reset-password-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:5,5');
    Route::get('invite/{token}', [AuthController::class, 'verifyInvite'])->name('verify-invite');
    Route::post('accept-invite', [AuthController::class, 'acceptInvite'])->middleware('throttle:10,5')->name('accept-invite');
});

// Withdrawal Routes
Route::middleware(['auth:sanctum'])->prefix('withdrawals')->group(function () {
    Route::post('/initiate', [WithdrawalController::class, 'initiate'])->name('withdrawals.initiate');
    Route::get('/history', [WithdrawalController::class, 'history'])->name('withdrawals.history');
    Route::get('/{id}', [WithdrawalController::class, 'show'])->name('withdrawals.show');
});

// User Routes
Route::prefix('user')->group(function () {
    Route::get('/', [UserController::class, 'index']);

    // Superadmin creation (public bootstrap route — secured separately via admin panel)
    // Route::post('/superadmin/create', [UserController::class, 'createSuperadmin']);

    Route::post('/register', [UserController::class, 'register']);
    Route::post('/verify-email', [UserController::class, 'verifyAuthorEmail'])->name('verify-email');
    Route::post('/resend-email-token', [UserController::class, 'resendVerificationToken'])->name('resend-email-token');

    // Admin User Management Routes
    Route::middleware(['auth:sanctum'])->group(function () {
        Route::middleware(['role:admin,superadmin'])->get('all', [UserController::class, 'allUsers']);
        Route::middleware(['role:admin,superadmin'])->delete('/{user_id}', [UserController::class, 'deleteUser'])->name('admin.user.delete')->where('user_id', '[0-9]+');
    });

    // User Management Routes
    Route::middleware(['auth:sanctum'])->group(function () {
        Route::prefix('profile')->group(function () {
            Route::get('/', [UserController::class, 'profile']);
            Route::post('/', [UserController::class, 'updateProfile']);
            Route::get('/{user_id}', [UserController::class, 'singleUserById'])->where('user_id', '[0-9]+');
            Route::post('/action/{action}/{user_id}', [UserController::class, 'adminAproveOrDeclineActionOnUser'])->name('admin-approve-decline-user');
            Route::middleware(['role:admin,superadmin'])->post('/bulk-action', [UserController::class, 'bulkAction'])->name('users.bulk-action');
            Route::patch('/preference', [UserController::class, 'updatePreferences']);
            Route::patch('/settings', [UserController::class, 'updateSettings']);
            Route::post('/device-token', [UserController::class, 'updateDeviceToken']);
        });

        // User Address Routes
        Route::prefix('address')->group(function () {
            Route::post('/', [AddressController::class, 'store']);
            Route::get('/all', [AddressController::class, 'addresses']);
        });

        // User Subscriptions Routes
        Route::prefix('subscriptions')->group(function () {
            Route::get('current', [SubscriptionController::class, 'current'])->name('subscription-current');
            Route::get('history', [SubscriptionController::class, 'history'])->name('subscription-history');
            Route::post('subscribe', [SubscriptionController::class, 'subscribe'])->name('subscribe');
        });

        // Refresh Token
        Route::post('token/refresh', function (Request $request) {
            return $request->user()->createToken('Personal Access Token');
        });

        // Logout
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');

        // Linked Account (dual account) Routes
        Route::prefix('linked-account')->group(function () {
            Route::post('/', [LinkedAccountController::class, 'create'])->name('linked-account.create');
            Route::get('/', [LinkedAccountController::class, 'show'])->name('linked-account.show');
            Route::delete('/', [LinkedAccountController::class, 'destroy'])->name('linked-account.destroy');
        });

        // Forgot Password
        Route::post('profile/change-password', [UserController::class, 'changePassword'])->name('change-password');

        // Self-service account deletion (password confirmation required)
        Route::delete('/account', [UserController::class, 'deleteOwnAccount'])->name('user.account.delete');

        // Voice Sample + Preview (for PDF-to-audio with author's cloned voice)
        Route::post('voice-sample',  [AudioController::class, 'uploadVoiceSample'])->name('upload-voice-sample');
        Route::get('voice-status',   [AudioController::class, 'getVoiceStatus'])->name('voice-status');
        Route::post('voice-preview', [AudioController::class, 'voicePreview'])->name('voice-preview');

        // User KYC Routes
        Route::prefix('kyc')->group(function () {
            Route::get('onboard', [UserController::class, 'onboard'])->name('onboard-account');
            Route::post('initiate', [KYCController::class, 'initiate_KYC'])->name('initiate-kyc');
            Route::post('upload-document', [KYCController::class, 'uploadDocument'])->name('upload-document');
            Route::post('upload-manual-document', [KYCController::class, 'uploadManualDocument'])->name('upload-manual-document');
            Route::get('status', [KYCController::class, 'kycStatus'])->name('kyc-status');
        });

        // Two-Factor Authentication (user-facing — available to all authenticated users)
        Route::prefix('2fa')->group(function () {
            Route::get('status',  [\App\Http\Controllers\Auth\TwoFactorController::class, 'status']);
            Route::post('setup',  [\App\Http\Controllers\Auth\TwoFactorController::class, 'setup']);
            Route::post('enable', [\App\Http\Controllers\Auth\TwoFactorController::class, 'enable']);
            Route::post('disable',[\App\Http\Controllers\Auth\TwoFactorController::class, 'disable']);
        });

        // User Payment Method Routes
        Route::prefix('payment_method')->group(function () {
            Route::get('list', [UserController::class, 'listPaymentMethods'])->name('list-payment-methods');
            Route::post('delete', [UserController::class, 'deletePaymentMethod'])->name('delete-payment-method');
            Route::post('add-card', [UserController::class, 'addCard'])->name('add-card');
            Route::post('add-bank-account', [UserController::class, 'addBankAccount'])->name('add-bank-account');
        });

        // User Notification Routes
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationsController::class, 'index'])->name('user-notifications');
            Route::post('{notification}/mark-as-read', [NotificationsController::class, 'markNotificationAsRead'])->name('mark-notification-as-read');
            Route::post('/mark-all-as-read', [NotificationsController::class, 'markAllNotificationsAsRead'])->name('mark-all-notifications-as-read');
        });

        Route::prefix('payouts')->group(function () {
            Route::get('/stripe/balance', [StripeWithdrawalController::class, 'getAuthorAccountBalance'])->name('user-balance');
            Route::post('/stripe/initiate', [StripeWithdrawalController::class, 'initiateStripePayout'])->name('stripe-payout');
        });
    });
});

// Subscription Routes
Route::prefix('subscriptions')->group(function () {
    Route::get('/', [SubscriptionController::class, 'available'])->name('available-subscriptions');
});

// Stripe Webhook Route
Route::post('/webhooks/stripe', StripeWebhookController::class)->name('handle-webhook');

// Where Stripe sends an author after its verification pages. Website authors go back to
// their verify page; app authors are handed back to the app, which closes the browser.
Route::get('/stripe/onboard/successful', fn (\Illuminate\Http\Request $r) => \App\Http\Controllers\User\UserController::stripeReturn($r, 'complete'))->name('stripe-onboard-success');
Route::get('/stripe/onboard/refresh',    fn (\Illuminate\Http\Request $r) => \App\Http\Controllers\User\UserController::stripeReturn($r, 'refresh'))->name('stripe-onboard-refresh');

Route::prefix('iap')->middleware(['auth:sanctum'])->group(function () {
    Route::post('appstore/verify-purchase',   [AppStorePurchaseController::class, 'verifyPurchase'])->name('verify-appstore-purchase');
    Route::post('appstore/purchase-intent',   [AppStorePurchaseController::class, 'createPurchaseIntent'])->name('iap.appstore.intent');
    Route::post('googleplay/verify-purchase', [\App\Http\Controllers\IAP\GooglePlayPurchaseController::class, 'verifyPurchase'])->name('verify-googleplay-purchase');
});

// Apple App Store Server Notifications — no auth, Apple calls this directly.
Route::post('iap/appstore/notifications', [AppStorePurchaseController::class, 'handleNotification'])->name('iap.appstore.notifications');

// Author wallet — unified balance + payout setup
Route::middleware(['auth:sanctum', 'role:author'])->prefix('author/wallet')->group(function () {
    Route::get('balance',         [\App\Http\Controllers\Author\AuthorWalletController::class, 'balance']);
    Route::get('ngn-banks',         [\App\Http\Controllers\Author\NGNBankAccountController::class, 'banks']);
    Route::post('resolve-account',  [\App\Http\Controllers\Author\NGNBankAccountController::class, 'resolveAccount']);
    Route::post('ngn-account',      [\App\Http\Controllers\Author\NGNBankAccountController::class, 'register']);
    Route::get('payout-info',        [\App\Http\Controllers\Author\NGNBankAccountController::class, 'payoutInfo']);
    Route::post('switch-stripe',     [\App\Http\Controllers\Author\NGNBankAccountController::class, 'switchToStripe']);
    Route::post('paystack-withdraw', [\App\Http\Controllers\Author\AuthorWalletController::class,   'paystackWithdraw']);
    Route::post('weekly-payout',     [\App\Http\Controllers\Author\AuthorWalletController::class,   'setWeeklyPayout']);

    // Manual USD payout requests (for Paystack-only authors with USD earnings)
    Route::get('payout-requests',    [\App\Http\Controllers\Author\PayoutRequestController::class, 'index']);
    Route::post('payout-requests',   [\App\Http\Controllers\Author\PayoutRequestController::class, 'store']);
});

// Paystack Routes
Route::prefix('paystack')->group(function () {
    Route::post('/payment/initialize', [\App\Http\Controllers\PaystackPaymentController::class, 'initializePayment'])
        ->middleware('auth:sanctum');
    Route::post('/webhook', [\App\Http\Controllers\PaystackPaymentController::class, 'handleWebhook'])->name('paystack.webhook');
    Route::get('/callback', [\App\Http\Controllers\PaystackPaymentController::class, 'handleCallback'])->name('paystack.callback');
});

// Book Routes
Route::middleware(['auth:sanctum'])->group(function () {
    // Public book endpoints (for readers)
    Route::get('books/upload-credentials', [BookController::class, 'uploadCredentials']);
    Route::get('books/draft',              [BookDraftController::class, 'get']);
    Route::post('books/draft',             [BookDraftController::class, 'save']);
    Route::delete('books/draft',           [BookDraftController::class, 'delete']);
    Route::post('books', [BookController::class, 'store']);
    Route::middleware(['role:admin,superadmin'])->get('books/all', [BookController::class, 'getAllBooks'])->name('get-all-books');

    //get my purchased books
    Route::get('books/my-purchases', [BookController::class, 'myPurchasedBooks']);
    Route::get('books/recommended', [BookController::class, 'recommended']);
    Route::post('books/purchase', [BookController::class, 'purchaseBooks'])->name('book.purchase');
    Route::post('books/apply-discount-code', [DiscountCodeController::class, 'apply'])->name('discount.apply');
    Route::post('books/{book}/discount-codes', [DiscountCodeController::class, 'store'])->name('discount.store')->where('book', '[0-9]+');
    Route::get('books/{book}/discount-codes', [DiscountCodeController::class, 'index'])->name('discount.index')->where('book', '[0-9]+');
    Route::put('discount-codes/{discountCode}', [DiscountCodeController::class, 'update'])->name('discount.update');
    Route::delete('discount-codes/{discountCode}', [DiscountCodeController::class, 'destroy'])->name('discount.destroy');
    Route::post('books/preview', [BookController::class, 'extractPreview']);
    Route::get('books/{id}', [BookController::class, 'show'])->name('book.show')->where('id', '[0-9]+');
    Route::get('books/{id}/reviews', [BookController::class, 'getReviews'])->where('id', '[0-9]+');
    Route::post('books/{id}/purchase-audio', [BookController::class, 'purchaseAudio'])->name('book.purchase-audio')->where('id', '[0-9]+');
    Route::put('books/{book}', [BookController::class, 'update']);
    Route::patch('books/{book}', [BookController::class, 'update']);
    // POST + _method=PUT allows multipart file uploads from mobile (PHP ignores
    // $_FILES on PUT requests; method spoofing routes this to update() correctly)
    Route::post('books/{book}/update', [BookController::class, 'update']);
    Route::patch('books/{book}/toggle-visibility', [BookController::class, 'toggleVisibility']);
    Route::middleware(['role:admin,superadmin'])->patch('books/{book}/archive', [BookController::class, 'toggleArchive']);
    Route::middleware(['role:admin,superadmin'])->patch('books/{book}/stock', [BookController::class, 'updateStock']);
    Route::middleware(['role:admin,superadmin'])->patch('books/{book}/featured', [BookController::class, 'setFeatured'])->name('book.set-featured');
    Route::middleware(['role:admin,superadmin'])->patch('books/{book}/ios-availability', [BookController::class, 'toggleIosAvailability'])->name('book.toggle-ios-availability');
    Route::middleware(['role:admin,superadmin'])->patch('books/{book}/ranking', [BookController::class, 'setRanking'])->name('book.set-ranking');
    Route::middleware(['role:admin,superadmin'])->patch('books/{book}/audio-price', [BookController::class, 'setAudioPrice'])->name('book.set-audio-price');
    Route::middleware(['role:admin,superadmin,author'])->delete('books/{book}', [BookController::class, 'destroy']);
    Route::middleware(['role:admin,superadmin'])->post('admin/users/{userId}/heal-library', [BookController::class, 'adminHealUserLibrary'])->name('admin.user.heal-library')->where('userId', '[0-9]+');
    Route::middleware(['role:admin,superadmin'])->get('admin/users/{userId}/library', [BookController::class, 'adminGetUserLibrary'])->name('admin.user.library')->where('userId', '[0-9]+');
    Route::middleware(['role:admin,superadmin'])->post('admin/heal-all-libraries', [BookController::class, 'adminHealAllLibraries'])->name('admin.heal-all-libraries');

    // Reader-specific endpoints
    Route::post('books/{id}/start-reading', [BookController::class, 'startReading'])->where('id', '[0-9]+');
    Route::get('books/user/reading-progress', [BookController::class, 'userProgress']);
    Route::get('books/{id}/reading-state', [\App\Http\Controllers\Book\ReadingStateController::class, 'show'])->where('id', '[0-9]+');
    Route::post('books/{id}/reading-state', [\App\Http\Controllers\Book\ReadingStateController::class, 'update'])->where('id', '[0-9]+');
    Route::post('books/{id}/reviews', [BookController::class, 'postReview'])->where('id', '[0-9]+');
    Route::get('books/bookmarks/all', [BookController::class, 'getAllBookmarks']);
    Route::post('books/{id}/bookmark', [BookController::class, 'bookmark'])->where('id', '[0-9]+');
    Route::middleware(['role:admin,superadmin'])->post('books/{action}/{bookId}', [BookController::class, 'auditAction'])
        ->where('action', '^(request_changes|approve|decline|restore)$');
    Route::middleware(['role:admin,superadmin'])->post('books/bulk-action', [BookController::class, 'bulkAction'])->name('books.bulk-action');
    Route::delete('books/{id}/bookmark', [BookController::class, 'removeBookmark'])->where('id', '[0-9]+');

    // Audio bookmark routes
    Route::get('books/{bookId}/audio-bookmarks', [AudioBookmarkController::class, 'index'])->where('bookId', '[0-9]+');
    Route::post('books/{bookId}/audio-bookmarks', [AudioBookmarkController::class, 'store'])->where('bookId', '[0-9]+');
    Route::delete('books/{bookId}/audio-bookmarks/{bookmarkId}', [AudioBookmarkController::class, 'destroy'])->where('bookId', '[0-9]+')->where('bookmarkId', '[0-9]+');

    // Audio generation routes
    Route::post('books/{bookId}/generate-audio', [AudioController::class, 'generateAudio'])->name('book.generate-audio');
    Route::get('books/{bookId}/audio-status', [AudioController::class, 'getAudioStatus'])->name('book.audio-status');
    Route::middleware(['role:admin,superadmin'])->post('books/{bookId}/reset-audio', [AudioController::class, 'resetAudio'])->name('book.reset-audio');
    Route::middleware(['role:admin,superadmin'])->post('admin/books/{bookId}/audio-backfill-chapters', [AudioController::class, 'backfillChapters'])->name('admin.book.audio-backfill-chapters');
    Route::middleware(['role:admin,superadmin'])->get('admin/elevenlabs/quota', [AudioController::class, 'getElevenLabsQuota'])->name('admin.elevenlabs.quota');

    // AI feature routes
    Route::post('books/{bookId}/ai/chat', [BookAIController::class, 'chat'])->name('book.ai.chat');
    Route::post('books/{bookId}/ai/generate-description', [BookAIController::class, 'generateDescription'])->name('book.ai.description');
    Route::post('books/{bookId}/ai/detect-chapters', [BookAIController::class, 'detectChapters'])->name('book.ai.detect-chapters');
    Route::get('books/{bookId}/ai/recommendations', [BookAIController::class, 'recommendations'])->name('book.ai.recommendations');
    Route::get('author/ai/insights', [BookAIController::class, 'aiInsights'])->name('author.ai.insights');

    // Author-specific endpoints (only for account_type = 'author')
    Route::middleware(['role:author'])->prefix('author')->group(function () {
        Route::get('my-books', [BookController::class, 'myBooks']);
        Route::get('dashboard', AuthorDashboardController::class);
        Route::get('transactions', [TransactionsController::class, 'getAuthorTransactions'])->name('author-transactions');
    });

    // Category Routes
    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::get('/{category}', [CategoryController::class, 'show']);
        Route::post('/', [CategoryController::class, 'store']);
        Route::put('/{category}', [CategoryController::class, 'update']);
        Route::delete('/{category}', [CategoryController::class, 'destroy']);
    });
});

// Account deletion requests: public so people who signed up with Google or Apple,
// or who can't sign in, can still use them. Required by the app stores.
Route::prefix('account-deletion')->group(function () {
    Route::post('request', [\App\Http\Controllers\AccountDeletionController::class, 'sendCode'])->middleware('throttle:3,5');
    Route::post('confirm', [\App\Http\Controllers\AccountDeletionController::class, 'confirm'])->middleware('throttle:5,5');
});
Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager'])->prefix('account-deletion-requests')->group(function () {
    Route::get('/', [\App\Http\Controllers\AccountDeletionController::class, 'index']);
    Route::post('/{id}/complete', [\App\Http\Controllers\AccountDeletionController::class, 'complete'])->where('id', '[0-9]+');
    Route::patch('/{id}', [\App\Http\Controllers\AccountDeletionController::class, 'update'])->where('id', '[0-9]+');
});

// SBA Creators: anyone can sell courses and downloads from their own store.
Route::prefix('creators')->group(function () {
    Route::get('plans', [\App\Http\Controllers\Creators\CreatorStudioController::class, 'plans']);
    Route::get('products', [\App\Http\Controllers\Creators\CreatorShopController::class, 'index']);
    Route::get('stores/{slug}', [\App\Http\Controllers\Creators\CreatorShopController::class, 'store']);
    Route::get('stores/{slug}/products/{productSlug}', [\App\Http\Controllers\Creators\CreatorShopController::class, 'product']);
    Route::get('products/{id}/quote', [\App\Http\Controllers\Creators\CreatorShopController::class, 'quote'])->where('id', '[0-9]+')->middleware('throttle:30,1');
    Route::post('stores/{slug}/subscribe', [\App\Http\Controllers\Creators\CreatorMarketingController::class, 'subscribe'])->middleware('throttle:5,1');
    Route::post('unsubscribe/{token}', [\App\Http\Controllers\Creators\CreatorMarketingController::class, 'unsubscribe'])->middleware('throttle:20,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('products/{id}/buy', [\App\Http\Controllers\Creators\CreatorShopController::class, 'buy'])->where('id', '[0-9]+')->middleware('throttle:20,1');
        Route::get('library', [\App\Http\Controllers\Creators\CreatorShopController::class, 'library']);
        Route::get('products/{id}/content', [\App\Http\Controllers\Creators\CreatorShopController::class, 'content'])->where('id', '[0-9]+');
        Route::post('lessons/{lessonId}/progress', [\App\Http\Controllers\Creators\CreatorShopController::class, 'progress'])->where('lessonId', '[0-9]+');
        Route::post('bookings/{purchaseId}/book', [\App\Http\Controllers\Creators\CreatorShopController::class, 'book'])->where('purchaseId', '[0-9]+')->middleware('throttle:20,1');
        Route::post('purchases/{purchaseId}/pay-instalment', [\App\Http\Controllers\Creators\CreatorShopController::class, 'payInstalment'])->where('purchaseId', '[0-9]+')->middleware('throttle:10,1');
        Route::post('products/{id}/auto-renew', [\App\Http\Controllers\Creators\CreatorShopController::class, 'autoRenew'])->where('id', '[0-9]+')->middleware('throttle:20,1');
        Route::post('stores/{slug}/affiliate', [\App\Http\Controllers\Creators\CreatorMarketingController::class, 'joinAffiliate'])->middleware('throttle:10,1');
        Route::get('affiliate', [\App\Http\Controllers\Creators\CreatorMarketingController::class, 'myAffiliates']);

        Route::prefix('studio')->controller(\App\Http\Controllers\Creators\CreatorMarketingController::class)->group(function () {
            Route::get('discounts', 'discounts');
            Route::post('discounts', 'createDiscount');
            Route::post('discounts/{id}', 'updateDiscount')->where('id', '[0-9]+');
            Route::delete('discounts/{id}', 'deleteDiscount')->where('id', '[0-9]+');
            Route::get('affiliates', 'affiliates');
            Route::post('affiliates/settings', 'affiliateSettings');
            Route::get('subscribers', 'subscribers');
            Route::get('subscribers/export', 'exportSubscribers');
            Route::post('broadcasts', 'broadcast')->middleware('throttle:5,1');
        });

        Route::prefix('studio')->controller(\App\Http\Controllers\Creators\CreatorStudioController::class)->group(function () {
            Route::get('store', 'show');
            Route::post('store', 'store');
            Route::post('store/update', 'update');
            Route::post('store/plan', 'buyPlan');
            Route::get('sales', 'sales');
            Route::get('products', 'products');
            Route::post('products', 'createProduct');
            Route::get('products/{id}', 'showProduct')->where('id', '[0-9]+');
            Route::post('products/{id}', 'updateProduct')->where('id', '[0-9]+');
            Route::delete('products/{id}', 'deleteProduct')->where('id', '[0-9]+');
            Route::post('products/{id}/upload-url', 'uploadUrl')->where('id', '[0-9]+');
            Route::get('products/{id}/attendees', 'attendees')->where('id', '[0-9]+');
            Route::post('products/{id}/check-in', 'checkIn')->where('id', '[0-9]+')->middleware('throttle:120,1');
            Route::get('products/{id}/slots', 'slots')->where('id', '[0-9]+');
            Route::post('products/{id}/slots', 'addSlots')->where('id', '[0-9]+');
            Route::delete('products/{id}/slots/{slotId}', 'deleteSlot')->where(['id' => '[0-9]+', 'slotId' => '[0-9]+']);
            Route::get('products/{id}/members', 'members')->where('id', '[0-9]+');
            Route::get('books', 'books');
            Route::post('products/{id}/lessons', 'createLesson')->where('id', '[0-9]+');
            Route::post('products/{id}/lessons/order', 'reorderLessons')->where('id', '[0-9]+');
            Route::post('products/{id}/lessons/{lessonId}', 'updateLesson')->where(['id' => '[0-9]+', 'lessonId' => '[0-9]+']);
            Route::delete('products/{id}/lessons/{lessonId}', 'deleteLesson')->where(['id' => '[0-9]+', 'lessonId' => '[0-9]+']);
        });
    });
});

// SBA Reads Bookstore: printed books sold on the website only (never listed in the app).
Route::prefix('bookstore')->controller(\App\Http\Controllers\Bookstore\BookstoreController::class)->group(function () {
    Route::get('books', 'index');
    Route::get('books/{book}', 'show');
    Route::get('info', 'info');
    Route::middleware(['auth:sanctum', 'throttle:20,1'])->post('checkout', 'checkout');
});

Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager'])->prefix('admin/bookstore')->controller(\App\Http\Controllers\Bookstore\AdminBookstoreController::class)->group(function () {
    Route::get('books', 'index');
    Route::post('books', 'store');
    Route::get('books/{id}', 'show')->where('id', '[0-9]+');
    Route::post('books/{id}', 'update')->where('id', '[0-9]+');
    Route::post('books/{id}/quick', 'quick')->where('id', '[0-9]+');
    Route::delete('books/{id}', 'destroy')->where('id', '[0-9]+');
    Route::post('import', 'import');
    Route::post('covers', 'covers');
    Route::get('orders', 'orders');
    Route::post('settings', 'settings');
});

// Print-on-demand: printed copies of authors' books (hidden from authors until switched on).
Route::middleware(['auth:sanctum', 'throttle:60,1'])->prefix('print')->controller(\App\Http\Controllers\Print\PrintController::class)->group(function () {
    Route::get('options', 'options');
    Route::post('quote', 'quote');
});

// Readers: the paperback for a book (public), and ordering it.
Route::middleware('throttle:120,1')->get('print/books/{bookId}', [\App\Http\Controllers\Print\PrintShopController::class, 'offer'])->where('bookId', '[0-9]+');
Route::middleware(['auth:sanctum', 'throttle:20,1'])->post('print/checkout', [\App\Http\Controllers\Print\PrintShopController::class, 'checkout']);
Route::middleware(['auth:sanctum', 'throttle:30,1'])->post('print/discount', [\App\Http\Controllers\Print\PrintShopController::class, 'discount']);
Route::middleware(['auth:sanctum', 'throttle:60,1'])->get('print/affiliate', [\App\Http\Controllers\Print\PrintShopController::class, 'affiliate']);
Route::middleware(['auth:sanctum', 'throttle:60,1'])->get('print/orders/{id}/invoice', [\App\Http\Controllers\Print\PrintShopController::class, 'invoice'])->where('id', '[0-9]+');
Route::middleware(['auth:sanctum', 'throttle:30,1'])->get('print/cover-template', [\App\Http\Controllers\Print\PrintController::class, 'coverTemplate']);
Route::middleware(['auth:sanctum', 'throttle:30,1'])->get('print/barcode', [\App\Http\Controllers\Print\PrintController::class, 'barcode']);

Route::middleware(['auth:sanctum', 'throttle:60,1'])->prefix('author/print')->controller(\App\Http\Controllers\Print\AuthorPrintController::class)->group(function () {
    Route::get('editions', 'index');
    Route::post('editions', 'store');
    Route::get('editions/{id}', 'show')->where('id', '[0-9]+');
    Route::post('editions/{id}', 'update')->where('id', '[0-9]+');
    Route::post('editions/{id}/upload-url', 'uploadUrl')->where('id', '[0-9]+');
    Route::post('editions/{id}/files', 'attachFile')->where('id', '[0-9]+');
    Route::post('editions/{id}/price', 'price')->where('id', '[0-9]+');
    Route::post('editions/{id}/publish', 'publish')->where('id', '[0-9]+');
    Route::post('editions/{id}/pause', 'pause')->where('id', '[0-9]+');
    Route::post('editions/{id}/isbn', 'isbn')->where('id', '[0-9]+');
    Route::post('editions/{id}/settings', 'settings')->where('id', '[0-9]+');
    Route::get('editions/{id}/discounts', 'discounts')->where('id', '[0-9]+');
    Route::post('editions/{id}/discounts', 'createDiscount')->where('id', '[0-9]+');
    Route::post('discounts/{discountId}', 'updateDiscount')->where('discountId', '[0-9]+');
    Route::delete('discounts/{discountId}', 'deleteDiscount')->where('discountId', '[0-9]+');
    Route::get('editions/{id}/copies', 'copiesQuote')->where('id', '[0-9]+');
    Route::post('editions/{id}/copies', 'orderCopies')->middleware('throttle:20,1')->where('id', '[0-9]+');
    Route::get('report', 'report');
});

Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager'])->prefix('admin/print')->controller(\App\Http\Controllers\Print\AdminPrintController::class)->group(function () {
    Route::get('settings', 'settings');
    Route::post('settings', 'saveSettings');
    Route::get('books/{id}/manuscript', 'manuscript')->where('id', '[0-9]+');
    Route::get('isbns', 'isbns');
    Route::post('isbns', 'addIsbns');
    Route::delete('isbns/{isbn}', 'deleteIsbn')->where('isbn', '[0-9]{13}');
    Route::get('report', 'report');
});

// The printing hub's paperback orders.
Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager', 'throttle:120,1'])->prefix('admin/print/jobs')->controller(\App\Http\Controllers\Print\AdminPrintJobsController::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{id}/files', 'files')->where('id', '[0-9]+');
    Route::post('{id}/start', 'start')->where('id', '[0-9]+');
    Route::post('{id}/check', 'check')->where('id', '[0-9]+');
    Route::get('{id}/photo', 'photo')->where('id', '[0-9]+');
    Route::post('{id}/ship', 'ship')->where('id', '[0-9]+');
    Route::post('{id}/deliver', 'deliver')->where('id', '[0-9]+');
    Route::post('{id}/cancel', 'cancel')->where('id', '[0-9]+');
});

Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager'])->prefix('admin/creators')->controller(\App\Http\Controllers\Creators\AdminCreatorsController::class)->group(function () {
    Route::get('/', 'overview');
    Route::get('{id}/products', 'products')->where('id', '[0-9]+');
    Route::post('{id}/suspend', 'setSuspended')->where('id', '[0-9]+');
    Route::post('products/{id}/hide', 'hideProduct')->where('id', '[0-9]+');
    Route::get('products/{id}/purchases', 'purchases')->where('id', '[0-9]+');
    Route::post('purchases/{id}/refund', 'refund')->where('id', '[0-9]+');
});

// Listing, publishing and ISBN applications
Route::post('applications', [\App\Http\Controllers\ApplicationController::class, 'store'])->middleware('throttle:5,60,applications');
Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager'])->prefix('applications')->group(function () {
    Route::get('/', [\App\Http\Controllers\ApplicationController::class, 'index']);
    Route::get('/{id}', [\App\Http\Controllers\ApplicationController::class, 'show'])->where('id', '[0-9]+');
    Route::patch('/{id}', [\App\Http\Controllers\ApplicationController::class, 'update'])->where('id', '[0-9]+');
});

Route::get('books', [BookController::class, 'index']);
Route::get('books/featured', [BookController::class, 'featured']);
Route::get('books/top-ranking', [BookController::class, 'topRanking']);
Route::get('books/best-sellers', [BookController::class, 'bestSellers']);

// Order Routes
Route::middleware(['auth:sanctum'])->group(function () {
    // Admin order management
    Route::middleware(['role:admin,superadmin'])->get('order', [OrderController::class, 'index']);

    // User order endpoints
    Route::post('order', [OrderController::class, 'store'])->name('create-order');
    Route::get('order/my-orders', [OrderController::class, 'userOrders'])->name('user-orders');
    Route::get('order/{id}', [OrderController::class, 'show'])->name('show-order');
    Route::get('order/track/{tracking_id}', [OrderController::class, 'track'])->name('track-order');
    Route::put('order/{id}/status-update', [OrderController::class, 'updateStatus'])->name('update-order-status');
});

// Transaction Routes
Route::middleware(['auth:sanctum'])->prefix('transaction')->group(function () {
    Route::get('/verify', [TransactionsController::class, 'verifyPayment']);
    Route::get('/my-transactions', [TransactionsController::class, 'getMyTransactions'])->name('my-transactions');
    Route::middleware(['role:admin,superadmin'])->get('/all', [TransactionsController::class, 'getAllTransactions']);
    Route::get('/{id}', [TransactionsController::class, 'getTransaction']);
    Route::post('/payment/status', [PaymentController::class, 'checkPaymentStatus']);
});

// Analytics Routes
Route::middleware(['auth:sanctum'])->prefix('analytics')->group(function () {
    Route::get('/', [AnalyticsController::class, 'index']);
    Route::get('/monthly-revenue', [AnalyticsController::class, 'monthlyRevenue']);
});

// Referral Code Routes (admin/superadmin only)
Route::middleware(['auth:sanctum', 'role:admin,superadmin,manager'])->prefix('referral-codes')->group(function () {
    Route::get('/', [ReferralCodeController::class, 'index']);
    Route::post('/', [ReferralCodeController::class, 'store']);
    Route::get('/{code}', [ReferralCodeController::class, 'show']);
    Route::delete('/{code}', [ReferralCodeController::class, 'destroy']);
});

// Admin Routes
Route::middleware(['auth:sanctum', 'role:manager,superadmin'])->prefix('admin')->group(function () {
    // Super admin only
    Route::middleware(['role:superadmin'])->group(function () {
        Route::post('invite-admin', [UserController::class, 'inviteAdmin']);
        Route::post('create-superadmin', [UserController::class, 'createSuperAdmin']);
    });

    // App Version Support Routes
    Route::prefix('app-versions-support')->group(function () {
        Route::get('/', [AppVersionController::class, 'index']);
        Route::post('/', [AppVersionController::class, 'store']);
        Route::put('/{id}', [AppVersionController::class, 'update']);
        Route::get('/{id}', [AppVersionController::class, 'show']);
        Route::delete('/{id}', [AppVersionController::class, 'destroy']);
    });

    // Admin Subscription Management Routes
    Route::prefix('subscriptions')->group(function () {
        Route::get('/', [SubscriptionController::class, 'available'])->name('subscriptions');
        Route::get('/{id}', [SubscriptionController::class, 'show'])->name('subscription');
        Route::post('/', [SubscriptionController::class, 'store'])->name('create-subscription');
        Route::put('/{id}', [SubscriptionController::class, 'update'])->name('update-subscription');
        Route::delete('/{id}', [SubscriptionController::class, 'destroy'])->name('delete-subscription');
    });

    // Admin KYC Management (manual verification for Nigerian and other non-Stripe authors)
    Route::prefix('kyc')->group(function () {
        Route::get('pending',  [AdminKYCController::class, 'pendingManual'])->name('admin.kyc.pending');
        Route::get('approved', [AdminKYCController::class, 'approved'])->name('admin.kyc.approved');
        Route::post('{user}/approve', [AdminKYCController::class, 'approve'])->name('admin.kyc.approve');
        Route::post('{user}/reject',  [AdminKYCController::class, 'reject'])->name('admin.kyc.reject');
        Route::post('{user}/notify',  [AdminKYCController::class, 'notify'])->name('admin.kyc.notify');
    });

    // Two-Factor Authentication Management
    Route::prefix('2fa')->group(function () {
        Route::get('status',  [\App\Http\Controllers\Auth\TwoFactorController::class, 'status']);
        Route::post('setup',  [\App\Http\Controllers\Auth\TwoFactorController::class, 'setup']);
        Route::post('enable', [\App\Http\Controllers\Auth\TwoFactorController::class, 'enable']);
        Route::post('disable',[\App\Http\Controllers\Auth\TwoFactorController::class, 'disable']);
    });

    // Admin IAP Payout Management (process Apple App Store earnings batch)
    Route::prefix('iap-payouts')->group(function () {
        Route::get('pending', [\App\Http\Controllers\Admin\IAPPayoutController::class, 'pending'])->name('admin.iap.pending');
        Route::post('process', [\App\Http\Controllers\Admin\IAPPayoutController::class, 'process'])->name('admin.iap.process');
        Route::post('process/{author}', [\App\Http\Controllers\Admin\IAPPayoutController::class, 'process'])->name('admin.iap.process.author');
    });

    // Manual USD payout requests — admin review and processing
    Route::prefix('usd-payout-requests')->group(function () {
        Route::get('/',               [\App\Http\Controllers\Admin\UsdPayoutRequestController::class, 'index'])->name('admin.usd-payout.index');
        Route::put('{payoutRequest}', [\App\Http\Controllers\Admin\UsdPayoutRequestController::class, 'process'])->name('admin.usd-payout.process');
    });

    // Admin Dashboard Route
    Route::get('dashboard', DashboardController::class);

    // Admin Announcements
    Route::prefix('announcements')->group(function () {
        Route::post('email-blast',                  [\App\Http\Controllers\Admin\AnnouncementController::class, 'emailBlast'])->name('admin.announcements.email-blast');
        Route::post('notify-bad-cover',             [\App\Http\Controllers\Admin\AnnouncementController::class, 'notifyBadCover'])->name('admin.announcements.notify-bad-cover');
        Route::post('notify-missing-id',            [\App\Http\Controllers\Admin\AnnouncementController::class, 'notifyMissingId'])->name('admin.announcements.notify-missing-id');
        Route::post('authors/{userId}/notify-cover',[\App\Http\Controllers\Admin\AnnouncementController::class, 'notifyAuthorCover'])->name('admin.announcements.notify-author-cover')->where('userId', '[0-9]+');
        Route::post('authors/{userId}/notify-id',   [\App\Http\Controllers\Admin\AnnouncementController::class, 'notifyAuthorId'])->name('admin.announcements.notify-author-id')->where('userId', '[0-9]+');
    });

    // AI Auto-Review
    Route::prefix('ai-review')->group(function () {
        Route::get('settings',                  [\App\Http\Controllers\Admin\AIReviewController::class, 'getSettings']);
        Route::patch('settings',                [\App\Http\Controllers\Admin\AIReviewController::class, 'updateSettings']);
        Route::get('stats',                     [\App\Http\Controllers\Admin\AIReviewController::class, 'stats']);
        Route::post('books/{bookId}',           [\App\Http\Controllers\Admin\AIReviewController::class, 'reviewBook']);
        Route::post('authors/{userId}',         [\App\Http\Controllers\Admin\AIReviewController::class, 'reviewAuthor']);
        Route::post('kyc/{userId}',             [\App\Http\Controllers\Admin\AIReviewController::class, 'reviewKYC']);
        Route::post('run-all-pending-books',    [\App\Http\Controllers\Admin\AIReviewController::class, 'reviewAllPendingBooks']);
        Route::post('run-all-pending-authors',  [\App\Http\Controllers\Admin\AIReviewController::class, 'reviewAllPendingAuthors']);
        Route::post('run-all-pending-kyc',      [\App\Http\Controllers\Admin\AIReviewController::class, 'reviewAllPendingKYC']);
    });
});

// Social Authentication Routes
Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirect']);
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'callback']);
Route::get('/auth/google', [SocialAuthController::class, 'redirectToProvider']);
Route::get('/auth/google/callback', [SocialAuthController::class, 'handleProviderCallback']);

// Simple public endpoints
Route::get('ping', function () {
    return response()->json([
        'message'     => 'Pong! Server is responding.',
        'timestamp'   => now()->toIso8601String(),
        'server_time' => now()->format('Y-m-d H:i:s'),
        'version'     => '1.0.1',
    ]);
});

Route::get('deploy-test', function () {
    return response()->json([
        'message'       => 'Deployment test successful!',
        'timestamp'     => now()->toIso8601String(),
        'server_time'   => now()->format('Y-m-d H:i:s'),
        'last_deployed' => now()->toDateTimeString(),
        'version'       => '1.0.1',
    ]);
});

// Superadmin-only Artisan / ops routes — never publicly accessible
Route::middleware(['auth:sanctum', 'role:superadmin'])->group(function () {
    Route::get('ops/migrate', function () {
        Artisan::call('migrate', ['--force' => true]);
        $output = Artisan::output();
        try {
            DB::select('SELECT 1');
            $conn   = DB::connection()->getConfig();
            $dbInfo = "Connected to {$conn['host']}/{$conn['database']}";
        } catch (\Exception $e) {
            $dbInfo = 'DB error: ' . $e->getMessage();
        }
        return response()->json(['message' => 'Migration executed', 'output' => $output, 'db' => $dbInfo]);
    });

    Route::get('ops/migrate/rollback', function () {
        Artisan::call('migrate:rollback', ['--force' => true]);
        return response()->json(['message' => 'Rollback executed', 'output' => Artisan::output()]);
    });

    Route::get('ops/seed', function () {
        Artisan::call('db:seed');
        return response()->json(['message' => 'Seeder run successfully', 'output' => Artisan::output()]);
    });

    Route::get('ops/clear', function () {
        Artisan::call('optimize:clear');
        return response()->json(['message' => 'Cache cleared successfully', 'output' => Artisan::output()]);
    });

    Route::get('ops/optimize', function () {
        Artisan::call('optimize');
        return response()->json(['message' => 'Optimized successfully', 'output' => Artisan::output()]);
    });

    Route::get('ops/storage-link', function () {
        Artisan::call('storage:link');
        return response()->json(['message' => 'Storage linked successfully', 'output' => Artisan::output()]);
    });

    Route::get('ops/routes', function () {
        Artisan::call('route:list');
        return response()->json(['data' => explode("\n", Artisan::output())]);
    });

    Route::get('ops/scribe', function () {
        Artisan::call('scribe:generate');
        return response()->json(['message' => 'Scribe docs generated', 'output' => Artisan::output()]);
    });

    Route::get('ops/debug-db', function () {
        $data = DB::select('SELECT * FROM roles');
        return response()->json(['status' => 'success', 'count' => count($data), 'data' => $data]);
    });

    Route::get('ops/show-db', function () {
        Artisan::call('db:show');
        return response()->json(['output' => Artisan::output()]);
    });

    Route::get('ops/log-test', function () {
        Log::info('Log test route accessed');
        return response()->json(['message' => 'Log test successful']);
    });
});

// Monitor Routes
Route::middleware(['monitor.auth'])->prefix('monitor')->group(function () {

    // Health check route
    Route::get('/health', function () {
        $status = 'ok';
        $checks = [];

        try {
            DB::connection()->getPdo();
            $checks['database'] = 'ok';
        } catch (\Exception $e) {
            $checks['database'] = 'error: ' . $e->getMessage();
            $status = 'degraded';
        }

        try {
            Cache::put('monitor_test', 'test', 10);
            $cacheValue = Cache::get('monitor_test');
            if ($cacheValue === 'test') {
                $checks['cache'] = 'ok';
            } else {
                $checks['cache'] = 'error: cache not working as expected';
                $status = 'degraded';
            }
        } catch (\Exception $e) {
            $checks['cache'] = 'error: ' . $e->getMessage();
            $status = 'degraded';
        }

        try {
            Storage::disk('local')->put('monitor_test.txt', 'test content');
            if (Storage::disk('local')->exists('monitor_test.txt')) {
                Storage::disk('local')->delete('monitor_test.txt');
                $checks['storage'] = 'ok';
            } else {
                $checks['storage'] = 'error: storage not writable';
                $status = 'degraded';
            }
        } catch (\Exception $e) {
            $checks['storage'] = 'error: ' . $e->getMessage();
            $status = 'degraded';
        }

        $responseCode = ($status === 'ok') ? 200 : 503;

        return response()->json([
            'status' => $status,
            'application' => config('app.name'),
            'environment' => config('app.env'),
            'checks' => $checks,
            'timestamp' => now()->toIso8601String(),
        ], $responseCode);
    });

    // Queue monitoring route
    Route::get('/queue', function () {
        $queueConnection = config('queue.default');
        $status = 'ok';
        $queueInfo = [];

        try {
            if ($queueConnection === 'database') {
                $pendingJobs = DB::table(config('queue.connections.database.table'))
                    ->where('queue', config('queue.connections.database.queue'))
                    ->whereNull('reserved_at')
                    ->count();
                $queueInfo['pending_jobs'] = $pendingJobs;
            } else {
                $queueInfo['pending_jobs'] = 'N/A (database queue only for direct count)';
            }

            $failedJobs = DB::table(config('queue.failed.table'))->count();
            $queueInfo['failed_jobs'] = $failedJobs;

            if ($failedJobs > 0) {
                $status = 'degraded';
            }
        } catch (\Exception $e) {
            $queueInfo['error'] = $e->getMessage();
            $status = 'error';
        }

        $responseCode = ($status === 'ok') ? 200 : 503;

        return response()->json([
            'status' => $status,
            'queue_connection' => $queueConnection,
            'queue_info' => $queueInfo,
            'timestamp' => now()->toIso8601String(),
        ], $responseCode);
    });

    // Schedule monitoring route
    Route::get('/schedule', function (Schedule $schedule) {
        $events = $schedule->events();
        $taskCount = count($events);
        $status = 'ok';
        $message = 'Scheduler is active and ' . $taskCount . ' tasks are registered.';

        if ($taskCount === 0) {
            $status = 'warning';
            $message = 'No scheduled tasks registered. Is scheduler running?';
        }

        return response()->json([
            'status' => $status,
            'message' => $message,
            'registered_tasks_count' => $taskCount,
            'timestamp' => now()->toIso8601String(),
        ], 200);
    });

    // Recent webhooks monitoring route
    Route::get('/webhooks/recent', function () {
        $recentEvents = WebhookEvent::orderByDesc('created_at')
            ->limit(20)
            ->get(['stripe_event_id', 'type', 'status', 'created_at', 'error_message']);

        return response()->json([
            'status' => 'ok',
            'recent_webhook_events' => $recentEvents,
            'timestamp' => now()->toIso8601String(),
        ], 200);
    });

    // Version information route
    Route::get('/version', function () {
        return response()->json([
            'status' => 'ok',
            'app_name' => config('app.name'),
            'app_env' => config('app.env'),
            'app_version' => config('app.version', '1.0.0'),
            'laravel_version' => app()->version(),
            'timestamp' => now()->toIso8601String(),
        ], 200);
    });

    // Stripe connection monitoring route
    Route::get('/stripe', function () {
        $status = 'ok';
        $message = 'Stripe API connection successful.';
        $details = [];

        try {
            $stripeSecret = config('services.stripe.secret');

            if (empty($stripeSecret)) {
                $status = 'error';
                $message = 'Stripe secret key is not configured.';
            } else {
                $stripe = new StripeClient(['api_key' => $stripeSecret]);
                $balance = $stripe->balance->retrieve();

                $details['balance_available'] = $balance->available;
                $details['balance_pending'] = $balance->pending;
                $details['default_currency'] = $balance->available[0]->currency ?? 'N/A';
            }
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $status = 'error';
            $message = 'Stripe API Error: ' . $e->getMessage();
            $details['stripe_code'] = $e->getStripeCode();
            $details['http_status'] = $e->getHttpStatus();
        } catch (\Throwable $e) {
            $status = 'error';
            $message = 'General error connecting to Stripe: ' . $e->getMessage();
        }

        $responseCode = ($status === 'ok') ? 200 : 503;

        return response()->json([
            'status' => $status,
            'message' => $message,
            'details' => $details,
            'timestamp' => now()->toIso8601String(),
        ], $responseCode);
    });

    // Cloudinary connection monitoring route
    Route::get('/cloudinary', function () {
        $status = 'ok';
        $message = 'Cloudinary API connection successful.';
        $details = [];

        try {
            Configuration::instance([
                'cloud_name' => config('services.cloud.cloud_name'),
                'api_key' => config('services.cloud.api_key'),
                'api_secret' => config('services.cloud.api_secret'),
            ]);

            $api = new AdminApi();
            $usage = $api->usage();

            $details['cloud_name'] = config('services.cloud.cloud_name');
            $details['storage_usage_bytes'] = $usage['storage']['usage'] ?? 'N/A';
            $details['media_count'] = $usage['objects']['usage'] ?? 'N/A';
        } catch (ApiError $e) {
            $status = 'error';
            $message = 'Cloudinary API Error: ' . $e->getMessage();
            $details['cloudinary_error_code'] = $e->getCode();
            $details['cloudinary_error_message'] = $e->getMessage();
        } catch (\Throwable $e) {
            $status = 'error';
            $message = 'General error connecting to Cloudinary: ' . $e->getMessage();
        }

        $responseCode = ($status === 'ok') ? 200 : 503;

        return response()->json([
            'status' => $status,
            'message' => $message,
            'details' => $details,
            'timestamp' => now()->toIso8601String(),
        ], $responseCode);
    });
});


// Currency conversion endpoint
Route::get('/currency/convert', function (Request $request) {
    $validated = $request->validate([
        'amount' => 'required|numeric|min:0.0000001',
        'from' => 'required|string|size:3',
        'to' => 'required|string|size:3',
    ]);

    $amount = (float) $validated['amount'];
    $from = strtoupper($validated['from']);
    $to = strtoupper($validated['to']);

    try {
        /** @var CurrencyConversionService $svc */
        $svc = app(CurrencyConversionService::class);

        if ($from === $to) {
            $rate = 1.0;
            $converted = $amount;
        } else {
            $rate = $svc->getExchangeRate($from, $to);
            $converted = $svc->convert($amount, $from, $to);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'amount' => $amount,
                'from' => $from,
                'to' => $to,
                'rate' => $rate,
                'converted_amount' => $converted,
                'formatted' => [
                    'from' => $svc->formatAmount($amount, $from),
                    'to' => $svc->formatAmount($converted, $to),
                ],
            ],
            'timestamp' => now()->toIso8601String(),
        ], 200);
    } catch (\Throwable $e) {
        Log::error('Currency conversion endpoint error: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to convert currency: ' . $e->getMessage(),
        ], 502);
    }
})->name('currency.convert');
