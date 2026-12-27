-- 002_invite_permissions: who may invite new people, and who invited whom.
-- Admins can always invite. Members need can_invite = 1 (granted by an admin).

ALTER TABLE users
    ADD COLUMN can_invite TINYINT(1)      NOT NULL DEFAULT 0 AFTER is_admin,
    ADD COLUMN invited_by BIGINT UNSIGNED NULL AFTER can_invite,
    ADD CONSTRAINT fk_users_invited_by FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE SET NULL;

-- Supports counting a member's open invites for the per-member cap.
CREATE INDEX ix_invites_creator_open ON invites (created_by, used_at, expires_at);
