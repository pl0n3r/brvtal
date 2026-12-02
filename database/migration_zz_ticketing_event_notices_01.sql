-- #2092: dormant event-notice ledger; no dispatch, production DDL or policy activation.
-- These additive keys bind existing parent identities without changing their rows.
ALTER TABLE ticket_refund_event_decisions
  ADD UNIQUE KEY IF NOT EXISTS uq_notice_decision (event_id,cause,declared_at_utc);
ALTER TABLE mail_template_registry
  ADD UNIQUE KEY IF NOT EXISTS uq_notice_template_registry (id,scope,template_key);
ALTER TABLE mail_template_versions
  ADD UNIQUE KEY IF NOT EXISTS uq_notice_published_version (id,template_id,first_published_at);
ALTER TABLE ticket_orders
  ADD UNIQUE KEY IF NOT EXISTS uq_notice_order_buyer (id,event_id,buyer_id);

CREATE TABLE IF NOT EXISTS ticket_event_notices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id INT UNSIGNED NOT NULL,
  cause ENUM('cancelled','postponed') NOT NULL,
  decision_declared_at_utc DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_notice_incident (event_id,cause),
  UNIQUE KEY uq_notice_identity (id,event_id,cause),
  CONSTRAINT fk_notice_decision FOREIGN KEY (event_id,cause,decision_declared_at_utc)
    REFERENCES ticket_refund_event_decisions(event_id,cause,declared_at_utc) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- A revision is a preview, not authorization. #2093 must recheck the current
-- incident, actor, policy, published pointer and audience under its locks before
-- confirming. A new revision is a separate snapshot, never a replay of the old.
-- HMAC-SHA256 raw 32-byte audience fingerprint: future trusted service uses a
-- versioned secret and domain brvtal:event-notice-audience:v1 over canonical
-- event/cause/revision, policy, eligible IDs and recipient fingerprints.
CREATE TABLE IF NOT EXISTS ticket_event_notice_revisions (
  notice_id BIGINT UNSIGNED NOT NULL,
  revision INT UNSIGNED NOT NULL,
  event_id INT UNSIGNED NOT NULL,
  cause ENUM('cancelled','postponed') NOT NULL,
  created_by_admin_id INT UNSIGNED NOT NULL,
  created_at_utc DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  template_scope VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ticketing',
  template_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  template_id BIGINT UNSIGNED NULL,
  template_version_id BIGINT UNSIGNED NULL,
  template_first_published_at_utc DATETIME(6) NULL,
  audience_hmac BINARY(32) NOT NULL,
  audience_hmac_version SMALLINT UNSIGNED NOT NULL,
  audience_count INT UNSIGNED NOT NULL,
  policy_version VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  confirmed TINYINT UNSIGNED NOT NULL DEFAULT 0,
  confirmed_by_admin_id INT UNSIGNED NULL,
  confirmed_at_utc DATETIME(6) NULL,
  cancelled_by_admin_id INT UNSIGNED NULL,
  cancelled_at_utc DATETIME(6) NULL,
  PRIMARY KEY (notice_id,revision),
  UNIQUE KEY uq_notice_revision_confirmed (notice_id,revision,event_id,confirmed),
  CONSTRAINT fk_notice_revision FOREIGN KEY (notice_id,event_id,cause)
    REFERENCES ticket_event_notices(id,event_id,cause) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_revision_creator FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_revision_confirmer FOREIGN KEY (confirmed_by_admin_id) REFERENCES admins(id) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_revision_canceller FOREIGN KEY (cancelled_by_admin_id) REFERENCES admins(id) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_revision_template FOREIGN KEY (template_id,template_scope,template_key)
    REFERENCES mail_template_registry(id,scope,template_key) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_revision_publication FOREIGN KEY (template_version_id,template_id,template_first_published_at_utc)
    REFERENCES mail_template_versions(id,template_id,first_published_at) ON DELETE RESTRICT,
  CONSTRAINT ck_notice_revision_positive CHECK (revision>0 AND audience_hmac_version>0),
  CONSTRAINT ck_notice_template_key CHECK (template_scope='ticketing' AND
    ((cause='cancelled' AND template_key='event_cancelled') OR
     (cause='postponed' AND template_key='event_postponed'))),
  CONSTRAINT ck_notice_template_snapshot CHECK (
    (template_id IS NULL AND template_version_id IS NULL AND template_first_published_at_utc IS NULL) OR
    (template_id IS NOT NULL AND template_version_id IS NOT NULL AND template_first_published_at_utc IS NOT NULL)),
  CONSTRAINT ck_notice_confirmation CHECK (
    (confirmed=0 AND confirmed_by_admin_id IS NULL AND confirmed_at_utc IS NULL) OR
    (confirmed=1 AND confirmed_by_admin_id IS NOT NULL AND confirmed_at_utc IS NOT NULL
      AND confirmed_at_utc>=created_at_utc AND template_id IS NOT NULL
      AND template_first_published_at_utc<=confirmed_at_utc AND policy_version IS NOT NULL AND LENGTH(policy_version)>0)),
  CONSTRAINT ck_notice_cancellation CHECK (
    (cancelled_by_admin_id IS NULL AND cancelled_at_utc IS NULL) OR
    (cancelled_by_admin_id IS NOT NULL AND cancelled_at_utc IS NOT NULL
      AND cancelled_at_utc>=COALESCE(confirmed_at_utc,created_at_utc)))
) ENGINE=InnoDB;

-- The real order witness establishes buyer/event membership, not eligibility
-- or an order-scoped send. Deduplicate buyers AND mailbox HMAC within a revision.
-- Recipient HMAC uses the revision's key version and domain
-- brvtal:event-notice-recipient:v1, scoped to event/notice/revision and mailbox.
-- No address, body, QR, provider delivery state or retention deadline here.
-- #2094 must validate the outbox relation and immutable snapshot in one transaction.
CREATE TABLE IF NOT EXISTS ticket_event_notice_recipients (
  notice_id BIGINT UNSIGNED NOT NULL,
  revision INT UNSIGNED NOT NULL,
  event_id INT UNSIGNED NOT NULL,
  confirmed TINYINT UNSIGNED NOT NULL DEFAULT 1,
  buyer_id BIGINT UNSIGNED NOT NULL,
  witness_order_id BIGINT UNSIGNED NOT NULL,
  recipient_hmac BINARY(32) NOT NULL,
  intent_state ENUM('pending','enqueued','suppressed','error') NOT NULL DEFAULT 'pending',
  outbox_id BIGINT UNSIGNED NULL,
  created_at_utc DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  PRIMARY KEY (notice_id,revision,buyer_id),
  UNIQUE KEY uq_notice_recipient_hmac (notice_id,revision,recipient_hmac),
  UNIQUE KEY uq_notice_outbox (outbox_id),
  KEY idx_notice_recipient_intent (notice_id,revision,intent_state,buyer_id),
  CONSTRAINT fk_notice_recipient_revision FOREIGN KEY (notice_id,revision,event_id,confirmed)
    REFERENCES ticket_event_notice_revisions(notice_id,revision,event_id,confirmed) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_recipient_order FOREIGN KEY (witness_order_id,event_id,buyer_id)
    REFERENCES ticket_orders(id,event_id,buyer_id) ON DELETE RESTRICT,
  CONSTRAINT fk_notice_recipient_outbox FOREIGN KEY (outbox_id) REFERENCES ticket_mail_outbox(id) ON DELETE RESTRICT,
  CONSTRAINT ck_notice_recipient_confirmed CHECK (confirmed=1),
  CONSTRAINT ck_notice_recipient_outbox CHECK (
    (intent_state='enqueued' AND outbox_id IS NOT NULL) OR (intent_state<>'enqueued' AND outbox_id IS NULL))
) ENGINE=InnoDB;
