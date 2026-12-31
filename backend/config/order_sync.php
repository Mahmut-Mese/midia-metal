<?php

// Separate consent for importing orders. Event receivers also require their own secrets.
return [
    'amazon-uk' => env('AMAZON_UK_ORDER_SYNC_ENABLED', false),
    'ebay-uk' => env('EBAY_UK_ORDER_SYNC_ENABLED', false),
    'amazon_event_secret' => env('AMAZON_UK_ORDER_EVENT_SECRET'),
    'ebay_verification_token' => env('EBAY_UK_ORDER_VERIFICATION_TOKEN'),
];
