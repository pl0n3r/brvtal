<?php
declare(strict_types=1);

return [
    'table:ticket_pos_shift_requests',
    'column-type:ticket_pos_shift_requests.request_key_hash=char(64)',
    "column-type:ticket_pos_shift_requests.operation=enum('open','close')",
    'column:ticket_pos_shift_requests.shift_id',
    'unique-index:ticket_pos_shift_requests.PRIMARY=request_key_hash',
    'unique-index:ticket_pos_shift_requests.uq_pos_shift_request_action=shift_id,operation',
    'fk-reference:ticket_pos_shift_requests.fk_pos_shift_request_shift=shift_id:ticket_pos_shifts.id',
];
