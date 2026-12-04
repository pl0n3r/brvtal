-- #2494: synthetic drawer request receipts; no backfill or historical DDL changes.
CREATE TABLE IF NOT EXISTS ticket_pos_shift_requests (
  request_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  operation ENUM('open','close') NOT NULL,
  shift_id BIGINT UNSIGNED NOT NULL,
  UNIQUE KEY uq_pos_shift_request_action (shift_id,operation),
  CONSTRAINT fk_pos_shift_request_shift FOREIGN KEY (shift_id)
    REFERENCES ticket_pos_shifts(id) ON DELETE RESTRICT
) ENGINE=InnoDB;
