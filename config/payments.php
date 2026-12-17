<?php

return [
    'digital_books' => [
        'platform_fee_percent' => 0.25,
        'author_payout_percent' => 0.75,
    ],

    'audio_books' => [
        'platform_fee_percent' => 0.70,
        'author_payout_percent' => 0.30,
    ],

    'payout_delay_days' => 7,

    // Wallets: earnings wait this many days before they can be withdrawn, so a refund or a
    // card dispute can still be covered.
    'wallet_hold_days' => (int) env('WALLET_HOLD_DAYS', 7),

    // After a payout bank account is changed, withdrawals wait this many hours (and the author is emailed),
    // so someone who gets into an account can't move the money straight out.
    'bank_change_hold_hours' => (int) env('BANK_CHANGE_HOLD_HOURS', 48),

    // Dollar withdrawals to an author whose Stripe account can receive payouts are sent automatically
    // (a Stripe transfer to their account; Stripe then pays their bank). Larger amounts, and authors
    // without a ready Stripe account, wait for the team to review them.
    'usd_auto_payout' => [
        'enabled' => filter_var(env('USD_AUTO_PAYOUT', true), FILTER_VALIDATE_BOOLEAN),
        'max_amount' => (float) env('USD_AUTO_PAYOUT_MAX', 1000),
        // Authors without a ready Stripe account but with a Nigerian bank are paid in naira at today's rate.
        'naira_conversion' => filter_var(env('USD_PAYOUT_IN_NAIRA', true), FILTER_VALIDATE_BOOLEAN),
    ],

    // Every Monday morning, each author's available balance is paid to their bank automatically
    // (like Selar), unless they switched it off. They can still withdraw any time in between.
    'weekly_payout' => [
        'enabled' => filter_var(env('WEEKLY_PAYOUT', true), FILTER_VALIDATE_BOOLEAN),
        'min_ngn' => (float) env('WEEKLY_PAYOUT_MIN_NGN', 1000),
        'min_usd' => (float) env('WEEKLY_PAYOUT_MIN_USD', 10),
    ],
];
