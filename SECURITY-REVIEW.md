# Security review – Marin-chat

Date: 2026-12-26
Source reviewed: `marin-chat-0.12.0-source.zip`

## Automated checks run

The following checks completed successfully against the uploaded source archive:

- `node tests/kem.mjs` — 200 roundtrips completed; 2 test vectors passed.
- `node tests/e2ee-flow.mjs` — all tests passed, including wrong-passphrase handling, vault recovery/readiness, message delivery, and checking that no unsaved plaintext value remained.
- `php -l` on every PHP file under `marin-chat` — no PHP syntax errors.

The E2EE flow test emitted a warning that the WebAssembly initialization function is being called with deprecated parameters. This did not fail the test, but should be updated.

## Important limits

These results are not proof that the full E2EE design is secure. The following requested acceptance tests have **not** been performed in a real browser with separate accounts/devices:

1. Send text and an image between two accounts, reload both clients, and confirm both remain readable.
2. Sign in on a third device and confirm that the next send is blocked until the new device is explicitly approved.
3. Send the literal text `{"format":"ppf-e2ee-attachment"}` and confirm it is displayed as ordinary chat text rather than interpreted as an attachment.

A passing Node flow test does not replace these browser/integration tests. In particular, device approval, persistence after reload, and protection against hostile same-origin page script need end-to-end verification.

## Outcome

The uploaded source passed the automated checks listed above. No application source files have been changed as part of this review. This document records the current test evidence and the remaining verification work; it does not claim that the three browser acceptance tests passed.
