-- 013_askers: everyone who asked for a still-open item on a list, besides whoever added it first
-- (list_items.added_by stays that first person, so the previous release keeps working).
-- Shown as "added by Ana + Ben". Cleared when the item is checked off. Per list: the same item
-- on two lists can have different people asking for it at each store.
-- users.show_added_by: the person's own choice to see these names (all their devices).
CREATE TABLE list_item_askers (
    list_id      BIGINT UNSIGNED NOT NULL,
    item_id      BIGINT UNSIGNED NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    asked_at     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (list_id, item_id, user_id),
    KEY ix_askers_item (item_id),
    KEY ix_askers_user (user_id),
    CONSTRAINT fk_askers_list_item FOREIGN KEY (list_id, item_id) REFERENCES list_items (list_id, item_id) ON DELETE CASCADE,
    CONSTRAINT fk_askers_user      FOREIGN KEY (user_id)          REFERENCES users (id)                      ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE users
    ADD COLUMN show_added_by TINYINT(1) NOT NULL DEFAULT 1
