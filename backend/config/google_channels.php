<?php

return [
    'merchant_enabled' => env('GOOGLE_MERCHANT_SYNC_ENABLED', false),
    'feed_password' => env('GOOGLE_MERCHANT_FEED_PASSWORD'),
    'reports_enabled' => env('GOOGLE_ADS_REPORTS_ENABLED', false),
    'conversions_enabled' => env('GOOGLE_ADS_CONVERSIONS_ENABLED', false),
    'conversion_action_id' => env('GOOGLE_ADS_CONVERSION_ACTION_ID'),
    'campaigns_enabled' => env('GOOGLE_ADS_CAMPAIGN_CHANGES_ENABLED', false),
];
