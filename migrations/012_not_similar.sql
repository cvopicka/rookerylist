-- 012_not_similar: pairs of item titles that people said are NOT the same thing, per list
-- ("Find similar items" stops suggesting them). Stored by title, so it counts for everyone on the
-- list and a renamed item can be suggested again. pair_key = SHA-256 of both folded titles in
-- order. The titles are kept so the pair can be shown and undone. New table only: the previous
-- release ignores it.
CREATE TABLE list_not_similar (
    list_id      BIGINT UNSIGNED NOT NULL,
    pair_key     BINARY(32)      NOT NULL,
    title_a      VARCHAR(500)    NOT NULL,
    title_b      VARCHAR(500)    NOT NULL,
    created_by   BIGINT UNSIGNED NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (list_id, pair_key),
    CONSTRAINT fk_not_similar_list FOREIGN KEY (list_id)    REFERENCES lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_not_similar_user FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
