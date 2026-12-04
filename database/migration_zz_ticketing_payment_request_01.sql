-- #2500: inert additive capability storage; no bearer or historical backfill.
CREATE TABLE IF NOT EXISTS ticket_payment_request_capabilities (
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  order_id BIGINT UNSIGNED NOT NULL,
  purpose ENUM('pay_order') NOT NULL DEFAULT 'pay_order',
  expires_at_utc DATETIME(6) NOT NULL,
  revoked_at_utc DATETIME(6) NULL DEFAULT NULL,
  actor_admin_id BIGINT UNSIGNED NOT NULL,
  created_at_utc DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  UNIQUE KEY uq_payment_request_order_purpose (order_id,purpose),
  CONSTRAINT fk_payment_request_order FOREIGN KEY (order_id)
    REFERENCES ticket_orders(id) ON DELETE RESTRICT,
  CONSTRAINT ck_payment_request_window CHECK (expires_at_utc > created_at_utc),
  CONSTRAINT ck_payment_request_revocation CHECK (revoked_at_utc IS NULL OR revoked_at_utc >= created_at_utc),
  CONSTRAINT ck_payment_request_actor CHECK (actor_admin_id > 0)
) ENGINE=InnoDB;
