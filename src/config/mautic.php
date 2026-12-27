<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the connections below you wish to use as
    | your default connection for all work. Of course, you may use many
    | connections at once using the manager class.
    |
    */
    "default" => "main",

    // Use a shared atomic cache store when multiple hosts use the same token table.
    "token_lock_store" => "file",
    "observability" => [
        "enabled" => false,
        "connections" => [],
        "observe_fakes" => false,
    ],
    "http" => \CostaMateus\Mautic\Http\AdvancedHttp::DEFAULTS,
    "webhooks" => [
        'receivers' => [],
        'max_body_bytes' => 1048576,
        'max_events' => 100,
        'replay_ttl' => 86400,
    ],
    "sync" => [
        'models' => [],
        'queue_connection' => null,
        'queue' => null,
        'lock_store' => null,
        'lock_ttl' => 180,
        'job_timeout' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Auth Type
    |--------------------------------------------------------------------------
    | Version of the auth can be OAuth2 or BasicAuth. OAuth2 is the default value.
    |
    */
    "version" => env( "MAUTIC_AUTH_VERSION", "OAuth2" ),

    /*
    |--------------------------------------------------------------------------
    | Mautic App Connections Setting
    |--------------------------------------------------------------------------
    |
    | Here are each of the connections setup for your application. Example
    | configuration has been included, but you may add as many connections as
    | you would like.
    |
    */
    "connections" => [
        "main" => [
            "version" => "OAuth2",
            "baseUrl" => env( "MAUTIC_BASE_URL" ),
            "clientKey" => env( "MAUTIC_PUBLIC_KEY" ),
            "clientSecret" => env( "MAUTIC_SECRET_KEY" ),
            "callback" => env( "MAUTIC_CALLBACK" ),
        ],
        "service" => [
            "version" => "OAuth2",
            "grant_type" => "client_credentials",
            "allow_insecure_http" => false,
            "baseUrl" => env( "MAUTIC_SERVICE_BASE_URL" ),
            "clientKey" => env( "MAUTIC_SERVICE_PUBLIC_KEY" ),
            "clientSecret" => env( "MAUTIC_SERVICE_SECRET_KEY" ),
        ],
        "basic" => [
            "version" => "BasicAuth",
            "baseUrl" => env( "MAUTIC_BASE_URL" ),
            "username" => env( "MAUTIC_USERNAME" ),
            "password" => env( "MAUTIC_PASSWORD" ),
        ],
    ],

];
