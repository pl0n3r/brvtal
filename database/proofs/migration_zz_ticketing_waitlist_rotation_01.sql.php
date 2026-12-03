<?php
declare(strict_types=1);

return [
    'table:ticket_waitlist_return_priorities',
    'column:ticket_waitlist_return_priorities.entry_id',
    'column-type:ticket_waitlist_return_priorities.priority_at_utc=datetime(6)',
    'unique-index:ticket_waitlist_return_priorities.PRIMARY=entry_id',
    'fk-reference:ticket_waitlist_return_priorities.fk_waitlist_return_entry=entry_id:ticket_waitlist_entries.id',
    'table:ticket_waitlist_offer_attempts',
    'column:ticket_waitlist_offer_attempts.id',
    'column:ticket_waitlist_offer_attempts.entry_id',
    'column:ticket_waitlist_offer_attempts.attempt_no',
    'column-type:ticket_waitlist_offer_attempts.offered_at_utc=datetime(6)',
    'column-type:ticket_waitlist_offer_attempts.expires_at_utc=datetime(6)',
    "column-type:ticket_waitlist_offer_attempts.status=enum('offered','expired','redeemed','unsubscribed')",
    'column-not-null-default:ticket_waitlist_offer_attempts.status=offered',
    'column-type:ticket_waitlist_offer_attempts.resolved_at_utc=datetime(6)',
    'column-nullable:ticket_waitlist_offer_attempts.resolved_at_utc',
    "column-type:ticket_waitlist_offer_attempts.delivery_status=" .
        "enum('pending','accepted','failed','unknown','suppressed')",
    'column-not-null-default:ticket_waitlist_offer_attempts.delivery_status=pending',
    'column-type:ticket_waitlist_offer_attempts.delivery_recorded_at_utc=datetime(6)',
    'column-nullable:ticket_waitlist_offer_attempts.delivery_recorded_at_utc',
    'unique-index:ticket_waitlist_offer_attempts.PRIMARY=id',
    'unique-index:ticket_waitlist_offer_attempts.uq_waitlist_attempt_sequence=entry_id,attempt_no',
    'fk-reference:ticket_waitlist_offer_attempts.fk_waitlist_attempt_entry=entry_id:ticket_waitlist_entries.id',
    'check-constraint:ticket_waitlist_offer_attempts.ck_waitlist_attempt_number',
    'check-constraint:ticket_waitlist_offer_attempts.ck_waitlist_attempt_window',
    'check-constraint:ticket_waitlist_offer_attempts.ck_waitlist_attempt_resolution',
    'check-constraint:ticket_waitlist_offer_attempts.ck_waitlist_attempt_delivery',
];
