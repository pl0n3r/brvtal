-- Inert, additive schema for the OWNER's return-to-tail policy (#2287).
-- Absence of a priority row means original FIFO: COALESCE(priority_at_utc, created_at_utc), id.
-- The future writer must serialize on the Event mutex, scope to event/type,
-- and choose a priority strictly greater than all existing effective waiting
-- priorities in that queue (also at least current UTC time). No historical backfill.
CREATE TABLE IF NOT EXISTS ticket_waitlist_return_priorities (
  entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  priority_at_utc DATETIME(6) NOT NULL,
  CONSTRAINT fk_waitlist_return_entry FOREIGN KEY (entry_id)
    REFERENCES ticket_waitlist_entries(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- One immutable attempt identity per entry/sequence. Sequence allocation and
-- lifecycle transitions belong to the later mutex-protected service, not this DDL.
-- Provider acceptance is not delivery confirmation. No codes, tokens or payloads.
CREATE TABLE IF NOT EXISTS ticket_waitlist_offer_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  entry_id BIGINT UNSIGNED NOT NULL,
  attempt_no INT UNSIGNED NOT NULL,
  offered_at_utc DATETIME(6) NOT NULL,
  expires_at_utc DATETIME(6) NOT NULL,
  status ENUM('offered','expired','redeemed','unsubscribed') NOT NULL DEFAULT 'offered',
  resolved_at_utc DATETIME(6) NULL DEFAULT NULL,
  delivery_status ENUM('pending','accepted','failed','unknown','suppressed') NOT NULL DEFAULT 'pending',
  delivery_recorded_at_utc DATETIME(6) NULL DEFAULT NULL,
  UNIQUE KEY uq_waitlist_attempt_sequence (entry_id,attempt_no),
  CONSTRAINT fk_waitlist_attempt_entry FOREIGN KEY (entry_id)
    REFERENCES ticket_waitlist_entries(id) ON DELETE RESTRICT,
  CONSTRAINT ck_waitlist_attempt_number CHECK (attempt_no > 0),
  CONSTRAINT ck_waitlist_attempt_window CHECK (expires_at_utc > offered_at_utc),
  CONSTRAINT ck_waitlist_attempt_resolution CHECK (
    (status='offered' AND resolved_at_utc IS NULL)
    OR (status<>'offered' AND resolved_at_utc IS NOT NULL AND resolved_at_utc >= offered_at_utc
      AND (status<>'expired' OR resolved_at_utc >= expires_at_utc)
      AND (status<>'redeemed' OR resolved_at_utc < expires_at_utc))
  ),
  CONSTRAINT ck_waitlist_attempt_delivery CHECK (
    (delivery_status='pending' AND delivery_recorded_at_utc IS NULL)
    OR (delivery_status<>'pending' AND delivery_recorded_at_utc IS NOT NULL
      AND delivery_recorded_at_utc >= offered_at_utc)
  )
) ENGINE=InnoDB;
