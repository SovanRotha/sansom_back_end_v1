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

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],

    // Reads the daily AI recommendations aloud in Khmer on Telegram. The free tier covers
    // 500,000 characters a month. Without a key the recommendations are sent as text only.
    'azure_speech' => [
        'key' => env('AZURE_SPEECH_KEY'),
        'region' => env('AZURE_SPEECH_REGION', 'southeastasia'),
        'voice' => env('AZURE_SPEECH_VOICE', 'km-KH-SreymomNeural'),
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY') ?: env('openrouter_api_key'),
        'model' => env('OPENROUTER_MODEL', 'google/gemma-4-31b-it:free'),
        'fallback_models' => array_values(array_filter(array_map(
            'trim',
            explode(',', env(
                'OPENROUTER_FALLBACK_MODELS',
                'google/gemma-4-31b-it:free,nvidia/nemotron-3.5-lightning:free',
            )),
        ))),
        'vision_models' => array_values(array_filter(array_map(
            'trim',
            explode(',', env(
                'OPENROUTER_VISION_MODELS',
                'google/gemma-4-31b-it:free,google/gemma-4-26b-a4b-it:free,nvidia/nemotron-3.5-super-vl:free',
            )),
        ))),
    ],

    'fastforex' => [
        'api_key' => env('FASTFOREX_API_KEY'),
    ],

];
