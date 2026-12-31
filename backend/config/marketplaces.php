<?php

// Read-only account checks are independent of seller dispatch. Never place
// these credentials in the public frontend environment or send them to the UI.
return [
    // Independent of account verification, order import and dispatch.
    'catalogue' => [
        'amazon-uk' => ['read' => env('AMAZON_UK_OFFERS_ENABLED', false), 'write' => env('AMAZON_UK_PUBLISH_ENABLED', false)],
        'ebay-uk' => ['read' => env('EBAY_UK_OFFERS_ENABLED', false), 'write' => env('EBAY_UK_PUBLISH_ENABLED', false)],
    ],
    'checks_enabled' => env('CHANNEL_ACCOUNT_CHECKS_ENABLED', false),
    'ebay_environment' => env('EBAY_UK_ENVIRONMENT', 'sandbox'),
    'ebay_runame' => env('EBAY_UK_REDIRECT_URI'),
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
    'google-shopping' => [
        'account_id' => env('GOOGLE_MERCHANT_ACCOUNT_ID'),
        'credentials_file' => env('GOOGLE_MERCHANT_CREDENTIALS_FILE'),
        'client_id' => env('GOOGLE_MERCHANT_CLIENT_ID'),
        'client_secret' => env('GOOGLE_MERCHANT_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_MERCHANT_REFRESH_TOKEN'),
    ],
    'google-ads' => [
        'customer_id' => env('GOOGLE_ADS_CUSTOMER_ID'),
        'login_customer_id' => env('GOOGLE_ADS_LOGIN_CUSTOMER_ID'),
        'developer_token' => env('GOOGLE_ADS_DEVELOPER_TOKEN'),
        'client_id' => env('GOOGLE_ADS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_ADS_CLIENT_SECRET'),
        'refresh_token' => env('GOOGLE_ADS_REFRESH_TOKEN'),
    ],
];
