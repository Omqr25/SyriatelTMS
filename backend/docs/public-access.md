# SEC-053 · Public access and returned fields

**Pending sign-off — Information Security.** This is a proposed disclosure list. A route appearing here describes deployed code capabilities, without granting publication approval. See also [SEC-065 browser support](supported-browsers.md).

| Decision owner | Decision | Reviewer | Date | Approval or exception reference | Reviewed revision |
| --- | --- | --- | --- | --- | --- |
| Information Security | Pending sign-off | — | — | — | — |

Security should record its disposition for each group below, any narrower field set, exception expiry and evidence against the reviewed commit. Reopen review when a route, credential boundary, response field or publication audience changes. A PR merge alone cannot provide this approval.

## Evidence and scope

At baseline `47bdc5e`, `php artisan route:list --json` registered 251 Laravel routes. 232 use `auth:api`, including all three export routes. The remaining 19 include 12 v1 routes and seven other entries. The same inventory appeared with `APP_ENV=production` and isolated local services. This measures registration, not internet reachability. Review the actual ingress separately.

Each row below names a registered method and path. HEAD uses the GET controls without the body. Field lists describe successful GET or POST responses. A **wrapped** response has exactly `message` and `data` at its root. All other JSON roots are explicit. [A4](api-security.md) applies rate limits and freshness to v1. Normal reads need a timestamp and writes also need a nonce. The gallery image, native ticket redemption and signed file GET have separate controls. HTTPS is required for production API traffic.

## 1. Public entry points

These endpoints accept requests without an existing API session. Credentials or a reset link are still required for account-specific results. Security should approve the public catalog, review the content of photos and free text before publication, and restrict account results to the verified caller.

| Method and route | Handler and success response | Proposed disclosure |
| --- | --- | --- |
| `GET/HEAD /api/health-check` | Closure, 200, `{"status":"ok"}` | Liveness only |
| `GET/HEAD /api/v1/gallery` | GalleryController@index, 200, gallery page below | Published metadata only |
| `GET/HEAD /api/v1/gallery/{photo}/image` | GalleryController@image, 200, WebP bytes | Approved images only, no JSON |
| `GET/HEAD /api/v1/training_program` | TrainingProgramController@findAll, 200, wrapped array of programs | Visible programs only |
| `GET/HEAD /api/v1/training_program/{training_program_id}` | TrainingProgramController@find, 200, wrapped program | Same visibility as list |
| `GET/HEAD /api/v1/training_program/{training_program_id}/checkProgramStatus` | TrainingProgramController@checkProgramStatus, 200, wrapped string `Open` or `Closed` | Registration status only |
| `GET/HEAD /api/v1/training_program/openProgram` | TrainingProgramController@openProgram, 200, wrapped program | Registration window only. See the gated query below |
| `GET/HEAD /api/v1/auth/password-policy` | AuthController@passwordPolicy, 200, `minimum` | Minimum length only |
| `POST /api/v1/auth/login` | AuthController@login, 200, wrapped `token` and `user` | Successful credentials only. No profile on denial |
| `POST /api/v1/auth/forgotPassword` | AuthController@forgotPassword, 200, wrapped null | Same receipt for existing and missing accounts |
| `POST /api/v1/auth/reset-password` | AuthController@resetPassword, 200, wrapped `user_id`, `session_version` | Valid single-use reset or activation token only |

**Gallery page.** Root fields are `current_page`, `data`, `first_page_url`, `from`, `last_page`, `last_page_url`, `links`, `next_page_url`, `path`, `per_page`, `prev_page_url`, `to`, `total`. Each data item has `id`, `title`, `description`, `image_version` (path digest). Links contain `url`, `label`, `active` and `page` except on ellipses. The gallery query includes every stored gallery photo. HR publication is the content boundary.

**Program.** TrainingProgramResource returns `id`, `name`, `description`, `application_start_date`, `application_end_date`, `start_date`, `end_date`, `status`, `phase`, `lifecycle_phase`, `is_draft`, `administratively_archived_at`, `completion_at`, `archived_at`. TrainingProgramService excludes drafts and administrative archives from list, detail and status. Visible completed programs can remain listed. Security should explicitly review historical visibility and the lifecycle timestamps. Management fields, applicant counts and applicant identities are outside this list.

**Login user.** UserResource returns `id`, `name`, `email`, `phone_number`, `status`, `role`, `department`. Role entries contain `id`, `role`, `assigned_at`. Department contains `id`, `name`, `location`. The current resource maps location to the department name. Treat the JWT as a secret. The other auth operations (activity, logout and password change) require a current session.

## 2. Verified guest application

| Method and route | Gate and success response | Proposed disclosure |
| --- | --- | --- |
| `POST /api/v1/application/verify` | VerifyApplicationTurnstile and ApplicationController@verify, 200, root `session` only | One opaque application credential, no profile |
| `POST /api/v1/application` | RequireApplicationSession and ApplicationController@store, 201, wrapped application below | **Decision required.** Propose a success receipt with `message` and null `data` |

**Gated variant of openProgram.** Adding `?include=application_form` requires `X-Application-Session`. The wrapped program gains `application_form`, either null or `id` and `questions`. Each question contains `id`, `prompt`, `type`, `required`, `min_value`, `max_value`, `options`. Options contain `id`, `label`. Only a published form is loaded. The ordinary public request omits this field.

**Credential boundary.** [Turnstile](guest-turnstile.md) verifies the challenge, hostname and action. The 60-minute session can read questions and retry validation until expiry or successful submission. The insert consumes it atomically. Missing, expired or consumed credentials return 403 with `reason` equal to `application_verification_required`. A challenge does not establish applicant identity or email ownership.

**Current application response for review.** ApplicationResource returns these keys to the submitting session.

- Identifiers and contact data include `id`, `training_program_id`, `national_id_number`, `full_name`, `email`, `phone_number`, `birth_date`, `city`, `home_address`.
- Education and application details include `year_of_study`, `field_of_study`, `gpa`, `academic_major`, `university`, `commitment`, `previous_training`, `how_heard`, `additional_info`, `technical_skills`, `status`, `submission_date`.
- `cv`, `national_id`, `academic_qualification` and `personal_photo` are protected attachment URLs. A URL alone grants no access.
- `supervisors` was empty on creation. If populated, TrainerResource can serialize `id`, `name`, `email`, `phone_number`, `status`, `role` and `department` with the nested keys listed under login. Answers are absent.

The guest client in `frontend/guest/src/pages/Application.jsx` uses successful completion only. Withhold approval for returning the full record pending a data-minimization decision. This inventory preserves the current contract.

## 3. HR export handoff and download

| Method and route | ApplicantExportDownloadController | Success disclosure |
| --- | --- | --- |
| `POST /api/v1/applicant-export-downloads/{snapshot}/{artifact}/authorize` | authorizeDownload requires HR bearer, freshness and allowed Origin | 200, root `ticket` only, one use within 60 seconds |
| `POST /api/v1/applicant-export-downloads/{snapshot}/{artifact}/ticket` | redeem requires allowed Origin and matching posted `ticket` | 303, signed Location and path-scoped HttpOnly `tms_export` cookie, no JSON |
| `GET/HEAD /api/v1/applicant-export-downloads/{snapshot}/{artifact}/download` | download requires relative signature and matching cookie, checks Origin when supplied | 200 XLSX or ZIP, 206 for valid partial content, no JSON |

All three routes apply UseApplicantExportToken, API authentication, current-session checks and HR authorization. The signed URL has `user`, `grant` (cookie digest), `expires`, `signature`. The cookie is Secure in production and SameSite=Lax. Its lifetime is capped by ten minutes and JWT expiry. Every new Range request rechecks access. An existing transfer may finish after expiry. A conflicting bearer returns 403. Native requests may omit the bearer, so protect the ticket and the URL-cookie pair from copying. No browser handoff returns the original JWT. Approve only the scoped HR transfer. See [artifact contents and retention](applicant-exports.md).

## 4. Other Laravel routes outside API authentication

| Method and route | Registered behavior | Proposed audience |
| --- | --- | --- |
| `GET/HEAD /` | Laravel welcome HTML | Exclude the framework welcome page from external ingress |
| `GET/HEAD /reset-password` | HTTPS production fallback HTML for activation and reset | Link recipient only. Redact query parameters |
| `GET/HEAD /up` | Framework health HTML | Internal probes |
| `GET/HEAD /storage/{path}` | Laravel local private disk, valid relative signature, file bytes | No unrestricted public access |
| `PUT /storage/{path}` | Signed upload with upload flag, 204 empty | Deny at ingress unless a workflow is approved |
| `POST /resend/webhook` | Resend package, acknowledgement text or empty response | Provider only. Disable unused routes or require signature verification |

**Fallback reset form requires follow-up.** PasswordLink falls back to the API host when `FRONTEND_URL` is unset. The Blade view in `resources/views/auth/reset-password.blade.php` submits JSON with only Content-Type and Accept. An isolated production-mode POST without the A4 headers returned 422 with `reason=invalid_freshness`. Use the main client’s HTTPS reset page via `FRONTEND_URL` pending correction and end-to-end retest of the fallback. Keep the API freshness checks enabled.

Resend registers the default path when `RESEND_ROUTES` is enabled. Its controller installs signature verification only with `RESEND_WEBHOOK_SECRET`. Check deployed settings and any `RESEND_PATH` override before approval. A registered route does not prove that a secret is present.

## Review boundaries and verification

- Guest React pages are `/`, `/about`, `/apply/:step?` (including verification), `/gallery` and `/faq`. Main exposes `/login`, `/forgot-password` and `/reset-password`. These client routes are separate from the Laravel count.
- Static files bypass Laravel routing. Exclude `backend/public/fcm-token-test.html` from production publication. This diagnostic displays and logs a device token. Review server aliases, public storage links and static deployment artifacts separately. Keep matching-service health, readiness, FastAPI documentation and processing endpoints internal.
- Common API errors carry `message`, optionally `errors` for validation, `reason` for freshness or replay, or `data` for domain errors. Application conflicts may include `data.reason` and lifecycle `code`. Server errors are sanitized. Allow no raw exceptions, credentials, applicant values or file paths in diagnostics. Redact query strings, cookies, authorization and application sessions from evidence.
- From `backend/`, run `php artisan route:list --json` and `php artisan test --filter 'A5AccessInventoryTest|A1RouteTest|A2VerificationTest|GuestTurnstileTest|ApplicationFormsTest|GalleryTest|PasswordResetTest|ApplicantExportTest'`. The inventory test compares method and path rows with registered routes and checks export middleware. Check deployment-specific overrides and the browser matrix separately.
