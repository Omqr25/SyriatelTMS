# B2.2 implementation checkpoint

Implemented SEC-015 and the approved SEC-016 surfaces on top of `cc1d11b` (includes A2, `a02e203`). Draft PR #155 remains open. B2.3 has not started.

## Failure policy and producers

- `app/Services/Audit/SecurityAudit.php` applies the failure policy through the B2.1 writer. Required insert failures become B1-sanitized localized 503s. Diagnostics contain only fixed action and request ID. Failed login, authorization denial and logout tolerate both sink and diagnostic failure. No fallback event, raw exception, credential, email, token, URL, payload or file path is recorded.
- `AuthService` records login success before token return, anonymous credential/lifecycle failures with the existing normalized 401, and logout after revocation. Password change, reset and first activation commit their events in the same default database transaction as credential replacement, session version, device-token cleanup, activation receipt and broker-token removal. Validation failures retain existing handling.
- `SendRecoveryLink` and `SendAccountCreatedEmailJob` reuse B2.1 job correlation. Recovery stays encrypted and uniformly acknowledged. A system event (password_recovery or activation_link) records issuance in the locked broker callback before post-commit delivery. Unknown, inactive or throttled accounts have no issuance event. A failed insert rolls back token creation and prevents delivery. Job retries retain request ID and omit the HTTP peer IP. Issuance does not confirm delivery.
- `bootstrap/app.php` calls `AccessDenial` once for protected-route authentication, session, Gate and explicitly marked access failures, including masked package ownership failures. No events for ordinary missing records, permission probes, validation, throttling or general business conflicts. Only resolved model keys are used for denials. Missing identity, ambiguous roles and unbound IDs stay null. Unmapped routes use api_route.
- Login uses the existing B1 message toast. Settings and reset/activation use one local error toast on 503 without clearing forms or invalidating the session. A native export failure stays in the download tab. There is no main-window callback.

## Sensitive access boundary

One event per authorized server handoff, including range requests. Download success describes authorization to release data, not receipt. Ticket creation, ordinary lists, summaries and polling are outside the gate.

| Integration point | Scope |
|---|---|
| ApplicationController, ApplicationService | Applicant detail, answers and private attachment handoff (parent application ID) |
| HistoricalRecordsController | Applicant, trainee, interview, evaluation, attendance, absence and leave details. File and import aliases reuse downstream gates. |
| CertificateController, CertificateArchiveController | Issued previews and downloads, including JSON, and authorized UUID package downloads |
| ApplicantExportController, ApplicantExportDownloadController | Report, manifest and actual artifact by snapshot and numeric artifact ID before streaming or internal redirect |
| TaskService, EnglishScoreImportController | Evidence files by evidence ID and index, import rows and exception workbooks |

## Verification and rollout

- PHP 8.5.13 and isolated in-memory SQLite, 64 focused tests passing (1,113 assertions). Includes B1, B2.1, A1/A2, real Laravel database queue retry, credentials, historical aliases, certificate Gate and package denials, evidence, English imports and export locks/ranges. Tests inject insert failures without disabling business tables. A synthetic JWT secret is needed for historical fixtures.
- Vitest SettingsPage and PasswordRecoveryPage, 16 passing. Verified single 503 feedback, preserved values and sessions. No full suite or live delivery testing.
- Run `php artisan migrate` before enabling producers, then restart long-running queue workers. The new migration widens resource_id to 36 for exact package UUIDs and refuses rollback if truncation would occur. Keep the password broker and audit writer on the application database. Local HTTP settings remain unchanged.
- Verify MySQL migration/locking and Windows Laragon in staging. Operations should verify terminal job alerting and retries, proxy trust and device identity. A failed mandatory audit intentionally blocks the operation. Successful issuance followed by mail failure follows A2 delivery and throttling behavior.
- Security approval is still needed before extending the gate to operational evaluation collections/details, interview feedback, attendance and leave detail, survey responses/exports, template backgrounds or other bulk/self-service categories. Keep native download signaling and any additional volume policy separate.
