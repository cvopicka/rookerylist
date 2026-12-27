-- 007_photos: photos attached to (top-level) items.
-- Files live outside the web root under storage/uploads/ (path below is relative to it)
-- and are only served through an access-checked endpoint.
CREATE TABLE item_photos (
    id          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    item_id     BIGINT UNSIGNED  NOT NULL,
    path        VARCHAR(100)     NOT NULL,
    bytes       INT UNSIGNED     NOT NULL,
    width       SMALLINT UNSIGNED NOT NULL,
    height      SMALLINT UNSIGNED NOT NULL,
    position    INT              NOT NULL DEFAULT 0,
    created_by  BIGINT UNSIGNED  NULL,
    created_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_item_photos_path (path),
    KEY ix_item_photos_item (item_id, position),
    CONSTRAINT fk_item_photos_item    FOREIGN KEY (item_id)    REFERENCES items (id) ON DELETE CASCADE,
    CONSTRAINT fk_item_photos_creator FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
