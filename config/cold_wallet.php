<?php

return [

    'registration_enabled' => env(
        'COLD_WALLET_REGISTRATION_ENABLED',
        env('APP_ENV', 'production') === 'local'
    ),

    /*
    |--------------------------------------------------------------------------
    | Node.js executable
    |--------------------------------------------------------------------------
    */

    'node_binary' => env(
        'COLD_WALLET_NODE_BINARY',
        PHP_OS_FAMILY === 'Windows' ? 'node.exe' : 'node'
    ),

    /*
    |--------------------------------------------------------------------------
    | Ownership verification
    |--------------------------------------------------------------------------
    */

    'verification_timeout' => 10,

    'challenge_ttl' => 300,

    /*
    |--------------------------------------------------------------------------
    | Supported networks
    |--------------------------------------------------------------------------
    */

    'networks' => [
        'ethereum',
        'tron',
    ],

];
