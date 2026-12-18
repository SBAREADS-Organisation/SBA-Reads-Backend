<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'webhook_url' => env('LOG_SLACK_WEBHOOK_URL'),
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URL'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'publishable' => env('STRIPE_PUBLISHABLE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'api_base' => env('STRIPE_API_BASE'),
    ],

    'cloud' => [
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME', 'default_cloud_name'),
        'api_key' => env('CLOUDINARY_API_KEY', 'default_key'),
        'api_secret' => env('CLOUDINARY_API_SECRET', 'default_secret'),
        'cloud_url' => env('CLOUDINARY_URL', ''),
        // 'secure'     => env('CLOUDINARY_SECURE', true),
        // 'cdn_subdomain' => env('CLOUDINARY_CDN_SUBDOMAIN', false),
    ],

    'account_deletion' => [
        'notify_email' => env('ACCOUNT_DELETION_NOTIFY_EMAIL', 'admin@sbareads.com'),
    ],

    'applications' => [
        'notify_email' => env('APPLICATIONS_NOTIFY_EMAIL', 'admin@sbareads.com'),
    ],

    'admin_requests' => [
        'notify_email' => env('ADMIN_REQUESTS_NOTIFY_EMAIL', 'admin@sbareads.com'),
    ],

    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'secret' => env('PAYSTACK_SECRET_KEY'),
        'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        'merchant_email' => env('PAYSTACK_MERCHANT_EMAIL'),
        // URL the callback redirects to after processing — the mobile WebView detects
        // this URL and shows the success screen. Set to the web checkout success page.
        'success_redirect_url' => env('PAYSTACK_SUCCESS_REDIRECT_URL'),
        'fail_redirect_url' => env('PAYSTACK_FAIL_REDIRECT_URL'),
    ],

    'currency' => [
        'api_key'          => env('CURRENCY_API_KEY', '0892ece648e6384b851037a3'),
        'base_url'         => env('CURRENCY_BASE_URL', 'https://v6.exchangerate-api.com/v6'),
        // Fallback NGN/USD rate when the live exchange-rate API is unavailable.
        // Review and update this value quarterly to reflect market rates.
        'ngn_usd_fallback' => env('NGN_USD_FALLBACK_RATE', 1600),
    ],

    'elevenlabs' => [
        'api_key'         => env('ELEVENLABS_API_KEY'),
        'default_voice_id' => env('ELEVENLABS_DEFAULT_VOICE_ID', 'EXAVITQu4vr4xnSDxMaL'), // ElevenLabs "Sarah" voice
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model'   => env('ANTHROPIC_MODEL', 'claude-sonnet-4-6'),
    ],

    // The public website, where Stripe's card page returns buyers to.
    'web' => [
        'url' => env('WEB_APP_URL', 'https://sbareads.com'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model'   => env('OPENAI_MODEL', 'gpt-4o'),
    ],
];
