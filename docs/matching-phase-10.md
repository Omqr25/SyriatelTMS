# Phase 10 · Supervised pilot runbook

**HOLD · Draft for HR, operations and engineering review.** This branch prepares
an offline check and an isolated rehearsal. No cycle, release, real-data
shadow comparison or deployment is approved. HR retains final placement
authority. See the [verification record](matching-phase-10/verification.md).

## Entry review

Record the following in the restricted change ticket. An empty field blocks
activation. Repeat this review for each proposed expansion.

| Owner | Evidence required | Current finding |
| --- | --- | --- |
| Engineering and HR | Phase 8 GO for the exact release, representative independent labels, acceptable accuracy, coverage and paired language differences | [8C](matching-phase-8/independent-evaluation/README.md) withdrew the candidate. Control top-three was 69/79, below 95%. Neither arm passed. |
| Operations | Phase 9 GO on that candidate and target hardware, agreed window and memory limits | [Unmerged capacity report](https://github.com/Omqr25/SyriatelTMS/blob/869a7eb9f134359ab63adf0c7c1673a12bb4a091/docs/matching-phase-9.md) reports exhaustion at 256 MiB. The larger diagnostic limit has no deployment approval. |
| Rollout owner | Named owner and deputy, one named cycle, change window, approved data scope, internal escalation channel and stop authority | Unassigned |
| HR lead | Named independent labelers, reviewers, backup shifts, availability in hours, maximum case age and escalation times, acceptance sampling plan by language | Unconfirmed |
| Operations and security | Reviewed runbook, access list, retention and suppression rules, successful backup restore, pause, replay and queue recovery on target stack | Local rehearsal only |

If suggestions fail evaluation, obtain a deterministic-only scope decision,
disable suggestions on both services and repeat Phases 8 and 9 on that build.
Do not reuse exposed holdouts. An earlier shadow study needs separate written
approval, data access controls, isolation from operational decisions and
disabled delivery. This repository still restricts reviewed matching to test
environments in [Laravel](../backend/app/Services/Matching/MatchingAssessments.php)
and [FastAPI](../matching-service/app/api/v1/allocations.py). Changing the
environment label on a live system is unsafe. A reviewed production contract
and approved registry are prerequisites for any live use.

## Before opening one cycle

1. **Freeze the release.** Record source commit, image digests for every
   process, schema version, private service endpoints, client authentication
   mode, queue connection, effective limits and timeouts. Record the approved
   policy, active registry revision and snapshot digest, position exceptions,
   scoring version, weights, threshold, parser, embedding model commit,
   dimension and artifact checksums. Compare web and worker configuration
   with FastAPI. A floating model name is insufficient. Verify the loaded
   revision from the sealed cache and a local probe. Stop on any drift.
   Keep external model endpoints unset and publisher access frozen.
2. **Quiesce and back up.** Block dispatch and result publication, stop or
   drain matching workers under supervision and inventory queued, reserved
   and failed jobs. Preserve the cycle allowlist. Record the last completed
   run, decisions, locks, admission totals and revisions in the restricted
   ticket. Take a consistent encrypted database and private volume backup,
   including queue state, registry and audit history. Save the previous images,
   secrets references and configuration. Restore into an isolated environment
   with outbound delivery and job consumption disabled. Verify checksums,
   referential integrity, private storage access, counts and prior history.
   Record elapsed restore time and recovery point against agreed objectives.
3. **Rehearse the upgrade.** From `backend/`, inspect `php artisan migrate:status`
   and `php artisan migrate --pretend` on the restored copy. Review pending
   SQL, locks and compatibility with old readers. Require an additive path
   with retained evidence. Apply `php artisan migrate --force` once on the
   copy and compare historical runs, overrides, decisions and pending counts.
   Block destructive or unrelated changes pending separate review. Phase 10
   introduces no migrations.
4. **Deploy in order only under an approved change.** Follow the
   [stack guide](../backend/docs/matching.md). Start compatible FastAPI first.
   Check authenticated readiness and old/new request shapes for assessment,
   check-lock and solve in isolation. Apply reviewed additive migrations once,
   then Laravel web, then matching workers, then the bilingual UI. Prevent
   repeat startup migrations. Rebuild cached configuration and restart every
   replica including embedded workers. Keep reviewed generation paused with
   `MATCHING_REVIEW_ONLY=true` on web and workers. Limit
   `MATCHING_REVIEW_PROGRAMS` to the approved scope and preserve existing
   protected cycles. Check the impact of the stack-wide pause on other
   reviewed cycles. Keep legacy generation isolated from the pilot.
5. **Reindex selectively.** Diff representation fingerprints against the
   previous release. No reindex for this change or for threshold, registry or
   weight edits alone. For changed CV representations use a scoped ingestion
   job for each affected input. Use `matching:ingest-cvs <program> --force`
   only when every stored CV in that cycle requires it. Retry only affected
   positions in Placements. A changed encoder generally affects both. Verify
   dimensions, model pins and readiness, then reassess invalidated inputs.
   Keep missing, OCR and failed CVs visible to HR. Pending CVs block both
   dispatch and execution.
6. **Prove readiness.** Check service health, loaded model, private storage,
   database, queue depth, oldest reservation, retries, failed jobs, memory
   and worker heartbeat. Observe a synthetic job finish once. Rehearse
   [recovery](#stop-and-recover) before lifting a pause. Verify active HR
   access and denial for unauthorized, archived and cross-cycle operations.
   In English and Arabic, use keyboard navigation, check RTL, loading,
   failure and retry, open review evidence, status, history and lock warnings.
   Recheck each lock against current evidence, actor, score, threshold and
   seats. Reconfirm changed exceptions with a reason. Keep pending reviews
   blocked, with no deferral. No admission changes or automatic aliases.

## Shadow comparison and supervised cycle

1. HR independently records acceptable positions, exclusions with the actual
   mandatory failure, expected reviews and valid non-placement before seeing
   suggestions. Adjudicate disagreements and seal the reference. Compare the
   same snapshot in isolation with notifications, exports and downstream
   placement actions disabled. The shadow flag alone does not isolate a run.
2. HR and operations review disagreements, workload, coverage and the
   [cycle worksheet](matching-phase-10/monitoring.md). On approval for one
   cycle only, verify the allowlist and release the pause on the authorized
   stack with synchronized restarts. Require a fresh successful assessment.
   Approval of a rule permits competition for that pair. It never grants a
   seat. Keep every unresolved pair visible even if assigned elsewhere.
3. Before publication inspect **every** automatic mandatory rejection and
   its rules, every review case including inactive siblings, every manual
   exception and unexpected non-placement. Compare all recommendations
   against the sealed reference. Sample ordinary matches without replacement
   in English, Arabic and bilingual groups using the preregistered sizes and
   seed. Include at least one per nonempty group. Review all if smaller than
   planned. Investigate absent groups before making any language claim.
4. Classify discrepancies by extraction, missing evidence, terminology,
   policy, stale snapshot, review, score/threshold, capacity, lock, queue
   or display. Retain the actionable evidence only in the authorized system.
   Engineering creates a minimal synthetic failing regression before a fix,
   verifies it after correction and replays affected scenarios in staging.
   HR decides each final placement through the normal application workflow.

## Stop and recover

**Immediately pause** on unexplained exclusion, unauthorized placement,
data exposure, missing case, stale decision or unreconciled result. Do not
wait for a scheduled check. Freeze dispatch, consumers, publishing and
outbound delivery. Quarantine in-flight outputs. Changing a flag cannot
recall a running process. Set `MATCHING_REVIEW_ONLY=true`, refresh caches
and restart both web and worker with the same pins. Keep the evaluator,
allowlist, credentials, decisions and history. Verify new runs return 409,
queued work cannot commit success and HR can still review. Check all
replicas and reconcile any write racing the pause.

Preserve affected run and assessment IDs, UTC times, revision pins, queue
state and audit records in the restricted incident record. Notify the named
owner through the approved internal process, security for exposure, HR for
case review, engineering for defects and operations for queue recovery.
Revoke exposed access as appropriate. Never place raw CVs, reasons or
identifiers in logs, tickets outside that boundary, PRs or model prompts.

Restore compatible known-good images and configuration under the pause.
Keep additive columns and immutable evidence. If data repair is needed,
restore to an isolated copy and reconcile later events before an approved
repair. Never roll back by deleting decisions or reverting to silent
exclusions. Check leases and existing history before retrying jobs. Correct
the cause, run the regression, replay affected cases in staging, compare seats,
overrides and reasons, and repeat entry checks before a signed restart.

## Exit record

Record evidence links, UTC time and decisions in the protected change record.

| Required signature | Evidence to acknowledge |
| --- | --- |
| HR lead | Reconciled totals, all inspections, accuracy and language results, actual reviewer hours, queue age, staffing and final placement authority |
| Operations lead | Same totals, queue and resource margins, demonstrated recovery, remaining risk and incident closure |
| Both leads and rollout owner | Exact release, one next named cycle, limits, monitoring shifts, stop contacts and dated authorization |

Any missing evidence means HOLD. A safety breach in an enabled cycle means
ROLLBACK. A signed GO covers only the named supervised expansion. It never
authorizes unattended placement.
