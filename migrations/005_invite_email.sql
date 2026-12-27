-- 005_invite_email: an invitation can be locked to one email address.
-- NULL = the invited person types any address they like.
ALTER TABLE invites
    ADD COLUMN email VARCHAR(254) NULL AFTER note;
