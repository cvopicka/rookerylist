<?php
/**
 * RookeryList configuration TEMPLATE.
 *
 * Copy to config/config.local.php (gitignored) and fill in real values.
 * Never commit real credentials. Generate app_key with:  php bin/rookery key:generate
 */
return [
    // Public URL of the app, no trailing slash. Must be HTTPS in production.
    'app_url' => 'https://lists.example.com',

    // Display name shown on passkey prompts and the title bar.
    'app_name' => 'RookeryList',

    // WebAuthn Relying Party ID: the bare hostname of app_url (no scheme/port).
    'rp_id' => 'lists.example.com',

    // 32 random bytes, base64. Encrypts TOTP secrets and keys HMACs.
    // Losing it disables everyone's authenticator-app codes (passkeys keep working).
    'app_key' => 'CHANGE_ME_run_php_bin_rookery_key_generate',

    // Runtime database user: data only (SELECT, INSERT, UPDATE, DELETE on this database).
    'db' => [
        'dsn'      => 'mysql:host=localhost;dbname=rookery;charset=utf8mb4',
        'user'     => 'rookery_app',
        'password' => 'CHANGE_ME',
    ],

    // Optional: separate schema-change user, used ONLY by `bin/rookery migrate` (deploys).
    // Grants: SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES on this database.
    // Omit to run migrations with the runtime user (then that user needs the schema grants too).
    'db_migrate' => [
        'user'     => 'rookery_migrate',
        'password' => 'CHANGE_ME',
    ],

    // Session lifetimes (seconds).
    'session_idle_ttl'     => 60 * 60 * 24 * 30,  // logged out after 30 days unused
    'session_absolute_ttl' => 60 * 60 * 24 * 90,  // must sign in again after 90 days
    'reauth_window'        => 60 * 15,            // sensitive changes need sign-in within 15 min

    // Set true only if the app sits behind a reverse proxy you control.
    // Max open sign-up invitations a non-admin member (with "can invite") may have at once.
    'member_invite_cap' => 3,

    // Where photos are stored. Must be outside the web root and persist across deploys.
    // Default: storage/uploads inside the app (the deploy script links it to shared/uploads).
    'upload_dir' => null,

    'trust_proxy' => false,

    // Hosts whose website folder can't point at public/: the folder `php bin/rookery setup` copies the
    // public files into (refreshed by `upgrade` and `publish`). null = the website folder IS public/.
    'web_folder' => null,

    // Where `php bin/rookery backup` writes nightly database backups (default: storage/backups).
    'backup_dir' => null,

    'debug' => false,
];
