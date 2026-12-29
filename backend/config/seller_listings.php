<?php

return [
    // UK policy IDs belong to the seller. Never infer them from a list of policies.
    'ebay' => [
        'location' => env('EBAY_UK_LOCATION_KEY'),
        'aspects' => env('EBAY_UK_ITEM_ASPECTS', '{}'),
        'policies' => [
            'paymentPolicyId' => env('EBAY_UK_PAYMENT_POLICY_ID'),
            'returnPolicyId' => env('EBAY_UK_RETURN_POLICY_ID'),
            'fulfillmentPolicyId' => env('EBAY_UK_FULFILLMENT_POLICY_ID'),
        ],
        'trading_version' => env('EBAY_UK_TRADING_VERSION', '1423'),
    ],
];
