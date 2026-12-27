-- 004_invite_grants: an admin's invitation can pre-grant "can invite" to the new person.
ALTER TABLE invites
    ADD COLUMN grant_can_invite TINYINT(1) NOT NULL DEFAULT 0 AFTER make_admin;
