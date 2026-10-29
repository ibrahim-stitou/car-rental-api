<?php

return [

    /*
    | Shared secret sent by the public website server (X-Website-Key). Only a
    | request carrying it may forward the visitor's real IP in X-Client-Ip;
    | otherwise the TCP peer address is used for rate limiting.
    */
    'api_key' => env('WEBSITE_API_KEY'),

    // Public URL of the website (links in e-mails, tracking page)
    'url' => env('WEBSITE_URL', 'http://localhost:3001'),

    'turnstile' => [
        'secret'     => env('TURNSTILE_SECRET_KEY'),
        'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
    ],

    'rate_limits' => [
        'public'            => (int) env('WEBSITE_RATE_PUBLIC', 120),       // reads per minute and per IP
        'submit_per_minute' => (int) env('WEBSITE_RATE_SUBMIT', 3),         // requests per minute and per IP
        'submit_per_day'    => (int) env('WEBSITE_RATE_SUBMIT_DAILY', 20),  // requests per day and per IP
    ],

    // Minimum delay between the request and the pickup time
    'min_lead_hours' => (int) env('WEBSITE_MIN_LEAD_HOURS', 2),

    'locales'        => ['fr', 'ar', 'en'],
    'default_locale' => 'fr',
];
