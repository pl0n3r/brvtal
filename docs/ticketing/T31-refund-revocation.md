# T31 — Refund and QR revocation (#2020)

This test-only slice exercises the existing Wompi-panel policy (#1980) in the
isolated runner supplied by #2355. No application API is mocked. The order,
payment journal, issuance and QR originate from the real checkout, signed
synthetic callback and worker; the only external transports are a local TLS
provider and captured mail. The runner uses a disposable MariaDB database,
network-none container and separate flag-off PHP processes.

| Acceptance | Executable evidence |
| --- | --- |
| AC-01 | Real two-entry checkout, buyer/foreign account, finance and owner, CSRF, incident, request/approval/confirmation, flag negatives and replay. |
| AC-02 | Exact partial COP adjustment, released sold capacity, rollback on corrupted published template, retained second entry, one captured refund mail, account and real scanner/UI denial. |
| AC-03 | Mandatory `real-stack` job must emit `T31_REFUND_STACK_PASS` and exact-head `validate` must succeed. A wiring baseline or skipped job is not acceptance. |

The cancelled event policy takes precedence at the scanner, so the real denial
is `event_closed`; the same credential's durable revocation and account denial
are verified separately. No removal of the incident to manufacture a different
scanner outcome. No real funds, production flags, customer data or provider
requests are authorized or exercised. This is not legal approval or proof of
all T31 scenarios.

Reproduce via the canonical CI real-stack job, or on an authorized Docker host:
`BRVTAL_T31_FIXTURE_LOCAL=1 bash tests/e2e/run-ticketing-real-stack.sh`.
Record the actual run/SHA and receipt in the PR. Rollback: squash-revert this
test/document-only change; the runner and runtime behavior remain unchanged.
