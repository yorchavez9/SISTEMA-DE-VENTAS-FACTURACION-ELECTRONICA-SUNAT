<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // API de facturación electrónica SUNAT (credenciales y URL son por empresa, ver empresa_integraciones)
    'sunat_api' => [
        'timeout' => (int) env('SUNAT_API_TIMEOUT', 30),
        'connect_timeout' => 5,
        'allowed_hosts' => array_filter(array_map('trim', explode(',', (string) env('SUNAT_API_ALLOWED_HOSTS', '')))),
        'allow_private_hosts' => (bool) env('SUNAT_API_ALLOW_PRIVATE_HOSTS', false),
    ],

];
