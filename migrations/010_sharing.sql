-- 010_sharing: lists shared between people (v0.3).
--
-- Design notes
--  * list_members holds EVERYONE on a list, the owner included, plus each person's own
--    settings: where the list sits in their overview, their sort order, whether it shows in
--    their Everything view, and whether they have hidden it. lists.owner_id stays the owner.
--  * The old per-list columns lists.position, sort_mode and show_in_all are copied into the
--    owner's member row and kept (unused from v0.3 on) so the previous release still works.
--  * list_shares are single-use join links (only the token's SHA-256 is stored), valid 7 days,
--    made by the owner. Opening one while signed in adds you to the list.
--  * lists.rev goes up on every change to a list or its items: phones poll it cheaply and
--    reload a list only when someone else changed it.
--  * notices are short messages for one person, e.g. a list was handed to them.

CREATE TABLE list_members (
    list_id      BIGINT UNSIGNED NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    position     INT             NOT NULL DEFAULT 0,
    sort_mode    ENUM('newest','manual','alpha','due','important') NOT NULL DEFAULT 'newest',
    show_in_all  TINYINT(1)      NOT NULL DEFAULT 1,
    hidden_at    DATETIME        NULL,
    joined_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (list_id, user_id),
    KEY ix_list_members_user (user_id, position),
    CONSTRAINT fk_list_members_list FOREIGN KEY (list_id) REFERENCES lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_list_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO list_members (list_id, user_id, position, sort_mode, show_in_all, joined_at)
    SELECT id, owner_id, position, sort_mode, show_in_all, created_at FROM lists;

CREATE TABLE list_shares (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    list_id      BIGINT UNSIGNED NOT NULL,
    token_hash   BINARY(32)      NOT NULL,
    created_by   BIGINT UNSIGNED NOT NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at   DATETIME        NOT NULL,
    used_at      DATETIME        NULL,
    used_by      BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY ux_list_shares_token (token_hash),
    KEY ix_list_shares_list (list_id),
    CONSTRAINT fk_list_shares_list    FOREIGN KEY (list_id)    REFERENCES lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_list_shares_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_list_shares_user    FOREIGN KEY (used_by)    REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE lists
    ADD COLUMN rev INT UNSIGNED NOT NULL DEFAULT 1;

CREATE TABLE notices (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      BIGINT UNSIGNED NOT NULL,
    message      VARCHAR(500)    NOT NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at      DATETIME        NULL,
    PRIMARY KEY (id),
    KEY ix_notices_user (user_id, read_at),
    CONSTRAINT fk_notices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
