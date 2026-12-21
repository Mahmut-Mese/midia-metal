<?php

return [

    'business_notification_email' => env('BUSINESS_NOTIFICATION_EMAIL', 'softwaredevelopment2181@gmail.com'),

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'bank_transfer' => [
        'bank_name' => env('BANK_TRANSFER_BANK_NAME'),
        'account_name' => env('BANK_TRANSFER_ACCOUNT_NAME'),
        'sort_code' => env('BANK_TRANSFER_SORT_CODE'),
        'account_number' => env('BANK_TRANSFER_ACCOUNT_NUMBER'),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'shipping' => [
        'tracking_poll_enabled' => env('SHIPPING_TRACKING_POLL_ENABLED', false),
        'provider' => 'direct_carriers',
        'mock' => env('SHIPPING_MOCK', false),
        'from_name' => env('SHIPPING_FROM_NAME', env('APP_NAME', 'Midia Metal')),
        'from_company' => env('SHIPPING_FROM_COMPANY', 'Midia Metal'),
        'from_email' => env('SHIPPING_FROM_EMAIL', 'softwaredevelopment2181@gmail.com'),
        'from_phone' => env('SHIPPING_FROM_PHONE', '+44 123 456 7890'),
        'from_address_line1' => env('SHIPPING_FROM_ADDRESS_LINE1', 'Unit 8A Cromwell Centre'),
        'from_address_line2' => env('SHIPPING_FROM_ADDRESS_LINE2', 'Roebuck Road, Hainault Business Park'),
        'from_city' => env('SHIPPING_FROM_CITY', 'Ilford'),
        'from_postcode' => env('SHIPPING_FROM_POSTCODE', 'IG6 3UG'),
        'from_county' => env('SHIPPING_FROM_COUNTY', 'Essex'),
        'from_country' => env('SHIPPING_FROM_COUNTRY', 'GB'),
        'default_parcel' => [
            'length' => (float) env('SHIPPING_DEFAULT_LENGTH', 30),
            'width' => (float) env('SHIPPING_DEFAULT_WIDTH', 20),
            'height' => (float) env('SHIPPING_DEFAULT_HEIGHT', 10),
            'distance_unit' => env('SHIPPING_DEFAULT_DISTANCE_UNIT', 'cm'),
            'weight' => (float) env('SHIPPING_DEFAULT_WEIGHT', 2),
            'mass_unit' => env('SHIPPING_DEFAULT_MASS_UNIT', 'kg'),
        ],
        'packaging' => [
            'padding_cm' => (float) env('SHIPPING_PACKAGE_PADDING_CM', 1),
            'tare_weight_kg' => (float) env('SHIPPING_PACKAGE_TARE_WEIGHT_KG', 0.15),
        ],
        'carriers' => [
            'dpd' => [
                'base_url' => env('DPD_BASE_URL', 'https://developers.api.customers.dpd.co.uk'),
                'key' => env('DPD_API_KEY'),
                'secret' => env('DPD_API_SECRET'),
                'service_code' => env('DPD_SERVICE_CODE'),
                'saturday_service_code' => env('DPD_SATURDAY_SERVICE_CODE'),
                'collection_cutoff' => env('DPD_COLLECTION_CUTOFF'),
                'service_name' => env('DPD_SERVICE_NAME', 'DPD Next Day'),
                'pricebook_enabled' => env('DPD_PRICEBOOK_ENABLED', true),
                // Null uses the owner's reconfirmed 16.5% proposal rate.
                'fuel_percent' => env('DPD_FUEL_PERCENT'),
                'limits' => [
                    'max_weight_kg' => (float) env('DPD_MAX_WEIGHT_KG', 30),
                    'max_dimensions_cm' => [
                        (float) env('DPD_MAX_LENGTH_CM', 100),
                        (float) env('DPD_MAX_WIDTH_CM', 70),
                        (float) env('DPD_MAX_HEIGHT_CM', 60),
                    ],
                    'max_dimension_sum_cm' => null,
                ],
            ],
            'palletways' => [
                'base_url' => env('PALLETWAYS_BASE_URL', 'https://api.palletways.com'),
                'api_key' => env('PALLETWAYS_API_KEY'),
                'depot_number' => env('PALLETWAYS_DEPOT_NUMBER'),
                'account_number' => env('PALLETWAYS_ACCOUNT_NUMBER'),
                'pricebook_enabled' => env('PALLETWAYS_PRICEBOOK_ENABLED', false),
                // Fuel policy and rate are selected explicitly for each environment.
                'fuel_mode' => env('PALLETWAYS_FUEL_MODE'),
                'fuel_percent' => env('PALLETWAYS_FUEL_PERCENT'),
                'fuel_basis' => env('PALLETWAYS_FUEL_BASIS'),
                'fuel_valid_from' => env('PALLETWAYS_FUEL_VALID_FROM'),
                'fuel_valid_until' => env('PALLETWAYS_FUEL_VALID_UNTIL'),
                'fuel_source' => env('PALLETWAYS_FUEL_SOURCE'),
                'booking_enabled' => env('PALLETWAYS_BOOKING_ENABLED', false),
                'confirm_bookings' => env('PALLETWAYS_CONFIRM_BOOKINGS', false),
                'packaging' => [
                    'tare_weight_kg' => (float) env('PALLETWAYS_PALLET_TARE_KG', 20),
                    'height_cm' => (float) env('PALLETWAYS_PALLET_HEIGHT_CM', 15),
                ],
                'tracking_poll_enabled' => env('PALLETWAYS_TRACKING_POLL_ENABLED', false),
                // Optional account-specific overrides for the UK lifecycle codes.
                'status_map' => json_decode((string) env('PALLETWAYS_STATUS_MAP', '{}'), true) ?: [],
                'limits' => [
                    'max_weight_kg' => 750,
                    'max_length_cm' => 120,
                    'max_width_cm' => 120,
                    'max_height_cm' => 220,
                ],
            ],
            'tuffnells' => [
                'base_url' => 'https://www.tuffnells.co.uk/api/v1',
                'enabled' => env('TUFFNELLS_ENABLED', false),
                'booking_enabled' => env('TUFFNELLS_BOOKING_ENABLED', false),
                'api_key' => env('TUFFNELLS_API_KEY'),
                'webhook_secret' => env('TUFFNELLS_WEBHOOK_SECRET'),
                'collection_option' => env('TUFFNELLS_COLLECTION_OPTION', 'next_day'),
                'limits' => [
                    'max_weight_kg' => 150,
                    'max_dimensions_cm' => [650, 300, 300],
                ],
            ],
        ],
    ],

    'frontend_deploy' => [
        'enabled' => env('FRONTEND_DEPLOY_TRIGGER_ENABLED', false),
        'token' => env('GITHUB_ACTIONS_TRIGGER_TOKEN'),
        'repository' => env('GITHUB_ACTIONS_REPOSITORY', 'Mahmut-Mese/midia-metal'),
        'workflow' => env('GITHUB_FRONTEND_DEPLOY_WORKFLOW', 'frontend-content-deploy.yml'),
        'ref' => env('GITHUB_FRONTEND_DEPLOY_REF', 'staging'),
        'debounce_seconds' => (int) env('FRONTEND_DEPLOY_DEBOUNCE_SECONDS', 60),
        'api_base' => env('GITHUB_API_BASE', 'https://api.github.com'),
    ],

];
