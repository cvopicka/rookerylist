-- 009_device_links: "Add a device" links (a signed-in user adds a passkey on another
-- device by scanning a QR code). Short-lived, single use, target_user_id = the user.
ALTER TABLE invites
    MODIFY COLUMN purpose ENUM('signup','recovery','device') NOT NULL DEFAULT 'signup';
