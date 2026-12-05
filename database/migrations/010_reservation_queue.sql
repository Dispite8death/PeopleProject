-- Preserve invitations and terminal answers; add an explicit opt-in FIFO reserve.
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS reserved_at DATETIME(6) NULL;
ALTER TABLE invitations
    DROP CONSTRAINT IF EXISTS CONSTRAINT_1,
    DROP CONSTRAINT IF EXISTS invitations_response,
    ADD CONSTRAINT invitations_response CHECK (response IN ('pending','accepted','declined','withdrawn','reserved'));
ALTER TABLE invitations ADD INDEX IF NOT EXISTS invitations_reserve_fifo (request_id, response, reserved_at, id);
