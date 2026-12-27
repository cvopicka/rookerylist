-- 006_trash: soft delete with a 7-day restore window.
--  * list_items.deleted_at: the item was removed from THIS list (in that list's trash).
--    Other lists the item is linked to are unaffected.
--  * lists.deleted_at: the whole list is in trash (restorable by its owner).
-- A purge job hard-deletes anything trashed more than 7 days ago.

ALTER TABLE list_items
    ADD COLUMN deleted_at DATETIME        NULL,
    ADD COLUMN deleted_by BIGINT UNSIGNED NULL,
    ADD KEY ix_list_items_deleted (deleted_at),
    ADD CONSTRAINT fk_list_items_deleter FOREIGN KEY (deleted_by) REFERENCES users (id) ON DELETE SET NULL;

ALTER TABLE lists
    ADD COLUMN deleted_at DATETIME NULL,
    ADD KEY ix_lists_deleted (deleted_at);
