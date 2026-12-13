# B2.2 analysis checkpoint

Baseline is `f512007b36ede9084528baa27f9c29b6f96c4054` on `fix/security-audit-events`, draft PR #155. Scope is SEC-015 and SEC-016 design. Application implementation and test execution are outside this checkpoint.

## Authentication trace

- `backend/app/Services/Auth/AuthService.php:33–72` looks up the user, checks the password and account or exit-survey eligibility, and builds the JWT. Place the success audit after those checks and JWT generation, before returning the token. Audit known credential and lifecycle rejection branches on a best-effort basis, preserving the original exception. Unknown accounts need no persisted identifier. Include current role only if authoritative and unambiguous.
- `AuthService.php:90–92` invalidates the JWT. Capture actor attributes before invalidation, revoke first, and record successful logout best effort afterward. Avoid recording a success when invalidation fails.
- `AuthService.php:94–122,150–169` uses locked database transactions and updates password, session version, reset token, and device tokens. Insert the success event on the same connection at the end of the transaction. An audit failure rolls back the operation. Neither device tokens nor passwords are audit metadata.
- `AuthService.php:125–148` issues the reset token through the broker inside a transaction and schedules delivery after commit. Audit inside the token-created callback before registering delivery. Record token issuance and eligibility for dispatch rather than claiming delivery.
- `AuthController.php:50–54` returns success only when the service returns normally. Recovery currently throws a 400 for invalid account/throttle outcomes. Coordinate with Developer A on the uniform public contract before introducing recovery audit failures. Account-specific failures must not become an oracle. Confirm the token repository shares the writer's database connection.

Next checkpoint will map denial and data-release boundaries, the localized error path, duplicate-event prevention, and focused failure tests.
