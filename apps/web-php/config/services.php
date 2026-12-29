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

    'moderation' => [
        'driver' => env('MODERATION_DRIVER', 'http'),
        'url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8001'),
        'timeout' => (int) env('AI_SERVICE_TIMEOUT', 12),
        'connect_timeout' => (int) env('AI_SERVICE_CONNECT_TIMEOUT', 2),
        'async' => (bool) env('MODERATION_ASYNC', true),
        'auto_ban_threshold' => (float) env('MODERATION_AUTO_BAN_THRESHOLD', 0.92),
        'strike_window_minutes' => (int) env('MODERATION_STRIKE_WINDOW_MINUTES', 5),
        'strike_block_threshold' => (int) env('MODERATION_STRIKE_BLOCK_THRESHOLD', 3),
        'strike_min_score' => (float) env('MODERATION_STRIKE_MIN_SCORE', 0.60),
        'strike_block_minutes' => (int) env('MODERATION_STRIKE_BLOCK_MINUTES', 15),
        'spoonerism_block_threshold' => (int) env('MODERATION_SPOONERISM_BLOCK_THRESHOLD', 4),
    ],

    'chat_push' => [
        'internal_url' => env('CHAT_PUSH_INTERNAL_URL'),
        'public_url' => env('CHAT_PUSH_PUBLIC_URL'),
        'secret' => env('CHAT_PUSH_SECRET'),
    ],

    'chat' => [
        'comment_rate_limit' => (int) env('CHAT_COMMENT_RATE_LIMIT', 30),
        'comment_ip_rate_limit' => (int) env('CHAT_COMMENT_IP_RATE_LIMIT', 300),
    ],

    'media' => [
        'rtmp_url' => env('MEDIA_RTMP_URL', 'rtmp://127.0.0.1:1935/live'),
        'hls_base_url' => env('MEDIA_HLS_BASE_URL'),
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

];
