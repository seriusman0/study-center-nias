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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('APP_URL') . '/auth/google/callback',
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
    ],

    'jurnal_scan' => [
        'base_url' => env('JURNAL_SCAN_BASE_URL', 'http://172.21.0.1:20129/v1'),
        'api_key'  => env('JURNAL_SCAN_API_KEY'),
        'models'   => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'JURNAL_SCAN_MODELS',
                'oc/deepseek-v4.1-flash-free,oc/nemotron-3.5-super-vl-free,oc/mimo-v2.6-flash-free,openrouter/nvidia/nemotron-3.5-super-vl:free,openrouter/inclusionai/ling-3.2-flash:free,openrouter/nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free'
            ))
        ))),
        'timeout'  => (int) env('JURNAL_SCAN_TIMEOUT', 55),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
