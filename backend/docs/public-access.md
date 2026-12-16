# SEC-053 · Public access and returned fields

**Pending sign-off — Information Security.** This is a proposed disclosure list. A route appearing here describes deployed code capabilities, without granting publication approval. See also [SEC-065 browser support](supported-browsers.md).

| Decision owner | Decision | Reviewer | Date | Approval or exception reference | Reviewed revision |
| --- | --- | --- | --- | --- | --- |
| Information Security | Pending sign-off | — | — | — | — |

Every method, path and response below is **Pending sign-off** by Information Security. Security should record its disposition for each group below, any narrower field set, exception expiry and evidence against the reviewed commit. Reopen review when a route, credential boundary, response field or publication audience changes. A PR merge alone cannot provide this approval.

## Evidence and scope

With A5 applied to `294e1f0`, `php artisan route:list --json` registered 250 Laravel routes. 232 use `auth:api`, including all three export routes. The remaining 18 include 12 v1 routes and six other entries. The same inventory appeared with `APP_ENV=production` and isolated local services. This measures registration, not internet reachability. Review the actual ingress separately.

Each row below names a registered method and path. HEAD uses the GET controls without the body. Field lists describe successful GET or POST responses. A **wrapped** response has exactly `message` and `data` at its root. All other JSON roots are explicit. [A4](api-security.md) applies rate limits and freshness to v1. Normal reads need a timestamp and writes also need a nonce. The gallery image, native ticket redemption and signed file GET have separate controls. HTTPS is required for production API traffic.

## 1. Public entry points

These endpoints accept requests without an existing API session. Credentials or a reset link are still required for account-specific results. Security should approve the public catalog, review the content of photos and free text before publication, and restrict account results to the verified caller.

| Method and route | Handler and success response | Proposed disclosure | Security |
| --- | --- | --- | --- |
| `GET/HEAD /api/health-check` | Closure, 200, `{"status":"ok"}` | Liveness only | Pending sign-off |
| `GET/HEAD /api/v1/gallery` | GalleryController@index, 200, gallery page below | Published metadata only | Pending sign-off |
| `GET/HEAD /api/v1/gallery/{photo}/image` | GalleryController@image, 200, WebP bytes | Approved images only, no JSON | Pending sign-off |
| `GET/HEAD /api/v1/training_program` | TrainingProgramController@findAll, 200, wrapped array of programs | Visible programs only | Pending sign-off |
| `GET/HEAD /api/v1/training_program/{training_program_id}` | TrainingProgramController@find, 200, wrapped program | Same visibility as list | Pending sign-off |
| `GET/HEAD /api/v1/training_program/{training_program_id}/checkProgramStatus` | TrainingProgramController@checkProgramStatus, 200, wrapped string `Open` or `Closed` | Registration status only | Pending sign-off |
| `GET/HEAD /api/v1/training_program/openProgram` | TrainingProgramController@openProgram, 200, wrapped program | Registration window only. See the gated query below | Pending sign-off |
| `GET/HEAD /api/v1/auth/password-policy` | AuthController@passwordPolicy, 200, `minimum` | Minimum length only | Pending sign-off |
| `POST /api/v1/auth/login` | AuthController@login, 200, wrapped `token` and `user` | Successful credentials only. No profile on denial | Pending sign-off |
| `POST /api/v1/auth/forgotPassword` | AuthController@forgotPassword, 200, wrapped null | Same receipt for existing and missing accounts | Pending sign-off |
| `POST /api/v1/auth/reset-password` | AuthController@resetPassword, 200, wrapped `user_id`, `session_version` | Valid single-use reset or activation token only | Pending sign-off |

**Gallery page.** Root fields are `current_page`, `data`, `first_page_url`, `from`, `last_page`, `last_page_url`, `links`, `next_page_url`, `path`, `per_page`, `prev_page_url`, `to`, `total`. Each data item has `id`, `title`, `description`, `image_version` (path digest). Links contain `url`, `label`, `active` and `page` except on ellipses. The gallery query includes every stored gallery photo. HR publication is the content boundary.

**Program.** TrainingProgramResource returns `id`, `name`, `description`, `application_start_date`, `application_end_date`, `start_date`, `end_date`, `status`, `phase`, `lifecycle_phase`, `is_draft`, `administratively_archived_at`, `completion_at`, `archived_at`. TrainingProgramService excludes drafts and administrative archives from list, detail and status. Visible completed programs can remain listed. Security should explicitly review historical visibility and the lifecycle timestamps. Management fields, applicant counts and applicant identities are outside this list.

**Login user.** UserResource returns `id`, `name`, `email`, `phone_number`, `status`, `role`, `department`. Role entries contain `id`, `role`, `assigned_at`. Department contains `id`, `name`, `location`. The current resource maps location to the department name. Treat the JWT as a secret. The other auth operations (activity, logout and password change) require a current session.

## 2. Verified guest application

| Method and route | Gate and success response | Proposed disclosure | Security |
| --- | --- | --- | --- |
| `POST /api/v1/application/verify` | VerifyApplicationTurnstile and ApplicationController@verify, 200, root `session` only | One opaque application credential, no profile | Pending sign-off |
| `POST /api/v1/application` | RequireApplicationSession and ApplicationController@store, 201, wrapped null | Confirmation message only | Pending sign-off |

**Gated variant of openProgram.** Adding `?include=application_form` requires `X-Application-Session`. The wrapped program gains `application_form`, either null or `id` and `questions`. Each question contains `id`, `prompt`, `type`, `required`, `min_value`, `max_value`, `options`. Options contain `id`, `label`. Only a published form is loaded. The ordinary public request omits this field.

**Credential boundary.** [Turnstile](guest-turnstile.md) verifies the challenge, hostname and action. The 60-minute session can read questions and retry validation until expiry or successful submission. The insert consumes it atomically. Missing, expired or consumed credentials return 403 with `reason` equal to `application_verification_required`. A challenge does not establish applicant identity or email ownership.

**Submission receipt.** The only keys are `message` (localized confirmation) and `data` (null). No applicant identifier, personal fields, answers, attachment links or staff details are returned. The guest page uses the success status. Integrations that depended on the earlier full application response must switch to the receipt. Authorized staff continue to use the protected review endpoints.

## 3. HR export handoff and download

| Method and route | ApplicantExportDownloadController | Success disclosure | Security |
| --- | --- | --- | --- |
| `POST /api/v1/applicant-export-downloads/{snapshot}/{artifact}/authorize` | authorizeDownload requires HR bearer, freshness and allowed Origin | 200, root `ticket` only, one use within 60 seconds | Pending sign-off |
| `POST /api/v1/applicant-export-downloads/{snapshot}/{artifact}/ticket` | redeem requires allowed Origin and matching posted `ticket` | 303, signed Location and path-scoped HttpOnly `tms_export` cookie, no JSON | Pending sign-off |
| `GET/HEAD /api/v1/applicant-export-downloads/{snapshot}/{artifact}/download` | download requires relative signature and matching cookie, checks Origin when supplied | 200 XLSX or ZIP, 206 for valid partial content, no JSON | Pending sign-off |

All three routes apply UseApplicantExportToken, API authentication, current-session checks and HR authorization. The signed URL has `user`, `grant` (cookie digest), `expires`, `signature`. The cookie is Secure in production and SameSite=Lax. Its lifetime is capped by ten minutes and JWT expiry. Every new Range request rechecks access. An existing transfer may finish after expiry. A conflicting bearer returns 403. Native requests may omit the bearer, so protect the ticket and the URL-cookie pair from copying. No browser handoff returns the original JWT. Approve only the scoped HR transfer. See [artifact contents and retention](applicant-exports.md).

## 4. Other Laravel routes outside API authentication

| Method and route | Registered behavior | Proposed audience | Security |
| --- | --- | --- | --- |
| `GET/HEAD /` | Laravel welcome HTML | Exclude the framework welcome page from external ingress | Pending sign-off |
| `GET/HEAD /reset-password` | HTTPS production fallback HTML for activation and reset | Link recipient only. Redact query parameters | Pending sign-off |
| `GET/HEAD /up` | HTML or JSON. JSON success returns 200 with `{"status":"up"}`. A failed check returns 500 with only a sanitized `message` | Internal probes | Pending sign-off |
| `GET/HEAD /storage/{path}` | Laravel local private disk, valid relative signature, file bytes | No unrestricted public access | Pending sign-off |
| `PUT /storage/{path}` | Signed upload with upload flag, 204 empty | Deny at ingress unless a workflow is approved | Pending sign-off |

The fallback form uses Web Crypto to create a new nonce and sends the current Unix timestamp on each reset attempt. Both headers are required by the API. The Resend webhook is disabled in `config/resend.php` because there are no inbound event consumers. Outbound mail still uses the configured transport. Rebuild Laravel configuration and route caches on deployment and verify that POST `/resend/webhook` returns 404.

## Review boundaries and verification

- Guest React pages are `/`, `/about`, `/apply/:step?` (including verification), `/gallery` and `/faq`. Main exposes `/login`, `/forgot-password` and `/reset-password`. These client routes are separate from the Laravel count.
- Static files bypass Laravel routing. The FCM token diagnostic has been removed. Remove stale copies of `public/fcm-token-test.html` from existing document roots and purge any cached copies. Review server aliases, public storage links and static deployment artifacts separately. Keep matching-service health, readiness, FastAPI documentation and processing endpoints internal.
- Common API errors carry `message`, optionally `errors` for validation, `reason` for freshness or replay, or `data` for domain errors. Application conflicts may include `data.reason` and lifecycle `code`. Server errors are sanitized. Allow no raw exceptions, credentials, applicant values or file paths in diagnostics. Redact query strings, cookies, authorization and application sessions from evidence.
- From `backend/`, run `php artisan route:list --json` and `php artisan test --filter 'A5AccessInventoryTest|A5VerificationTest|A1RouteTest|A2VerificationTest|GuestTurnstileTest|ApplicationFormsTest|GalleryTest|PasswordResetTest|ApplicantExportTest'`. The inventory test compares method and path rows with registered routes and checks export middleware. Check deployment-specific overrides and the browser matrix separately.
