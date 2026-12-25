<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Internal service-to-service authentication
    |--------------------------------------------------------------------------
    |
    | Laravel signs every request to the Go processing services with this
    | secret. The same value must appear as laravel-core=<secret> in
    | INTERNAL_SERVICE_CLIENTS for each Go service. Requests are refused
    | when the secret is missing, too short, or still the placeholder.
    |
    */
    'internal' => [
        'laravel_secret' => env('INTERNAL_LARAVEL_SERVICE_SECRET'),
        'services' => [
            'orchestrator' => env('ORCHESTRATOR_INTERNAL_URL', 'http://payment-orchestrator:8081'),
            'webhook' => env('WEBHOOK_INTERNAL_URL', 'http://webhook-engine:8082'),
            'risk' => env('RISK_INTERNAL_URL', 'http://risk-engine:8083'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Seeded operator passwords
    |--------------------------------------------------------------------------
    |
    | Production seeding requires explicit passwords. Local and testing
    | environments fall back to the documented demo password.
    |
    */
    'super_admin_password' => env('PAYFLOW_SUPER_ADMIN_PASSWORD'),

    /*
    |--------------------------------------------------------------------------
    | Transactional outbox dispatcher
    |--------------------------------------------------------------------------
    |
    | The dispatcher claims committed outbox rows and hands them to the webhook
    | engine. HTTP calls happen only after the claim transaction commits.
    |
    */
    'outbox' => [
        'batch_size' => (int) env('OUTBOX_BATCH_SIZE', 50),
        'max_attempts' => (int) env('OUTBOX_MAX_ATTEMPTS', 8),
        'lease_seconds' => (int) env('OUTBOX_LEASE_SECONDS', 120),
        'base_backoff_seconds' => (int) env('OUTBOX_BASE_BACKOFF_SECONDS', 5),
        'max_backoff_seconds' => (int) env('OUTBOX_MAX_BACKOFF_SECONDS', 300),
    ],

];
