<?php

// Separate consent for importing orders and consuming reserved channel stock.
return [
    'amazon-uk' => env('AMAZON_UK_ORDER_SYNC_ENABLED', false),
    'ebay-uk' => env('EBAY_UK_ORDER_SYNC_ENABLED', false),
];
