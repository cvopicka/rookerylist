-- 003_lists: lists, items (with steps), and the list<->item link table.
--
-- Design notes
--  * An item can appear in several lists ("linked items", e.g. bread on 3 lists):
--    list_items is the many-to-many link. Removing an item from one list deletes
--    only that link. An item with no links left is deleted by the application.
--  * Completion lives on the item, so checking it off anywhere completes it everywhere.
--  * Steps (sub-items) are items with parent_id set. They are never linked to lists
--    directly and are deleted with their parent (ON DELETE CASCADE).
--  * source_item_id remembers which Staples item a copy came from (v0.2.2).
--  * version increments on every change, for future offline sync conflict checks.

CREATE TABLE lists (
    id               BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    owner_id         BIGINT UNSIGNED   NOT NULL,
    name             VARCHAR(100)      NOT NULL,
    kind             ENUM('normal','staples') NOT NULL DEFAULT 'normal',
    sort_mode        ENUM('newest','manual','alpha','due','important') NOT NULL DEFAULT 'newest',
    -- Delete completed items after N days. NULL = never (the default).
    auto_clear_days  SMALLINT UNSIGNED NULL,
    position         INT               NOT NULL DEFAULT 0,
    created_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY ix_lists_owner (owner_id, position),
    CONSTRAINT fk_lists_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE items (
    id               BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    parent_id        BIGINT UNSIGNED   NULL,
    title            VARCHAR(500)      NOT NULL,
    notes            TEXT              NULL,
    due_date         DATE              NULL,
    important        TINYINT(1)        NOT NULL DEFAULT 0,
    -- Ordering of steps within their parent (top-level ordering lives in list_items)
    position         INT               NOT NULL DEFAULT 0,
    completed_at     DATETIME          NULL,
    completed_by     BIGINT UNSIGNED   NULL,
    created_by       BIGINT UNSIGNED   NULL,
    source_item_id   BIGINT UNSIGNED   NULL,
    version          INT UNSIGNED      NOT NULL DEFAULT 1,
    created_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY ix_items_parent (parent_id, position),
    KEY ix_items_completed (completed_at),
    KEY ix_items_source (source_item_id),
    CONSTRAINT fk_items_parent    FOREIGN KEY (parent_id)      REFERENCES items (id) ON DELETE CASCADE,
    CONSTRAINT fk_items_completer FOREIGN KEY (completed_by)   REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_items_creator   FOREIGN KEY (created_by)     REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_items_source    FOREIGN KEY (source_item_id) REFERENCES items (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE list_items (
    list_id    BIGINT UNSIGNED NOT NULL,
    item_id    BIGINT UNSIGNED NOT NULL,
    -- Manual ordering within this list (gapped integers, smaller = higher up)
    position   BIGINT          NOT NULL DEFAULT 0,
    added_at   DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    added_by   BIGINT UNSIGNED NULL,
    PRIMARY KEY (list_id, item_id),
    KEY ix_list_items_item (item_id),
    KEY ix_list_items_order (list_id, position),
    CONSTRAINT fk_list_items_list  FOREIGN KEY (list_id)  REFERENCES lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_list_items_item  FOREIGN KEY (item_id)  REFERENCES items (id) ON DELETE CASCADE,
    CONSTRAINT fk_list_items_adder FOREIGN KEY (added_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
