<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    'public_webhook_base_url' => rtrim(
        env('PUBLIC_WEBHOOK_BASE_URL', env('APP_URL', 'http://localhost:8000')),
        '/'
    ),

    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'graph_version' => env('META_GRAPH_VERSION', 'v22.0'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'redirect_uri' => env('META_REDIRECT_URI'),
        'scopes' => env(
            'META_SCOPES',
            'pages_show_list,pages_read_engagement,pages_manage_metadata,leads_retrieval,ads_management,pages_manage_ads'
        ),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI'),
        'developer_token' => env('GOOGLE_ADS_DEVELOPER_TOKEN'),
        'api_version' => env('GOOGLE_ADS_API_VERSION', 'v21'),
        'login_customer_id' => env('GOOGLE_ADS_LOGIN_CUSTOMER_ID'),
    ],

    'delivery' => [
        'timeout_seconds' => (int) env('DELIVERY_TIMEOUT_SECONDS', 15),
        'max_tries' => (int) env('DELIVERY_MAX_TRIES', 5),
    ],

    'retention_days' => (int) env('INBOUND_EVENT_RETENTION_DAYS', 90),
];
