-- Additive event-scoped consent history. No legacy backfill or activation.
CREATE TABLE IF NOT EXISTS ticket_recovery_consent_grants (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    buyer_id BIGINT UNSIGNED NOT NULL,
    event_id INT UNSIGNED NOT NULL,
    policy_version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    origin ENUM('checkout','account') NOT NULL,
    consented_at_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NOT NULL,
    revoked_at_utc DATETIME(6) NULL DEFAULT NULL,
    active_slot TINYINT UNSIGNED NULL DEFAULT 1,
    UNIQUE KEY uq_recovery_grant_current (buyer_id,event_id,active_slot),
    KEY idx_recovery_grant_event (event_id),
    CONSTRAINT fk_recovery_grant_buyer FOREIGN KEY (buyer_id) REFERENCES ticket_buyers(id) ON DELETE RESTRICT,
    CONSTRAINT fk_recovery_grant_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE RESTRICT,
    -- Slot may be retired on expiry without inventing a withdrawal timestamp.
    CONSTRAINT ck_recovery_grant_slot CHECK (
        active_slot IS NULL OR (active_slot = 1 AND revoked_at_utc IS NULL)
    ),
    CONSTRAINT ck_recovery_grant_time CHECK (
        expires_at_utc > consented_at_utc
        AND (revoked_at_utc IS NULL OR revoked_at_utc >= consented_at_utc)
    ),
    CONSTRAINT ck_recovery_grant_policy CHECK (policy_version <> '')
) ENGINE=InnoDB;
