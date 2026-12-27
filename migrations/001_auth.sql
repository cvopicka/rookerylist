-- 001_auth: users, passkeys, sessions, invites, recovery codes, rate limits, audit log.
-- Conventions: all DATETIME columns are UTC (connection time_zone is forced to +00:00).
-- NOTE: the migrator splits on semicolons, so never put a semicolon inside a comment or string.

CREATE TABLE users (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email                 VARCHAR(254)    NOT NULL,
    display_name          VARCHAR(100)    NOT NULL,
    -- Random opaque handle given to authenticators instead of our numeric id
    webauthn_handle       BINARY(32)      NOT NULL,
    -- Optional fallback sign-in: only usable together with TOTP
    password_hash         VARCHAR(255)    NULL,
    -- TOTP secret encrypted with app_key (libsodium secretbox: nonce || ciphertext)
    totp_secret_enc       VARBINARY(255)  NULL,
    totp_enabled_at       DATETIME        NULL,
    -- Last accepted TOTP time-step, prevents code replay
    totp_last_step        BIGINT          NULL,
    is_admin              TINYINT(1)      NOT NULL DEFAULT 0,
    disabled_at           DATETIME        NULL,
    created_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    UNIQUE KEY uq_users_webauthn_handle (webauthn_handle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE webauthn_credentials (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         BIGINT UNSIGNED NOT NULL,
    credential_id   VARBINARY(1023) NOT NULL,
    public_key_pem  TEXT            NOT NULL,
    sign_count      INT UNSIGNED    NOT NULL DEFAULT 0,
    aaguid          BINARY(16)      NULL,
    is_backed_up    TINYINT(1)      NOT NULL DEFAULT 0,
    name            VARCHAR(100)    NOT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at    DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_webauthn_credential_id (credential_id),
    KEY ix_webauthn_user (user_id),
    CONSTRAINT fk_webauthn_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE sessions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- SHA-256 of the cookie token. The raw token is never stored.
    token_hash      BINARY(32)      NOT NULL,
    -- NULL = anonymous (pre-login) session
    user_id         BIGINT UNSIGNED NULL,
    csrf_token      CHAR(43)        NOT NULL,
    -- Transient ceremony state (WebAuthn challenge, pending 2FA, TOTP setup)
    data            JSON            NULL,
    auth_at         DATETIME        NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME        NOT NULL,
    ip              VARCHAR(45)     NULL,
    user_agent      VARCHAR(255)    NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sessions_token (token_hash),
    KEY ix_sessions_user (user_id),
    KEY ix_sessions_expires (expires_at),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- One-time links: sign-up invitations and account-recovery links.
CREATE TABLE invites (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash      BINARY(32)      NOT NULL,
    purpose         ENUM('signup','recovery') NOT NULL DEFAULT 'signup',
    -- recovery: the account being recovered
    target_user_id  BIGINT UNSIGNED NULL,
    note            VARCHAR(100)    NULL,
    make_admin      TINYINT(1)      NOT NULL DEFAULT 0,
    created_by      BIGINT UNSIGNED NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME        NOT NULL,
    used_at         DATETIME        NULL,
    used_by         BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_invites_token (token_hash),
    CONSTRAINT fk_invites_target  FOREIGN KEY (target_user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_invites_creator FOREIGN KEY (created_by)     REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_invites_used_by FOREIGN KEY (used_by)        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE recovery_codes (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NOT NULL,
    -- HMAC-SHA256(app_key-derived key, code): a DB leak alone cannot brute-force codes
    code_hmac   BINARY(32)      NOT NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    used_at     DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_recovery_code (user_id, code_hmac),
    CONSTRAINT fk_recovery_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Fixed-window rate limiting. key_hash = SHA-256 of the limited key (IP, email, ...).
CREATE TABLE rate_limits (
    bucket       VARCHAR(40)  NOT NULL,
    key_hash     BINARY(32)   NOT NULL,
    hits         INT UNSIGNED NOT NULL DEFAULT 0,
    window_start DATETIME     NOT NULL,
    PRIMARY KEY (bucket, key_hash),
    KEY ix_rate_limits_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE audit_log (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id     BIGINT UNSIGNED NULL,
    event       VARCHAR(50)     NOT NULL,
    ip          VARCHAR(45)     NULL,
    user_agent  VARCHAR(255)    NULL,
    detail      JSON            NULL,
    created_at  DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    KEY ix_audit_user_time (user_id, created_at),
    KEY ix_audit_time (created_at),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
