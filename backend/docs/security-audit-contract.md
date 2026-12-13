# B2.1 security audit contract

Run the additive migration with the existing migration procedure before deploying any event producers. This phase installs the foundation only. It adds no authentication, sensitive-read, denial, or administrative event producers and leaves program and certificate history in their existing stores. For rollback, revert application code and keep the audit table. The migration refuses to drop a populated table. Stop writers before rolling back an empty table.

## Event writer

Use `App\Services\Audit\AuditWriter::record()` with a server-selected action, outcome, and resource type. IDs come from authorized domain records or the existing operation context. Pass the current verified actor ID and, when applicable, the role used for the operation as a `UserRole` enum. Missing actor IDs mean anonymous unless `system: true` is set. The writer returns the event ULID. UTC timestamps, actor and resource identifiers, and bounded metadata describe the event as it occurred. There are no foreign keys or cascades on historical identifiers. The audit table has no public reader or write API.

- Use the default Laravel connection. For a successful mutation, write the event within the same transaction. Let the caller own rollback and retry behavior.
- For a failed authentication or authorization decision, write outside the business transaction or after its outermost rollback. The same writer supports both cases. Loss, retry, and availability policy for audit-sink failures requires Security and application-owner approval before producers are integrated. The writer lets persistence failures reach the caller. It has no fallback channel.
- Only allowlisted action and resource types are accepted. Resource IDs are positive integers or, for applicant exports, a ULID. Outcomes are `success`, `failure`, or `denied`.
- Metadata currently permits integer HTTP status, revision, previous revision, artifact part, and affected count. Unknown fields and unsuitable values are discarded. Any future fields require an explicit typed allowlist. Do not pass passwords, tokens, cookies, recovery URLs, raw URLs, request bodies, or personal content into the writer.
- OS username and computer name stay null. User-Agent, client IP, and server identity cannot substitute for them. IT and Security must supply a trusted identity source or agree on an alternative.

## Request context and rollout coordination

Laravel issues a UUIDv4 per HTTP request and ignores inbound request IDs and forwarded IP headers for auditing. It returns the generated ID after normal response handling, including B1-sanitized errors that reach the middleware. Failures before middleware execution may have no request ID. The audit IP currently represents the direct `REMOTE_ADDR` peer, including in proxied deployments. Developer C owns the trusted-proxy and edge configuration. Switch to a verified client-IP resolver only after trusted proxy addresses and forwarded headers are confirmed. Direct Laragon and HTTP development require no proxy.

The Laravel matching client forwards the request ID. The matching service retains only canonical UUIDv4 IDs received with a valid matching API key. It generates an independent ID otherwise. The existing private matching boundary and managed API key are prerequisites. Laravel's three matching jobs carry only the ID and restore the previous context on success or exception. Jobs started outside HTTP get their own ID. Jobs queued before deployment use their Laravel payload UUID so retries remain correlated. No requester IP or identity is propagated through the job.

Developer A owns authentication and authorization behavior and should wire B2.2 hooks after agreeing on audit-sink failure behavior and event semantics. Developer C owns production proxy evidence, addressing and matching ingress. Audit retention, reader authorization, deployment-level append-only grants, and external collection will be addressed with Security and infrastructure in B3.
