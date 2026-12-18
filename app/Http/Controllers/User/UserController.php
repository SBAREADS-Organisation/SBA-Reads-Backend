<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserResource;
use App\Mail\Onboarding\AdminInviteMail;
use App\Mail\Onboarding\StripeOnboardingMail;
use App\Mail\Onboarding\WelcomeEmail;
use App\Mail\Registration\AuthorVerificationToken;
use App\Mail\Registration\ReaderVerificationToken;
use App\Models\MediaUpload;
use App\Models\ReferralCode;
use App\Models\User;
use App\Services\Stripe\StripeConnectService;
use App\Traits\ApiResponse;
use Error;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Stripe\StripeClient;

class UserController extends Controller
{
    use ApiResponse;

    protected $stripe;
    //

    public function __construct(StripeConnectService $stripe /* KYCVerificationService $kycService */)
    {
        // $this->middleware('auth:sanctum');
        // $this->kycService = $kycService;
        $this->stripe = $stripe;
    }

    public function index()
    {
        return response()->json([
            'data' => null,
            'code' => 200,
            'message' => 'You have reached the users APIs.',
        ], 200, []);
    }

    public function register(Request $request)
    {
        try {
            // dd($request->all());

            // Validation logic
            $validator = Validator::make($request->all(), [
                'email' => 'required|unique:users',
                'password' => [
                    'required',
                    'string',
                    'min:8',
                    'regex:/[A-Z]/',
                    'regex:/[a-z]/',
                    'regex:/[0-9]/',
                    'regex:/[\W_]/',
                ],
                'account_type'  => 'required|string|in:reader,author',
                'date_of_birth' => [
                    'nullable',
                    'date',
                    'before:' . now()->subYears(14)->toDateString(),
                ],
                'referral_code' => [
                    'nullable',
                    'string',
                    'max:50',
                    function ($attribute, $value, $fail) {
                        if ($value && !ReferralCode::where('code', strtoupper($value))->where('active', true)->exists()) {
                            $fail('The referral code is invalid or no longer active.');
                        }
                    },
                ],
            ], [
                'email.required'              => 'Please enter your email address.',
                'email.unique'                => 'An account with this email already exists. Try logging in instead.',
                'password.required'           => 'Please create a password.',
                'password.min'                => 'Your password must be at least 8 characters long.',
                'password.regex'              => 'Your password must include at least one uppercase letter, one lowercase letter, one number, and one special character.',
                'account_type.required'       => 'Please select an account type (reader or author).',
                'account_type.in'             => 'Account type must be either "reader" or "author".',
                'date_of_birth.required'      => 'Please enter your date of birth.',
                'date_of_birth.date'          => 'Please enter a valid date of birth.',
                'date_of_birth.before'        => 'You must be at least 14 years old to create an account.',
            ]);

            // NOTE: set fullname to concatenate first_name and last_name

            if ($validator->fails()) {
                return $this->error(
                    'Please fix the errors below to create your account.',
                    400,
                    $validator->errors()
                );
                // return response()->json()->withErrors($validator)->withInput();
            }

            $accountType = $request->account_type;
            $email = $request->email;

            if ($accountType === 'author') {
                DB::beginTransaction();
                $cacheKey = "author_register_{$email}";
                $cached = Cache::get($cacheKey);

                // Check if email already exists as author
                $existingUser = User::where('email', $email)->first();
                if ($existingUser) {
                    return $this->error(
                        'Email already exists.',
                        409,
                        null
                    );
                }

                if ($cached) {
                    return $this->error(
                        'Action denied, you might have an active session.',
                        403,
                        null
                    );
                }

                $token = rand(1000, 9999);

                // Cache data for 10 minutes
                Cache::put($cacheKey, json_encode([
                    'email'            => $email,
                    'password'         => Hash::make($request->password),
                    'account_type'     => $accountType,
                    'default_login'    => 'email',
                    'token'            => $token,
                    'date_of_birth'    => $request->date_of_birth,
                    'referral_code'    => $request->referral_code ? strtoupper($request->referral_code) : null,
                ]), now()->addMinutes(10));

                // Send email with token (non-fatal — OTP is returned in response)
                try {
                    Mail::to($email)->send(new AuthorVerificationToken($token));
                } catch (\Throwable $mailErr) {
                    \Log::warning('Author verification email failed: ' . $mailErr->getMessage());
                }

                DB::commit();

                return $this->success(
                    ['email' => $email, 'otp' => $token],
                    'Verification token sent to your email. Please verify to continue.',
                    202
                );
            }

            // For readers - cache data and send OTP for email verification
            if ($accountType === 'reader') {
                $cacheKey = "reader_register_{$email}";
                $cached = Cache::get($cacheKey);

                $existingUser = User::where('email', $email)->first();
                if ($existingUser) {
                    return $this->error('Email already exists.', 409, null);
                }

                if ($cached) {
                    return $this->error('Action denied, you might have an active session.', 403, null);
                }

                $token = rand(1000, 9999);

                Cache::put($cacheKey, json_encode([
                    'email'         => $email,
                    'password'      => Hash::make($request->password),
                    'account_type'  => $accountType,
                    'default_login' => 'email',
                    'token'         => $token,
                    'date_of_birth' => $request->date_of_birth,
                    'referral_code' => $request->referral_code ?? null,
                ]), now()->addMinutes(10));

                try {
                    Mail::to($email)->send(new ReaderVerificationToken($token));
                } catch (\Throwable $mailErr) {
                    \Log::warning('Reader verification email failed: ' . $mailErr->getMessage());
                }

                return $this->success(
                    ['email' => $email, 'otp' => $token],
                    'Verification token sent to your email. Please verify to continue.',
                    202
                );
            } else {
                return $this->error(
                    'Invalid account type. Only reader and author are allowed.',
                    400,
                    null
                );
            }
        } catch (\Exception $e) {
            DB::rollBack();

            return $this->error(
                'An error occurred while registering the user.',
                500,
                config('app.debug') ? $e->getMessage() : 'An error occurred while registering the user',
                $e
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return $this->error(
                'An error occurred while registering the user.',
                500,
                config('app.debug') ? $th->getMessage() : 'An error occurred while registering the user',
                $th
            );
        }
    }

    // Create a super admin
    public function createSuperAdmin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name'  => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 400, $validator->errors());
        }

        try {
            $user = new User;
            $user->name          = $request->name;
            $user->email         = $request->email;
            $user->password      = Hash::make(\Str::random(32));
            $user->account_type  = 'superadmin';
            $user->default_login = 'email';
            $user->status        = 'invited';
            $user->save();

            $role = Role::firstOrCreate(['name' => 'superadmin']);
            $user->assignRole($role);

            $token     = \Str::random(64);
            $adminUrl  = config('app.admin_url', 'https://admin.sbareads.com');
            $inviteUrl = "{$adminUrl}/accept-invite?token={$token}&email=" . urlencode($user->email);

            Cache::put("admin_invite:{$token}", [
                'user_id' => $user->id,
                'email'   => $user->email,
                'role'    => 'superadmin',
            ], now()->addHours(72));

            Mail::to($user->email)->send(new AdminInviteMail($user, $inviteUrl, 'superadmin'));

            return $this->success([
                'user_id' => $user->id,
                'name'    => $user->name,
                'email'   => $user->email,
                'role'    => $user->getRoleNames()->first(),
            ], 'Super admin invited successfully. An invite email has been sent.', 201);
        } catch (\Exception $e) {
            return $this->error(
                'An error occurred while creating the super admin: ' . $e->getMessage(),
                500,
                $e->getMessage(),
                $e
            );
        }
    }

    // Resend verification token
    public function resendVerificationToken(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return $this->error(
                'Validation failed',
                400,
                $validator->errors()
            );
        }

        // Check if email already exists as author
        $existingUser = User::where('email', $request->email)->first();
        if ($existingUser) {
            return $this->error(
                'Email already exists.',
                409,
                null
            );
        }

        // Try author cache first, then reader
        $cacheKey = "author_register_{$request->email}";
        $cached = Cache::get($cacheKey);
        $isReader = false;

        if (! $cached) {
            $cacheKey = "reader_register_{$request->email}";
            $cached = Cache::get($cacheKey);
            $isReader = true;
        }

        if (! $cached) {
            return $this->error(
                'Verification expired or not found.',
                410,
                null
            );
        }

        $userData = json_decode($cached, true);
        $token = rand(1000, 9999);

        // Update the token in the cache
        Cache::put($cacheKey, json_encode(array_merge($userData, ['token' => $token])), now()->addMinutes(10));

        // Send reader or author email
        if ($isReader) {
            Mail::to($request->email)->send(new ReaderVerificationToken($token));
        } else {
            Mail::to($request->email)->send(new AuthorVerificationToken($token));
        }

        return $this->success(
            ['email' => $request->email],
            'New verification token sent to your email.',
            202
        );
    }

    public function verifyAuthorEmail(Request $request)
    {
        // dd($request->all());
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'token' => 'required|digits:4',
        ]);

        if ($validator->fails()) {
            return $this->error(
                'Validation failed',
                400,
                $validator->errors()
            );
        }

        // Check if email already exists as author
        $existingUser = User::where('email', $request->email)->first();
        if ($existingUser) {
            return $this->error(
                'Email already exists.',
                409,
                null
            );
        }

        // Try author cache first, then reader
        $cacheKey = "author_register_{$request->email}";
        $cached = Cache::get($cacheKey);
        $isReader = false;

        if (! $cached) {
            $cacheKey = "reader_register_{$request->email}";
            $cached = Cache::get($cacheKey);
            $isReader = true;
        }

        if (! $cached) {
            return $this->error(
                'Verification expired or not found.',
                410,
                null
            );
        }

        $userData = json_decode($cached, true);

        if ($userData['token'] != $request->token) {
            return $this->error(
                'Invalid verification token.',
                401,
                null
            );
        }

        try {
            DB::beginTransaction();

            $user = new User;
            $user->fill([
                'email'            => $userData['email'],
                'password'         => $userData['password'],
                'default_login'    => $userData['default_login'],
                'account_type'     => $userData['account_type'],
                'status'           => $isReader ? 'active' : 'unverified',
                'preferences'      => $isReader ? [] : null,
                'date_of_birth'    => $userData['date_of_birth'] ?? null,
                'referred_by_code' => isset($userData['referral_code']) ? strtoupper($userData['referral_code']) : null,
            ]);
            $user->save();

            $role = Role::where('name', 'user')->first();
            if ($role) {
                $user->assignRole($role);
            }

            // Create Stripe customer for readers (authors do this after KYC)
            if ($isReader) {
                $customer = $this->stripe->createCustomer($user);
                if ($customer instanceof JsonResponse) {
                    $customerData = (array) $customer->getData();
                    if (isset($customerData['error'])) {
                        DB::rollBack();
                        $user->delete();
                        return $this->error('Failed to create Stripe customer.', 400, config('app.debug') ? $customerData['data'] : null);
                    }
                }
            }

            Cache::forget($cacheKey);

            $welcomeName = ($user->name && strtolower($user->name) !== 'no name')
                ? $user->name
                : ucfirst(strtolower(explode('@', $user->email)[0]));
            try {
                Mail::to($user->email)->send(new WelcomeEmail($welcomeName, $user->account_type));
            } catch (\Throwable $mailErr) {
                \Log::warning('Welcome email failed: ' . $mailErr->getMessage());
            }

            if (! $isReader) {
                // Queue AI review in background for authors only
                \App\Jobs\ProcessAuthorAIReviewJob::dispatch($user->id)->onQueue('ai');
            }

            $user->refresh();

            // Generate Authentication Token
            $token = $user->createToken('auth_token')->plainTextToken;

            DB::commit();

            $message = $isReader
                ? 'Email verified. Welcome to SBA Reads!'
                : 'Author account created successfully, kindly proceed to verification.';

            return $this->success([
                'user_id' => $user->id,
                'email' => $user->email,
                'role' => $user->getRoleNames()->first(),
                'token' => $token,
                'account_type' => $user->account_type,
            ], $message, 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error(
                'An error occurred while creating the account.',
                500,
                config('app.debug') ? $e->getMessage() : 'Error creating account.',
                $e
            );
        }
    }

    public function profile(Request $request)
    {
        // dd($request);
        $user = $request->user()->load('bookmarks', 'kycInfo', 'purchasedBooks'); // ->only(['id', 'name', 'email', 'status', 'account_type', 'last_login_at']);
        // dd($user);

        return $this->success(
            new UserResource($user),
            'Profile retrieved successfully!',
            200
        );
    }

    public function updateProfile(Request $request)
    {
        try {
            $user = $request->user();

            // ── Validation ────────────────────────────────────────────────────
            $rules = [
                'name'                 => 'nullable|string|max:255',
                'profile_info.username'=> [
                    'nullable', 'string', 'max:255',
                    // Allow same-email dual accounts (reader + author) to share a
                    // username; only enforce uniqueness against different-email users.
                    Rule::unique('users', 'username')
                        ->ignoreModel($user)
                        ->where(fn ($q) => $q->where('email', '!=', $user->email)),
                ],
                'profile_info.bio'     => 'nullable|string|max:5000',
                'profile_info.pronouns'=> 'nullable|string|max:50',
                'preferences'          => 'nullable|array',
                'profile_picture'      => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            ];

            if ($user->account_type === 'author') {
                $rules = array_merge($rules, [
                    'socials'              => 'nullable|array|max:20',
                    'socials.*.platform'   => 'nullable|string|max:50',
                    // 'sometimes' skips the url rule when the value is missing or
                    // an empty string — prevents spurious validation failures when
                    // the mobile client sends blank social fields.
                    'socials.*.url'        => 'sometimes|nullable|url|max:2048',
                    'preferences.genres'   => 'nullable|array',
                    'preferences.genres.*' => 'nullable|string|max:50',
                ]);
            }

            $messages = [
                'profile_info.username.unique' => 'This pen name is already taken. Please choose a different one.',
                'profile_info.bio.max'         => 'Your bio is too long. Please keep it under 5000 characters.',
                'profile_picture.max'          => 'Profile photo is too large. Please choose a photo under 5MB.',
                'socials.*.url.url'            => 'One of your social links is not a valid URL.',
            ];

            $validator = Validator::make(
                array_merge($request->all(), $request->allFiles()),
                $rules,
                $messages
            );

            if ($validator->fails()) {
                $firstError = collect($validator->errors()->all())->first();
                return $this->error($firstError, 422, $validator->errors());
            }

            // ── Profile picture upload (non-fatal) ───────────────────────────
            $profilePicture  = is_array($user->profile_picture) ? $user->profile_picture : [];
            $pictureUploadId = null;

            if ($request->hasFile('profile_picture')) {
                try {
                    $upload = $this->mediaUploader()->upload(
                        $request->file('profile_picture'), 'user_avatar', $user
                    );
                    $profilePicture  = [
                        'public_id'  => (int) $upload['id'],
                        'public_url' => (string) $upload['url'],
                    ];
                    $pictureUploadId = (int) $upload['id'];
                } catch (\Throwable $uploadEx) {
                    Log::error('updateProfile: photo upload failed — continuing without new photo', [
                        'user_id' => $user->id,
                        'error'   => $uploadEx->getMessage(),
                    ]);
                }
            }

            // ── Core profile fields ───────────────────────────────────────────
            $penName = $request->input('profile_info.username');
            if ($penName) {
                $user->username   = $penName;
                $user->name       = $penName;
                $nameParts        = explode(' ', trim($penName), 2);
                $user->first_name = $nameParts[0];
                $user->last_name  = $nameParts[1] ?? '';
            } elseif ($request->filled('name')) {
                $user->name       = $request->input('name');
                $nameParts        = explode(' ', trim($request->input('name')), 2);
                $user->first_name = $nameParts[0];
                $user->last_name  = $nameParts[1] ?? '';
            }

            $user->bio             = $request->input('profile_info.bio') ?? $user->bio;
            $user->pronouns        = $request->input('profile_info.pronouns') ?? $user->pronouns;
            $user->profile_picture = $profilePicture;

            // ── Preferences (safe-decode guards against legacy / corrupt JSON) ─
            $rawPrefs            = $user->getRawOriginal('preferences');
            $existingPreferences = [];
            if ($rawPrefs) {
                $decoded = json_decode($rawPrefs, true);
                if (is_array($decoded)) $existingPreferences = $decoded;
            }
            $newPreferences    = is_array($request->input('preferences')) ? $request->input('preferences') : [];
            $user->preferences = array_merge($existingPreferences, $newPreferences);

            // ── Author-only fields ────────────────────────────────────────────
            if ($user->account_type === 'author') {
                if ($request->has('socials')) {
                    $rawInfo      = $user->getRawOriginal('profile_info');
                    $existingInfo = [];
                    if ($rawInfo) {
                        $decoded = json_decode($rawInfo, true);
                        if (is_array($decoded)) $existingInfo = $decoded;
                    }
                    // Strip empty-URL entries the mobile client may send
                    $socials = array_values(array_filter(
                        $request->input('socials', []),
                        fn ($s) => is_array($s) && !empty($s['url']) && filter_var($s['url'], FILTER_VALIDATE_URL)
                    ));
                    $user->profile_info = array_merge($existingInfo, ['socials' => $socials]);
                }

                $rawSettings      = $user->getRawOriginal('settings');
                $existingSettings = [];
                if ($rawSettings) {
                    $decoded = json_decode($rawSettings, true);
                    if (is_array($decoded)) $existingSettings = $decoded;
                }
                $newSettings    = is_array($request->input('settings')) ? $request->input('settings') : [];
                $user->settings = array_merge($existingSettings, $newSettings);
            }

            $user->save();

            if ($pictureUploadId) {
                MediaUpload::where('id', $pictureUploadId)->update([
                    'mediable_type' => 'user',
                    'mediable_id'   => $user->id,
                ]);
            }

            return $this->success(new UserResource($user), 'Profile updated successfully!');

        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            // Race-condition window between validation SELECT and the actual save.
            return $this->error('This pen name is already taken. Please choose a different one.', 422);
        } catch (\Throwable $th) {
            Log::error('updateProfile: unexpected error', [
                'user_id'   => $request->user()?->id,
                'exception' => get_class($th),
                'error'     => $th->getMessage(),
                'file'      => $th->getFile(),
                'line'      => $th->getLine(),
            ]);
            return $this->error(
                'An error occurred while updating your profile.',
                500,
                config('app.debug') ? '[' . get_class($th) . '] ' . $th->getMessage() : null
            );
        }
    }

    /**
     * Update settings for profile
     */
    public function updatePreferences(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'interests' => 'array',
                'sort_by' => 'required|in:popularity,recent',
                'items_per_page' => 'integer|min:1|max:50',
            ]);

            if ($validator->fails()) {
                return $this->error(
                    'Validation failed',
                    400,
                    $validator->errors()
                );
            }

            // Update the object to jsonb of preferences in the db
            $user = $request->user();
            $user->preferences = array_merge($user->preferences ?? [], $request->all());
            $user->save();

            return $this->success(
                $user->preferences,
                'Preferences updated successfully!',
                200
            );
        } catch (\Throwable $th) {
            // throw $th;
            // dd($th);
            return $this->error(
                'An error occurred while updating your preferences.',
                500,
                config('app.debug') ? $th->getMessage() : 'An error occurred while updating your preferences.',
                $th
            );
        }
    }

    /**
     * Update settings for profile
     */
    public function updateSettings(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'theme' => ['required', 'string', 'in:light,dark'],
                'notifications' => ['required', 'array', function ($attribute, $value, $fail) {
                    $allowedKeys = ['email', 'sms'];
                    foreach ($value as $key => $val) {
                        if (! in_array($key, $allowedKeys)) {
                            return $fail("The {$attribute} field contains an invalid key: {$key}.");
                        }
                        if (! is_bool($val)) {
                            return $fail("The value for {$attribute}.{$key} must be true or false.");
                        }
                    }
                }],
            ]);

            if ($validator->fails()) {
                return $this->error(
                    'Validation failed',
                    400,
                    $validator->errors()
                );
            }

            // Update the object to jsonb of settings in the db
            $user = $request->user();
            $user->settings = array_merge($user->settings ?? [], $request->all());
            $user->save();

            return $this->success(
                $user->settings,
                'Settings updated successfully!',
                200
            );
        } catch (\Throwable $th) {
            // throw $th;
            // dd($th);
            return $this->error(
                'An error occurred while updating your settings.',
                500,
                config('app.debug') ? $th->getMessage() : 'An error occurred while updating your settings.',
                $th
            );
        }
    }

    /**
     * Change password logic for logged in users. and email notification for password change
     */
    public function changePassword(Request $request)
    {
        try {
            // Validate request with a custom rule for current password using Hash::check
            $validator = Validator::make($request->all(), [
                'current_password' => [
                    'required',
                    function ($attribute, $value, $fail) use ($request) {
                        if (! Hash::check($value, $request->user()->password)) {
                            $fail('The current password is incorrect.');
                        }
                    },
                ],
                'new_password' => [
                    'required',
                    'string',
                    'min:8',
                    // Ensure at least one uppercase, one lowercase, one number, and one special character
                    'regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).+$/',
                ],
                'confirm_new_password' => ['required', 'same:new_password'],
            ]);

            if ($validator->fails()) {
                return $this->error(
                    'Validation failed',
                    400,
                    $validator->errors()
                );
            }

            $user = $request->user();
            $user->password = Hash::make($request->new_password);
            $user->save();

            $this->sendPasswordChangeEmail($user);

            return $this->success(
                null,
                'Password changed successfully!',
                200
            );
        } catch (\Throwable $th) {
            return $this->error(
                'An error occurred while changing your password.',
                500,
                config('app.debug') ? $th->getMessage() : 'An error occurred while changing your password.',
                $th
            );
        }
    }

    private function sendPasswordChangeEmail($user)
    {
        $details = [
            'subject' => 'Password Change Notification',
            'name' => $user->name,
            'body' => "Hello {$user->name},\n\nYour password has been successfully changed. If you did not authorize this change, please contact support immediately.",
        ];

        Mail::send('emails.password_change', $details, function ($message) use ($user, $details) {
            $message->to($user->email)
                ->subject($details['subject']);
        });
    }

    // Add a new payment method for the user reader
    public function addCard(Request $request)
    {
        try {
            $user = $request->user();

            // Validate request token received from frontend for payment method id
            $validator = Validator::make($request->all(), [
                'payment_method_id' => 'required|string',
            ]);

            if ($validator->fails()) {
                return $this->error(
                    'Validation failed',
                    400,
                    $validator->errors()
                );
            }

            // Ensure the user has a Stripe customer ID
            if (! $user->kyc_customer_id) {
                return $this->error(
                    'Stripe customer ID not found.',
                    400,
                    null
                );
            }

            $stripeResponse = $this->stripe->addCard($request->all(), $user);

            // Handle the mixed return type
            $responsePayload = []; // Data to return to the frontend

            if ($stripeResponse instanceof JsonResponse) {
                // Error returned from Stripe service
                $responseData = $stripeResponse->getData(true);
                $errorMessage = $responseData['error'] ?? 'Unknown error from payment service.';

                return $this->error(
                    'Failed to add payment method.',
                    $stripeResponse->getStatusCode(),
                    config('app.debug') ? $errorMessage : null
                );
            } elseif ($stripeResponse instanceof \App\Models\PaymentMethod) {
                // Payment method created successfully
                $responsePayload = $stripeResponse;
            } else {
                // Unexpected return type
                return $this->error(
                    'An internal error occurred due to an unexpected service response.',
                    500,
                    config('app.debug') ? 'Stripe service returned an unhandled type.' : null
                );
            }

            // Return success response with the prepared payload
            return $this->success(
                $responsePayload,
                'Payment method added successfully!',
                200
            );
        } catch (\Throwable $th) {
            return $this->error(
                'An error occurred while adding the payment method.',
                500,
                config('app.debug') ? $th->getMessage() : null, // Pass $th here if your error method handles debug details
                $th // Pass the actual exception object
            );
        }
    }

    // Add a new payment method for the user author add bank account
    public function addBankAccount(Request $request)
    {
        try {
            $user = $request->user();

            if ($user->account_type !== 'author') {
                return $this->error('Only authors can add a bank account.', 403);
            }

            if (! $user->kyc_account_id) {
                return $this->error('Please complete KYC verification before adding a bank account.', 400);
            }

            if ($user->kyc_status !== 'verified') {
                return $this->error('Your identity must be verified before you can add a bank account. Current status: ' . $user->kyc_status, 400);
            }

            $validator = Validator::make($request->all(), [
                'account_number'       => 'required|string',
                'routing_number'       => 'nullable|string',
                'sort_code'            => 'nullable|string',
                'account_holder_name'  => 'required|string|max:255',
                'account_holder_type'  => 'required|string|in:individual,company',
                'country'              => 'required|string|size:2|in:US,GB,CA,AU,FR,DE,IT,ES',
                'currency'             => 'required|string|size:3',
            ]);

            if ($validator->fails()) {
                return $this->error('Validation failed', 400, $validator->errors());
            }

            $bankAccount = $this->stripe->addBankAccount($request->all(), $user);

            if ($bankAccount instanceof \Illuminate\Http\JsonResponse) {
                $data = $bankAccount->getData(true);
                return $this->error($data['message'] ?? 'Failed to add bank account.', $bankAccount->getStatusCode());
            }

            return $this->success(
                $bankAccount,
                'Bank account added successfully!',
                200
            );
        } catch (\Throwable $th) {
            return $this->error(
                'An error occurred while adding the bank account.',
                500,
                config('app.debug') ? $th->getMessage() : null,
                $th
            );
        }
    }

    // Get a list of payment methods for the user
    public function listPaymentMethods(Request $request)
    {
        try {
            $user = $request->user();

            return $this->stripe->listPaymentMethods($user);

            // dd($paymentMethods);
            // convert to json
            // $paymentMethods = json_encode($paymentMethods);

            // dd(isset($paymentMethods['error']));

            // $paymentMethodsData = (array) $paymentMethods->getData();
            // $is_error = isset($paymentMethodsData['error']);
            // if ($is_error) {
            //     return response()->json([
            //         'data' => null,
            //         'code' => 400,
            //         'message' => $paymentMethods['error'],
            //     ], 400);
            // }

            // return response()->json([
            //     'data' => $paymentMethods,
            //     'code' => 200,
            //     'message' => 'Payment methods retrieved successfully!',
            // ], 200);
        } catch (\Throwable $th) {
            // throw $th;
            // dd($th);
            return $this->error(
                'An error occurred while retrieving payment methods.',
                500,
                config('app.debug') ? $th->getMessage() : 'An error occurred while retrieving payment methods.',
                $th
            );
        }
    }

    // ================================================================================================================================================
    //                                                 USER MANAGEMENT Controllers
    // ================================================================================================================================================
    public function allUsers(Request $request)
    {
        try {
            // Validate query parameters
            $validator = Validator::make($request->all(), [
                'per_page' => 'sometimes|integer|min:1|max:100',
                'page' => 'sometimes|integer|min:1',
                'search' => 'sometimes|string|max:255',
                'account_type' => 'sometimes|string|in:reader,author,superadmin',
                'status' => 'sometimes|string|in:active,inactive,unverified,suspended',
                'role' => 'sometimes|string|exists:roles,name',
                'sort_by' => 'sometimes|string|in:id,name,email,created_at,updated_at',
                'sort_order' => 'sometimes|string|in:asc,desc',
            ]);

            if ($validator->fails()) {
                return $this->error('Validation failed.', 400, $validator->errors());
                // return response()->json([
                //     'data' => null,
                //     'code' => 400,
                //     'message' => $validator->errors(),
                // ], 400);
            }

            // Default pagination values
            $perPage = $request->input('per_page', 20);
            $page = $request->input('page', 1);

            // Search and filter parameters
            $search = $request->input('search');
            $accountType = $request->input('account_type'/* , 'author' */);
            $status = $request->input('status'/* , 'verified' */);
            $role = $request->input('role');

            // Build query
            $query = User::with([
                'paymentMethods',
                'professionalProfile',
                'roles',
                'kycInfo',
                'purchasedBooks',
                'bookmarks',
            ]);

            // Search by email, name, or username
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('email', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%");
                });
            }

            // Filter by account type
            if ($accountType) {
                $query->where('account_type', $accountType);
            }

            // Filter by status
            if ($status) {
                $query->where('status', $status);
            }

            // Filter by role
            if ($role) {
                $query->whereHas('roles', function ($q) use ($role) {
                    $q->where('name', $role);
                });
            }

            // Sorting
            $sortBy = $request->input('sort_by', 'created_at');
            $sortOrder = $request->input('sort_order', 'desc');
            $query->orderBy($sortBy, $sortOrder);

            // Paginate
            $users = $query->paginate($perPage, ['*'], 'page', $page);

            return $this->success($users, 'Users retrieved successfully.', 200);
        } catch (\Throwable $e) {
            return $this->error(config('app.debug') ? $e->getMessage() : 'An error occurred while retrieving users.', 500);
            // return response()->json([
            //     'data' => null,
            //     'code' => 500,
            //     'message' => env('APP_DEBUG') ? $e->getMessage() : 'An error occurred while retrieving users.',
            // ], 500);
        }
    }

    public function singleUserById(Request $request, $id)
    {
        // dd('HERE>>>>', $request, $id);
        // Validate the ID parameter
        $validator = Validator::make(['id' => $id], [
            'id' => 'required|integer|exists:users,id',
        ]);

        if ($validator->fails()) {
            return $this->error(
                'Validation failed',
                400,
                $validator->errors()
            );
        }

        try {
            $user = User::with([
                'paymentMethods',
                'professionalProfile',
                'roles',
                'kycInfo',
                'purchasedBooks',
                'bookmarks',
            ])->find($id);

            if (! $user) {
                return $this->error(
                    'User not found.',
                    404,
                    null
                );
            }

            return $this->success(
                new UserResource($user),
                'User retrieved successfully.',
                200
            );
        } catch (\Throwable $e) {
            return $this->error(
                'An error occurred while retrieving the user.',
                500,
                config('app.debug') ? $e->getMessage() : 'An error occurred while retrieving the user.'
            );
        }
    }

    /**
     * Admin action to approve, decline, verify, suspend, etc. a user account.
     * Route: /user/{action}/{user_id}
     */
    public function adminAproveOrDeclineActionOnUser(Request $request, $action, $user_id)
    {
        // dd($action, $user_id, $request);
        // Allowed status actions
        $allowedActions = ['active', 'suspended', 'unverified', 'verified', 'pending', 'banned', 'rejected'];

        // Validate action
        if (! in_array($action, $allowedActions)) {
            return $this->error('Invalid action. Allowed actions: ' . implode(', ', $allowedActions), 400);
        }

        // Validate user
        $user = User::find($user_id);
        if (! $user) {
            $this->error('User not found.', 404);
        }

        // dd($user);

        // Special logic for verification
        if ($action === 'verified') {
            // dd($user);
            // Only authors can be verified
            if ($user->account_type !== 'author') {
                return $this->error('Only authors can be verified.', 400);
            }

            // // Ensure kyc status is verified
            // if($user->kyc_status !== 'verified') { //NOTE - Uncomment to enforce KYC verification
            //     return $this->error('Users kyc status is not verified', 400);
            // }

            // If already verified
            if ($user->status === 'verified') {
                return $this->error('User is already verified.', 409);
            }
        }

        // Update status
        $user->status = $action;
        $user->save();

        return $this->success(
            [
                'user_id' => $user->id,
                'status' => $user->status,
            ],
            "User status updated to '{$action}' successfully.",
            200
        );
    }

    /**
     * Permanently delete a reader account (admin only).
     * Cannot delete admins, superadmins, or authors via this endpoint.
     */
    public function deleteUser(Request $request, $user_id): \Illuminate\Http\JsonResponse
    {
        try {
            $user = User::find($user_id);

            if (! $user) {
                return $this->error('User not found.', 404);
            }

            // Superadmins cannot be deleted via this endpoint
            if ($user->account_type === 'superadmin') {
                return $this->error('Cannot delete a superadmin account.', 403);
            }

            // Prevent self-deletion
            if ($user->id === $request->user()->id) {
                return $this->error('You cannot delete your own account.', 403);
            }

            $email = $user->email;

            DB::transaction(function () use ($user) {
                $id = $user->id;

                // Author-specific: remove their books and related data
                if ($user->account_type === 'author') {
                    $bookIds = DB::table('books')->where('author_id', $id)->pluck('id')->toArray();
                    if (! empty($bookIds)) {
                        DB::table('book_user')->whereIn('book_id', $bookIds)->delete();
                        DB::table('book_user_bookmarks')->whereIn('book_id', $bookIds)->delete();
                        DB::table('reading_progress')->whereIn('book_id', $bookIds)->delete();
                        DB::table('book_reviews')->whereIn('book_id', $bookIds)->delete();
                        DB::table('digital_book_purchase_items')->whereIn('book_id', $bookIds)->delete();
                        DB::table('media_uploads')->where('mediable_type', 'book')->whereIn('mediable_id', $bookIds)->delete();
                        DB::table('books')->whereIn('id', $bookIds)->delete();
                    }
                    // Remove from co-author pivots on other books
                    DB::table('book_authors')->where('author_id', $id)->delete();
                    DB::table('withdrawals')->where('user_id', $id)->delete();
                    DB::table('stripe_payouts')->where('user_id', $id)->delete();
                }

                // Auth & session
                DB::table('personal_access_tokens')->where('tokenable_id', $id)->delete();
                DB::table('social_accounts')->where('user_id', $id)->delete();
                DB::table('linked_accounts')->where('user_id', $id)->delete();

                // Library & reading
                DB::table('book_user')->where('user_id', $id)->delete();
                DB::table('book_user_bookmarks')->where('user_id', $id)->delete();
                DB::table('reading_progress')->where('user_id', $id)->delete();

                // Content
                DB::table('book_reviews')->where('user_id', $id)->delete();
                DB::table('notifications')->where('notifiable_id', $id)->delete();

                // Payments & orders (kept for audit — only the user row is removed)
                // addresses, orders, payments, transactions remain for financial records

                // Spatie roles/permissions
                DB::table('model_has_roles')->where('model_id', $id)->where('model_type', get_class($user))->delete();
                DB::table('model_has_permissions')->where('model_id', $id)->where('model_type', get_class($user))->delete();

                // Profile media
                DB::table('media_uploads')->where('mediable_type', 'user')->where('mediable_id', $id)->delete();

                // KYC
                DB::table('k_y_c_verifications')->where('user_id', $id)->delete();
                DB::table('user_kyc_infos')->where('user_id', $id)->delete();

                // Delete the user
                $user->delete();
            });

            return $this->success(null, "User ({$email}) has been permanently deleted.", 200);

        } catch (\Throwable $th) {
            return $this->error('Failed to delete user.', 500);
        }
    }

    /**
     * Self-service account deletion — authenticated user deletes their own account.
     * Requires password confirmation to guard against accidental taps.
     */
    public function deleteOwnAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'password' => 'required|string',
        ]);

        // Social-login-only accounts have no local password
        if (empty($user->password)) {
            return $this->error(
                'Your account was created via social login and has no password. Please contact support@sbareads.com to delete your account.',
                422
            );
        }

        if (! Hash::check($request->password, $user->password)) {
            return $this->error('The password you entered is incorrect.', 422);
        }

        try {
            DB::transaction(function () use ($user) {
                $id = $user->id;

                // Author-specific cleanup
                if ($user->account_type === 'author') {
                    $bookIds = DB::table('books')->where('author_id', $id)->pluck('id')->toArray();
                    if (! empty($bookIds)) {
                        DB::table('book_user')->whereIn('book_id', $bookIds)->delete();
                        DB::table('book_user_bookmarks')->whereIn('book_id', $bookIds)->delete();
                        DB::table('reading_progress')->whereIn('book_id', $bookIds)->delete();
                        DB::table('book_reviews')->whereIn('book_id', $bookIds)->delete();
                        DB::table('digital_book_purchase_items')->whereIn('book_id', $bookIds)->delete();
                        DB::table('media_uploads')->where('mediable_type', 'book')->whereIn('mediable_id', $bookIds)->delete();
                        DB::table('books')->whereIn('id', $bookIds)->delete();
                    }
                    DB::table('book_authors')->where('author_id', $id)->delete();
                    DB::table('withdrawals')->where('user_id', $id)->delete();
                    DB::table('stripe_payouts')->where('user_id', $id)->delete();
                    DB::table('payout_requests')->where('user_id', $id)->delete();
                }

                // Auth & session
                DB::table('personal_access_tokens')->where('tokenable_id', $id)->delete();
                DB::table('social_accounts')->where('user_id', $id)->delete();
                DB::table('linked_accounts')->where('user_id', $id)->delete();

                // Library & reading
                DB::table('book_user')->where('user_id', $id)->delete();
                DB::table('book_user_bookmarks')->where('user_id', $id)->delete();
                DB::table('reading_progress')->where('user_id', $id)->delete();

                // Content
                DB::table('book_reviews')->where('user_id', $id)->delete();
                DB::table('notifications')->where('notifiable_id', $id)->delete();

                // Spatie roles/permissions
                DB::table('model_has_roles')->where('model_id', $id)->where('model_type', get_class($user))->delete();
                DB::table('model_has_permissions')->where('model_id', $id)->where('model_type', get_class($user))->delete();

                // Profile media
                DB::table('media_uploads')->where('mediable_type', 'user')->where('mediable_id', $id)->delete();

                // KYC
                DB::table('k_y_c_verifications')->where('user_id', $id)->delete();
                DB::table('user_kyc_infos')->where('user_id', $id)->delete();

                // user_subscriptions cascades via FK onDelete('cascade')
                $user->delete();
            });

            return $this->success(null, 'Your account has been permanently deleted.', 200);

        } catch (\Throwable $th) {
            return $this->error('Failed to delete account. Please try again or contact support@sbareads.com.', 500);
        }
    }

    /**
     * Bulk status update for multiple users (authors or readers).
     * Processes each user individually — partial failures do not block the rest.
     */
    public function bulkAction(Request $request): \Illuminate\Http\JsonResponse
    {
        $allowedActions = ['active', 'suspended', 'unverified', 'verified', 'pending', 'banned', 'rejected'];

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'ids'    => 'required|array|min:1|max:200',
            'ids.*'  => 'required|integer|exists:users,id',
            'action' => 'required|string|in:' . implode(',', $allowedActions),
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed.', 422, $validator->errors());
        }

        ['ids' => $ids, 'action' => $action] = $validator->validated();
        $succeeded = [];
        $failed    = [];

        foreach ($ids as $userId) {
            try {
                $user = User::findOrFail($userId);

                if ($action === 'verified' && $user->account_type !== 'author') {
                    $failed[] = ['id' => $userId, 'reason' => 'Only authors can be verified.'];
                    continue;
                }

                $user->status = $action;
                $user->save();
                $succeeded[] = $userId;
            } catch (\Throwable $e) {
                $failed[] = ['id' => $userId, 'reason' => $e->getMessage()];
                \Illuminate\Support\Facades\Log::warning("bulkAction user {$userId} failed: " . $e->getMessage());
            }
        }

        $msg = count($succeeded) . ' user(s) updated.';
        if (count($failed) > 0) {
            $msg .= ' ' . count($failed) . ' failed.';
        }

        return $this->success(['succeeded' => $succeeded, 'failed' => $failed], $msg);
    }

    /**
     * Super admin invites another admin
     */
    public function inviteAdmin(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email'          => 'required|email|unique:users,email',
            'name'           => 'required|string|max:255',
            'dashboard_role' => 'nullable|string|in:admin,editor,operations',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 400, $validator->errors());
        }

        try {
            DB::beginTransaction();

            $dashboardRole = $request->input('dashboard_role', 'admin');

            $user = new User;
            $user->name          = $request->name;
            $user->email         = $request->email;
            $user->password      = Hash::make(\Str::random(32));
            $user->account_type  = 'manager';
            $user->default_login = 'email';
            $user->status        = 'invited';
            $user->preferences   = ['dashboard_role' => $dashboardRole];
            $user->save();

            $role = Role::firstOrCreate(['name' => 'admin']);
            $user->assignRole($role);

            $token     = \Str::random(64);
            $adminUrl  = config('app.admin_url', 'https://admin.sbareads.com');
            $inviteUrl = "{$adminUrl}/accept-invite?token={$token}&email=" . urlencode($user->email);

            Cache::put("admin_invite:{$token}", [
                'user_id' => $user->id,
                'email'   => $user->email,
                'role'    => 'admin',
            ], now()->addHours(72));

            Mail::to($user->email)->send(new AdminInviteMail($user, $inviteUrl, 'admin'));

            DB::commit();

            return $this->success([
                'user_id'        => $user->id,
                'name'           => $user->name,
                'email'          => $user->email,
                'role'           => $user->getRoleNames()->first(),
                'account_type'   => $user->account_type,
                'dashboard_role' => $dashboardRole,
            ], 'Admin invited successfully. An invite email has been sent.', 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->error(
                'An error occurred while inviting the admin: ' . $e->getMessage(),
                500,
                $e->getMessage(),
                $e
            );
        }
    }

    /**
     * Save or update the authenticated user's Expo push token.
     */
    public function updateDeviceToken(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'device_token' => ['required', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 400, $validator->errors());
        }

        $request->user()->update(['device_token' => $request->device_token]);

        return $this->success(null, 'Device token saved.');
    }

    /**
     * Generates a Stripe onboarding link for the authenticated author.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    /** A link to Stripe's page where a verified author updates their details, bank account included. */
    private function stripeUpdateLink(Request $request, $user)
    {
        $stripe = app(\App\Services\Stripe\PlatformStripe::class)->client();
        $to = $request->query('return') === 'app' ? 'app' : 'web';

        try {
            $link = $stripe->accountLinks->create([
                'account'     => $user->kyc_account_id,
                'refresh_url' => route('stripe-onboard-refresh', ['to' => $to]),
                'return_url'  => route('stripe-onboard-success', ['to' => $to]),
                'type'        => 'account_update',
            ]);

            return response()->json(['status' => 'success', 'url' => $link->url, 'purpose' => 'update']);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            // Accounts that manage their own details on Stripe (Express) use Stripe's dashboard instead.
            try {
                $login = $stripe->accounts->createLoginLink($user->kyc_account_id);

                return response()->json(['status' => 'success', 'url' => $login->url, 'purpose' => 'update']);
            } catch (\Stripe\Exception\ApiErrorException $e2) {
                Log::error('Stripe update link failed', ['user_id' => $user->id, 'error' => $e->getMessage(), 'login_error' => $e2->getMessage()]);

                return $this->error("We couldn't open Stripe just now. Please try again, or email support@sbareads.com.", 502);
            }
        }
    }

    public function onboard(Request $request)
    {
        $user = $request->user();

        // Verified authors get Stripe's page for updating their details, where they can change the bank
        // their dollars are paid to.
        if ($user->kyc_status === 'verified') {
            if (empty($user->kyc_account_id)) {
                return $this->error('Your identity has already been verified.', 400);
            }

            return $this->stripeUpdateLink($request, $user);
        }

        if ($user->kyc_status === 'in-review') {
            return $this->error('Your identity is currently being reviewed. We\'ll notify you once it\'s complete.', 400);
        }

        if ($user->kyc_status === 'pending_manual') {
            return $this->error('Your account is undergoing manual review. No further action is needed.', 400);
        }

        // Permanent Stripe rejections (rejected.fraud, rejected.terms_of_service, etc.) cannot be
        // retried — Stripe will refuse the AccountLink or produce a dead-end onboarding page.
        if ($user->kyc_status === 'rejected') {
            $rejectionReason = $user->kyc_metadata['rejection_reason'] ?? null;
            if ($rejectionReason && str_starts_with((string) $rejectionReason, 'rejected.')) {
                return $this->error(
                    'Your account has been permanently declined by our payment processor. '
                    . 'Please contact support at support@sbareads.com for further assistance.',
                    422
                );
            }
        }

        if (empty($user->kyc_account_id)) {
            return $this->error('Stripe account not yet created. Please complete your KYC details first.', 400);
        }

        // Initialize the Stripe client
        try {
            $stripe = new StripeClient(config('services.stripe.secret'));

            // After Stripe, app authors are handed back to the app; everyone else to the website.
            $to = $request->query('return') === 'app' ? 'app' : 'web';
            $accountLink = $stripe->accountLinks->create([
                'account' => $user->kyc_account_id,
                'refresh_url' => route('stripe-onboard-refresh', ['to' => $to]),
                'return_url' => route('stripe-onboard-success', ['to' => $to]),
                'type' => 'account_onboarding',
                'collect' => 'eventually_due',
            ]);

            // Send onboarding link by email — non-fatal if mail fails
            try {
                Mail::to($user->email)->send(new StripeOnboardingMail($user, $accountLink));
            } catch (\Throwable $mailErr) {
                Log::warning('Stripe onboarding email failed', [
                    'user_id' => $user->id,
                    'error'   => $mailErr->getMessage(),
                ]);
            }

            return response()->json([
                'status' => 'success',
                'url'    => $accountLink->url,
            ]);

        } catch (\Stripe\Exception\ApiErrorException $e) {
            Log::error('Stripe Account Link creation failed', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => 'error',
                'message' => config('app.debug') ? $e->getMessage() : 'Unable to start onboarding. Please try again or contact support.',
            ], 500);
        }
    }

    /**
     * The page Stripe returns an author to. "complete" means they left Stripe's pages;
     * "refresh" means the link expired and a new one is needed. Either way the author's
     * status is checked fresh once they are back.
     */
    public static function stripeReturn(Request $request, string $status)
    {
        $website = rtrim((string) config('app.website_url'), '/') . '/author/verify?stripe=' . $status;
        if ($request->query('to') !== 'app') {
            return redirect()->away($website);
        }

        // The app opened Stripe in a secure browser that closes when it sees an sbareads:// link.
        // If the page was opened some other way (say, the emailed link on a computer), the buttons still work.
        $app = 'sbareads://stripe-return?status=' . $status;
        $title = $status === 'complete' ? 'Thanks — you can go back to SBA Reads' : 'Let\'s get you a fresh link';
        $body = $status === 'complete'
            ? 'Return to the app to see your verification status.'
            : 'That verification link expired. Return to the app and tap Continue Verification for a new one.';
        $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>SBA Reads</title><meta http-equiv="refresh" content="0;url=' . e($app) . '"></head>'
            . '<body style="font-family:system-ui,sans-serif;background:#FFF9F2;color:#3B2E27;text-align:center;padding:48px 20px">'
            . '<h1 style="font-size:22px">' . e($title) . '</h1><p style="color:#6b5d54">' . e($body) . '</p>'
            . '<p><a href="' . e($app) . '" style="display:inline-block;background:#E8A020;color:#2c221c;font-weight:700;padding:12px 22px;border-radius:12px;text-decoration:none">Open the SBA Reads app</a></p>'
            . '<p><a href="' . e($website) . '" style="color:#B4761A">Or continue on the website</a></p>'
            . '<script>location.href=' . json_encode($app) . ';</script></body></html>';

        return response($html)->header('Content-Type', 'text/html; charset=utf-8');
    }
}
