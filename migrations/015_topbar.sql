-- 015_topbar: each person's own top bar color and name (all their devices, nobody else sees it).
-- topbar_color is a key from a fixed list (NULL = the original navy), topbar_name NULL = just "RookeryList".
-- Quality of life only: handy when someone uses more than one RookeryList.
ALTER TABLE users
    ADD COLUMN topbar_color VARCHAR(16) NULL DEFAULT NULL,
    ADD COLUMN topbar_name  VARCHAR(30) NULL DEFAULT NULL
