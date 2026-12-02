<?php

// The SBA Reads Bookstore: printed books sold on the website.
return [
    // Where pickup orders are collected.
    'pickup_address' => env('BOOKSTORE_PICKUP_ADDRESS', 'SBA Reads Bookstore, 1 James Robertson Road, Akerele, Surulere, Lagos, Nigeria'),

    // The account that owns bookstore books (their writers aren't SBA Reads users). Created on first import.
    'owner_email' => env('BOOKSTORE_OWNER_EMAIL', 'bookstore@sbareads.com'),

    // How long an unpaid order holds its copies before they go back on sale.
    'hold_minutes' => (int) env('BOOKSTORE_HOLD_MINUTES', 60),

    // Most copies of one edition in a single order.
    'max_per_item' => 20,
];
