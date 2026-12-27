-- 014_recovery_alerts: an administrator's recovery link must never be used without the account's
-- owner finding out. When one is used, the passkey it added is recorded here, with who made the link.
-- Each OTHER way the person signs in (another passkey, or password + code) then asks once:
-- "Was that you?" Yes = a row in recovery_alert_seen for that sign-in method. No = the passkey is
-- removed (which removes the alert too). The passkey made by the link cannot answer for the others.
-- made_by NULL with made_on_server = 1: the link came from the server's own terminal (bin/rookery).
CREATE TABLE recovery_alerts (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         BIGINT UNSIGNED NOT NULL,
    credential_id   BIGINT UNSIGNED NOT NULL,
    made_by         BIGINT UNSIGNED NULL,
    made_by_name    VARCHAR(100)    NULL,
    made_on_server  TINYINT(1)      NOT NULL DEFAULT 0,
    made_at         DATETIME        NOT NULL,
    used_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY ix_recovery_alerts_user (user_id),
    CONSTRAINT fk_recovery_alerts_user  FOREIGN KEY (user_id)       REFERENCES users (id)                ON DELETE CASCADE,
    CONSTRAINT fk_recovery_alerts_cred  FOREIGN KEY (credential_id) REFERENCES webauthn_credentials (id) ON DELETE CASCADE,
    CONSTRAINT fk_recovery_alerts_maker FOREIGN KEY (made_by)       REFERENCES users (id)                ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- seen_with: the sign-in method that answered, e.g. passkey:12 or password
CREATE TABLE recovery_alert_seen (
    alert_id        BIGINT UNSIGNED NOT NULL,
    seen_with       VARCHAR(40)     NOT NULL,
    seen_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (alert_id, seen_with),
    CONSTRAINT fk_recovery_seen_alert FOREIGN KEY (alert_id) REFERENCES recovery_alerts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
