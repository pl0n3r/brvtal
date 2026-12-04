<?php
declare(strict_types=1);

return [
    'table:ticket_payment_request_capabilities',
    'column-type:ticket_payment_request_capabilities.token_hash=char(64)',
    'column:ticket_payment_request_capabilities.order_id',
    "column-type:ticket_payment_request_capabilities.purpose=enum('pay_order')",
    'column-not-null-default:ticket_payment_request_capabilities.purpose=pay_order',
    'column-type:ticket_payment_request_capabilities.expires_at_utc=datetime(6)',
    'column-type:ticket_payment_request_capabilities.revoked_at_utc=datetime(6)',
    'column-nullable:ticket_payment_request_capabilities.revoked_at_utc',
    'column:ticket_payment_request_capabilities.actor_admin_id',
    'column-type:ticket_payment_request_capabilities.created_at_utc=datetime(6)',
    'unique-index:ticket_payment_request_capabilities.PRIMARY=token_hash',
    'unique-index:ticket_payment_request_capabilities.uq_payment_request_order_purpose=order_id,purpose',
    'fk-reference:ticket_payment_request_capabilities.fk_payment_request_order=order_id:ticket_orders.id',
    'check-constraint:ticket_payment_request_capabilities.ck_payment_request_window',
    'check-constraint:ticket_payment_request_capabilities.ck_payment_request_revocation',
    'check-constraint:ticket_payment_request_capabilities.ck_payment_request_actor',
];
