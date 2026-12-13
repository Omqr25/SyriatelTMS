# B2.1 security audit contract

Run the additive migration with the existing migration procedure before deploying any event producers. This phase installs the foundation only. It adds no authentication, sensitive-read, denial, or administrative event producers and leaves program and certificate history in their existing stores. For rollback, revert application code and keep the audit table. The migration refuses to drop a populated table. Stop writers before rolling back an empty table.

## Event writer

Use `App\Services\Audit\AuditWriter::record()` with a server-selected action, outcome, and resource type. IDs come from authorized domain records or the existing operation context. Pass the current verified actor ID and, when applicable, the role used for the operation as a `UserRole` enum. Missing actor IDs mean anonymous unless `system: true` is set. The writer returns the event ULID. UTC timestamps, actor and resource identifiers, and bounded metadata describe the event as it occurred. There are no foreign keys or cascades on historical identifiers. The audit table has no public reader or write API.

- Use the default Laravel connection. For a successful mutation, write the event within the same transaction. Let the caller own rollback and retry behavior.
- For a failed authentication or authorization decision, write outside the business transaction or after its outermost rollback. The same writer supports both cases. Loss, retry, and availability policy for audit-sink failures requires Security and application-owner approval before producers are integrated. The writer lets persistence failures reach the caller. It has no fallback channel.
- Only allowlisted action and resource types are accepted. Resource IDs are positive integers, applicant export ULIDs, or certificate package UUIDs. Outcomes are `success`, `failure`, or `denied`.
- Metadata permits typed HTTP status, revision, previous revision, artifact ID and part, affected count, and explicitly allowlisted domain IDs. Unknown fields and unsuitable values are discarded. Any future fields require an explicit typed allowlist. Do not pass passwords, tokens, cookies, recovery URLs, raw URLs, request bodies, or personal content into the writer.
- OS username and computer name stay null. User-Agent, client IP, and server identity cannot substitute for them. IT and Security must supply a trusted identity source or agree on an alternative.

## Request context and rollout coordination

Laravel issues a UUIDv4 per HTTP request and ignores inbound request IDs and forwarded IP headers for auditing. It returns the generated ID after normal response handling, including B1-sanitized errors that reach the middleware. Failures before middleware execution may have no request ID. The audit IP currently represents the direct `REMOTE_ADDR` peer, including in proxied deployments. Developer C owns the trusted-proxy and edge configuration. Switch to a verified client-IP resolver only after trusted proxy addresses and forwarded headers are confirmed. Direct Laragon and HTTP development require no proxy.

The Laravel matching client forwards the request ID. The matching service retains only canonical UUIDv4 IDs received with a valid matching API key. It generates an independent ID otherwise. The existing private matching boundary and managed API key are prerequisites. Laravel's three matching jobs carry only the ID and restore the previous context on success or exception. Jobs started outside HTTP get their own ID. Jobs queued before deployment use their Laravel payload UUID so retries remain correlated. No requester IP or identity is propagated through the job.

Developer A owns authentication and authorization behavior and should wire B2.2 hooks after agreeing on audit-sink failure behavior and event semantics. Developer C owns production proxy evidence, addressing and matching ingress. Database grants depend on C3. Infrastructure owns technical log protection, retention, backup, retrieval and collection.

## Approved access and cancellation follow-up

A selected scoped lookup that yields no row keeps its original 404. Record one best-effort `scoped_lookup/failure` with the server-selected resource type, null resource ID and HTTP status 404. The request keeps its authenticated actor and correlation context. This records the lookup outcome without asserting ownership or even record existence. Reuse the original scoped query and exception. Do not fetch a foreign record or record the supplied ID. Route misses and explicit policy denials keep their existing behavior.

Saved evaluation details, individual staff attendance and leave details, interview feedback, and HR survey responses and exports require a successful audit write before release. Survey events identify the survey and program without recording responses, respondent IDs, or filters. Historical aliases reuse their existing audit gates. Routine lists, dashboards, successful self-service reads and certificate template backgrounds are excluded.

Cancellation of already-approved leave records `leave_cancelled/success` inside the locked mutation transaction before notification. A required write failure rolls back the cancellation. Pending self-service cancellations retain their existing behavior.

## B3 deployment and rollback

- No new migration is required. Each affected migration refuses rollback before its first DDL statement when its own history table (training_program_audits or failed_jobs) contains rows. This does not guard other migrations in a batch, concurrent writers, direct SQL or database resets.
- Use a schema-compatible code-only rollback. Pause dispatch, drain or stop workers, deploy a compatible build against the unchanged database, refresh configuration caches as appropriate and restart workers. Never run schema rollback or clear history to downgrade. A pre-B3 build loses these guards and can store raw exceptions again. Keep workers stopped until a redaction-compatible build is available.
- Restart long-lived workers on upgrade. With the standard database-uuids failure driver, new exception fields contain only JOB_FAILED, JOB_TIMEOUT or JOB_ATTEMPTS_EXHAUSTED. Other drivers, existing records and retry payloads are unchanged. Restrict access because legacy exceptions and payloads may contain sensitive data. Normal retry and removal semantics still apply.
- Logout invalidates the token before best-effort auditing. Record the sole current database role or null for missing, ambiguous or unavailable role information.
- English-score preview pruning is unchanged pending owner classification. SEC-022 grants remain with C3, SEC-029 export awaits supervisor approval, and SEC-023 and SEC-025 through SEC-028 require infrastructure evidence.
