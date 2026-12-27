-- 011_private_lists: a list can be marked private (never shared), e.g. gifts or medical.
-- While set, the list cannot be shared or merged into another list. Only an unshared
-- list can be made private. The previous release ignores the column, so this is safe.
ALTER TABLE lists
    ADD COLUMN is_private TINYINT(1) NOT NULL DEFAULT 0
