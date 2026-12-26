<?php

// Only reviewed, merchant-fulfilled UK standard parcels. A separate
// production opt-in per seller is required even with valid credentials.
return [
    'amazon-uk' => [
        'enabled' => env('AMAZON_UK_DISPATCH_ENABLED', false),
        'seller' => env('AMAZON_UK_SELLER_ID'),
        'client_id' => env('AMAZON_UK_LWA_CLIENT_ID'),
        'client_secret' => env('AMAZON_UK_LWA_CLIENT_SECRET'),
        'refresh_token' => env('AMAZON_UK_REFRESH_TOKEN'),
        'carrier_code' => env('AMAZON_UK_DPD_CODE'),
        'service' => 'STANDARD',
    ],
    'ebay-uk' => [
        'enabled' => env('EBAY_UK_DISPATCH_ENABLED', false),
        'seller' => env('EBAY_UK_SELLER_ID'),
        'client_id' => env('EBAY_UK_CLIENT_ID'),
        'client_secret' => env('EBAY_UK_CLIENT_SECRET'),
        'refresh_token' => env('EBAY_UK_REFRESH_TOKEN'),
        'carrier_code' => env('EBAY_UK_DPD_CODE'),
        'service' => env('EBAY_UK_STANDARD_SERVICE'),
    ],
];
