<?php

declare(strict_types=1);

return [
    // Class name implementing Nixforest\AutoBot\Contracts\PublisherInterface (required)
    'publisher' => env('AUTOBOT_PUBLISHER', ''),

    // Optional class names implementing MemberProviderInterface & ContentFilterInterface
    'members' => env('AUTOBOT_MEMBERS', null),
    'content_filter' => env('AUTOBOT_CONTENT_FILTER', null),

    // Storage: defaults to PdoStorage using Laravel's active DB connection
    'connection' => env('DB_CONNECTION', null),
    'table_prefix' => env('AUTOBOT_TABLE_PREFIX', 'autobot_'),

    // Multi-provider LLM configuration (gemini, openai, anthropic, ollama, or none)
    'llm' => [
        'driver' => env('BOT_LLM_DRIVER', 'none'),
        'api_key' => env('BOT_LLM_API_KEY', ''),
        'model' => env('BOT_LLM_MODEL', ''),
        'url' => env('BOT_LLM_URL', ''),
    ],

    // Optional Facebook Page Access Token for FacebookGraphCrawler
    'facebook_token' => env('BOT_FB_ACCESS_TOKEN', ''),
];
