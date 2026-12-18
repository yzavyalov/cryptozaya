<?php

return [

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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'chaingateway' => [
        'token' => env('CHAINGATEWAY_TOKEN'),
        'base_url' => env('CHAINGATEWAY_BASE_URL'),
    ],

    'currencyfreaks' => [
        'url' => 'https://api.currencyfreaks.com/v2.0/rates/latest',
        'key' => env('EXCHANGE_SERVICE_API_KEY'),
    ],

    'tron' => [
        'grid_key' => env('TRON_GRID_KEY'),
        'url' => env('TRON_SERVICE_URL'),
        'secret' => env('TRON_SERVICE_SECRET'),
        'webhook_secret' => env('TRON_WEBHOOK_SECRET'),
    ],

    'ethereum' => [
        'webhook_secret' => env('ETH_WEBHOOK_SECRET'),
        'url' => env('ETH_SERVICE_URL'),
        'secret' => env('ETH_SERVICE_SECRET'),

        'tokens' => [
            'usdt' => env('ETH_USDT_CONTRACT'),
            'usdc' => env('ETH_USDC_CONTRACT'),
        ],
    ],

];
