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

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'zeapl' => [
        'url'         => env('ZEAPL_API_URL', 'https://api.zeapl.com/api/v1/messages'),
        'token'       => env('ZEAPL_TOKEN'),
        'waba_number' => env('ZEAPL_WABA_NUMBER'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Zerodha Kite Connect. The daily access token is NOT stored here: it is fetched from token_url (hourly by `kite:refresh-token`,
    // and by the Refresh Token / Sync from Kite buttons) and kept in this app's own `app_settings` table (see App\Services\KiteService).
    'kite' => [
        'api_key' => env('KITE_API_KEY'),
        // returns today's access token as plain text
        'token_url' => env('KITE_TOKEN_URL', 'https://hedge.avyaytech.in/get-token'),
    ],


    // ChartInk alerts → live trading. The webhook URL is <site>/api/chartink/<secret>; without a secret the webhook refuses everything.
    'chartink' => [
        'webhook_secret' => env('CHARTINK_WEBHOOK_SECRET'),
    ],

    // python/candle_storage.py — defaults to the project's own virtualenv
    'candles' => [
        'python' => env('PYTHON_BIN'),
    ],

    // Master switch for AI trade signals + paper trading. false = the Analyse button, the chart popup's Trade panel, the
    // Trade Signals page and its menu item are all off, and nothing can create a signal or a paper trade.
    'trade_signals' => [
        'enabled' => (bool) env('TRADE_SIGNALS_ENABLED', true),
    ],

    // The trade-signal analysis (App\Services\Trading\SignalAnalyst) can use OpenAI or Claude.
    // AI_PROVIDER = openai | anthropic; left empty it uses whichever key is set (OpenAI first).
    'ai' => [
        'provider'    => env('AI_PROVIDER'),
        // spending guard: analyses are refused once this many have been made today
        'max_per_day' => (int) env('AI_MAX_ANALYSES_PER_DAY', env('ANTHROPIC_MAX_ANALYSES_PER_DAY', 60)),
        // company research reports (web search + long answer, so each costs far more than a chart analysis): refused past this many a day
        'max_reviews_per_day' => (int) env('AI_MAX_REVIEWS_PER_DAY', 30),
        // technical reviews are cheap (own data, small model) and run for every tracked company each week
        'max_tech_reviews_per_day' => (int) env('AI_MAX_TECH_REVIEWS_PER_DAY', 300),
    ],

    'openai' => [
        'api_key'          => env('OPENAI_API_KEY'),
        'model'            => env('OPENAI_MODEL', 'gpt-5'),
        // reasoning models only (gpt-5, o-series): low | medium | high. Leave empty for a non-reasoning model such as gpt-4o.
        'reasoning_effort' => env('OPENAI_REASONING_EFFORT', 'medium'),

        // Company reviews (CompanyReviewer). FULL review = web research, run rarely; TECHNICAL refresh = our own data only, cheap, run monthly.
        'review_model'          => env('OPENAI_REVIEW_MODEL'),                    // empty = OPENAI_MODEL
        'review_effort'         => env('OPENAI_REVIEW_EFFORT', 'low'),            // low | medium | high ('' for a non-reasoning model)
        'review_search_context' => env('OPENAI_REVIEW_SEARCH_CONTEXT', 'low'),    // how much page text each web search brings in: low | medium | high
        'review_max_searches'   => (int) env('OPENAI_REVIEW_MAX_SEARCHES', 10),   // hard cap on web searches per full review
        'tech_model'            => env('OPENAI_TECH_MODEL', 'gpt-5.4-mini'),
        'tech_effort'           => env('OPENAI_TECH_EFFORT', 'low'),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model'   => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
    ],

];
