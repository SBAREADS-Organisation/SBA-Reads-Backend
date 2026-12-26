<?php

/**
 * Print-on-demand: authors sell printed copies of their books, printed in the SBA Reads hub and
 * delivered in Nigeria. Prices and the profit split are set by the team in the admin
 * (AppSetting keys print.*); these are the fixed rules and the starting values.
 */
return [
    // Hidden from authors and readers until the team switches it on. Staff can always use it.
    'enabled' => filter_var(env('PRINT_ON_DEMAND', false), FILTER_VALIDATE_BOOLEAN),

    // Approved book sizes (millimetres).
    'sizes' => [
        'a5' => ['label' => 'A5 (148 × 210 mm)', 'width' => 148.0, 'height' => 210.0],
        '6x9' => ['label' => '6 × 9 in (152.4 × 228.6 mm)', 'width' => 152.4, 'height' => 228.6],
    ],

    'min_pages' => 24,
    'max_pages' => 500,

    // Manuscript (formatted PDF) and cover rules, in millimetres.
    'bleed' => 3.0,               // extra on outer edges, trimmed off after printing
    'safe_zone' => 6.0,           // keep text this far inside the trim on the cover
    'margin' => 13.0,             // top, bottom and outside margin of inside pages
    'gutter_small' => 13.0,       // inside margin up to 150 pages
    'gutter_large' => 16.0,       // inside margin from 151 pages
    'gutter_large_from' => 151,
    'spine_text_min_pages' => 100,
    'dpi' => 300,

    // Starting values for what the team can change in the admin.
    'defaults' => [
        'paper_thickness_mm' => 0.06,   // per page, for 80 g paper; measure the hub's paper
        'min_markup_percent' => 30,     // the lowest price is print cost plus this
        'sba_share_percent' => 55,      // of the profit after print cost and the payment fee; the author gets the rest
        'price_step' => 100,            // the lowest price is rounded up to this many naira
    ],

    // Delivery in Nigeria. The two fees (Lagos, and everywhere else) are set by the team in the admin;
    // readers can't order until both are set.
    'delivery' => [
        'lagos' => 'Lagos',
        'lagos_time' => 'within 72 hours',
        'elsewhere_time' => 'in 5–7 business days',
        'states' => ['Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno', 'Cross River', 'Delta',
            'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT (Abuja)', 'Gombe', 'Imo', 'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi',
            'Kwara', 'Lagos', 'Nasarawa', 'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto', 'Taraba', 'Yobe', 'Zamfara'],
    ],

    // Most copies of a paperback in one order; a school, church or other group can order more.
    'max_copies' => 10,
    'bulk_max_copies' => 200,
    // Authors buying their own copies (or one proof copy before going on sale), at print cost.
    'author_max_copies' => 500,
    // Delivery is charged per parcel of up to this many copies.
    'copies_per_parcel' => 10,

    // Discount codes can take at most this much off; the price never drops below what covers printing.
    'discount_max_percent' => 90,
    // Authors may give affiliates up to this share of their own earnings on each copy.
    'affiliate_max_percent' => 50,

    // What the hub checks on every order before it is packed and shipped.
    'qc_checks' => [
        'copies' => 'The right number of copies, all of the right book',
        'pages' => 'Every page is there, in order, with nothing blank by mistake',
        'print' => 'Print is clear and sharp: no smudges, streaks or faded pages',
        'cover' => 'Cover is straight, colours look right, nothing important is cut off',
        'trim' => 'Trimmed square at the right size, no torn or folded pages',
        'binding' => 'Binding holds when the book is opened wide',
        'packed' => 'Wrapped, packed and labelled with the name, phone number and address',
    ],

    // Card payment fee taken by Paystack (local cards): a percentage plus a flat fee, the flat fee
    // waived below a threshold, and capped. It comes off before the profit is shared.
    'payment_fee' => ['percent' => 1.5, 'flat' => 100, 'flat_waived_below' => 2500, 'cap' => 2000],
];
