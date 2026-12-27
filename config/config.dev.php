<?php
/**
 * Development configuration used by docker-compose. Contains ONLY throwaway
 * local values; never reuse them anywhere real.
 */
return [
    'app_url'  => 'http://localhost:8088',
    'app_name' => 'RookeryList (dev)',
    'rp_id'    => 'localhost',
    // Fixed dev-only key (all zero bytes). NOT SECRET, NOT FOR PRODUCTION.
    'app_key'  => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
    'db' => [
        'dsn'      => 'mysql:host=db;dbname=rookery;charset=utf8mb4',
        'user'     => 'rookery',
        'password' => 'rookery-dev-only',
    ],
    'session_idle_ttl'     => 60 * 60 * 24 * 30,
    'session_absolute_ttl' => 60 * 60 * 24 * 90,
    'reauth_window'        => 60 * 15,
    // Max open sign-up invitations a non-admin member (with "can invite") may have at once.
    'member_invite_cap' => 3,

    // Where photos are stored. Must be outside the web root and persist across deploys.
    // Default: storage/uploads inside the app (the deploy script links it to shared/uploads).
    'upload_dir' => null,

    'trust_proxy' => false,
    'debug' => true,
];
