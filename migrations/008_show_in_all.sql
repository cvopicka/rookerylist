-- 008_show_in_all: whether a list's open items appear in the combined "Everything" view.
-- Staples lists never appear there (their items are never "to do").
ALTER TABLE lists
    ADD COLUMN show_in_all TINYINT(1) NOT NULL DEFAULT 1 AFTER auto_clear_days;
