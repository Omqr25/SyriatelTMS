# Matching placements

Laravel owns CV storage, queueing, and allocation history. The FastAPI service in `matching-service/` handles CV parsing, position embeddings, assignment optimization, and explanations over the `/api/v1` HTTP contract. It was imported from [fuzzy-tribble at `5c3d89a`](https://github.com/Omqr25/fuzzy-tribble/tree/5c3d89aa20e68020c7b87ff489b079591d72c53b).

See the [Phase 10 pilot runbook](../../docs/matching-phase-10.md) for entry checks, per-cycle monitoring and recovery. The supervised pilot remains on hold.

## Docker Compose

From `backend/`, configure the existing `.env` and `env/mysql.env` for the TMS stack. Add `MATCHING_SERVICE_API_KEY` to `.env` with a randomly generated secret, for example the output of `openssl rand -hex 32`. The overlay passes the same secret to Laravel and FastAPI and sets Laravel's service URL to `http://matching-service:8000`.

```sh
docker compose -f docker-compose.yaml -f docker-compose.matching.yaml up -d --build
```

The build downloads and preloads `BAAI/bge-m3`. Set `MATCHING_EMBEDDING_MODEL` in `backend/.env` to build and serve another compatible model. During startup the matching worker waits for the Laravel app to finish migrating and the Python model to pass `/ready`. The matching worker reads CVs from the web app's private attachment volume. Its private network reaches the Python service by Docker DNS. The Python service uses local extraction and explanation fallbacks in this configuration.

For a model change, rebuild `matching-service` with a fresh image-backed cache and reindex both CVs and positions before generating again.

```sh
docker compose -f docker-compose.yaml -f docker-compose.matching.yaml up -d --build --renew-anon-volumes matching-service
```

## A separately hosted matching service

Build the `matching-service/Dockerfile` with `PRELOAD_EMBEDDING_MODEL` set to the model served by the container. Run the service on a private endpoint with `APP_ENV=production`, `INTERNAL_API_KEY` set to the shared secret, and `EMBEDDING_MODEL` set to the same model. Use `GET /ready` for its health check.

On the Laravel web and matching worker processes, set `MATCHING_SERVICE_URL` to that endpoint and `MATCHING_SERVICE_API_KEY` to the same value as `INTERNAL_API_KEY`. Both Laravel processes use the same database. Mount the web process's private CV storage at the same path in the matching worker. Set `SKIP_STARTUP_MIGRATIONS=1` on additional container processes and apply migrations from the web process or a dedicated migration runner.

```sh
php artisan migrate --force
sh start-worker.sh matching
```

The matching worker's default run timeout is 1,800 seconds. If you change `MATCHING_RUN_TIMEOUT`, set it consistently across the web and matching worker processes and set the deployment's stop grace period above the longest matching job timeout. In the Compose overlay the grace period is `MATCHING_STOP_GRACE_PERIOD`, which defaults to `31m`.

## Indexing and generating placements

New applications with a CV are queued automatically. To queue existing CVs for a cycle, replace `123` with its training program ID and run this command in `backend/` or the Laravel app container.

```sh
php artisan matching:ingest-cvs 123
```

Omit the ID to backfill all cycles. Add `--force` to reindex after changing the model. This also queues CVs marked as requiring OCR. Review the OCR and failed counts before generating placements. The worker must be running for jobs to progress.

HR can open a department card in **Organizational Structure** to define reusable positions, requirements, eligibility rules and default seats. In **Applicant Management → Matching → Program Positions**, select the cycle to review the automatically added positions, filter by department or status, or create a program-only position. The position list shows indexing progress and supports retrying embeddings. Reindex each position after changing the model. Open **Global Allocation** and click **Generate Placements** when the cycle has completed CV extractions and indexed positions. The dashboard shows readiness and run status. A completed run includes assigned positions, alternatives, unassigned reasons, seat deficits, and explanations. HR can lock selected placements for a later run. Historical results record the placements and locks used for that run, and the regular applicant workflow handles placement decisions.

## Individual applicant recommendations

Apply the additive `2026_12_25_000001_create_matching_recommendations` migration, deploy the matching service with authenticated `POST /api/v1/allocations/recommend`, then restart the matching worker and scheduler. Run `php artisan matching:reconcile-recommendations` for the initial backfill. The scheduler repeats the scan every 15 minutes. Keep the existing service URL, API key and embedding model consistent across processes.

A completed CV extraction queues a separate job on the matching queue. Each request scores one application against its program’s enabled positions using hybrid-v1. The worker waits for compatible indexes, checks the input fingerprint and generation again before publishing, and retries transient failures. Reconciliation recovers missed dispatches and retries failed or abandoned work after 20 minutes. For failed CV extraction or position indexing, repair the index first using the ingestion command or the position retry action above. A changed path queues ingestion automatically. For a file replaced in place, rerun `matching:ingest-cvs` to check its content hash.

HR applicant details show up to three eligible positions at or above 45%. Expand the list to inspect all scores, including lower scores and mandatory exclusions. No allocation, admission, lock or seat changes occur. Seat edits leave scores current. Formal review still requires a current program assessment, which can expire independently of those scores.

The exact-term assessment policy handles missing evidence as unresolved. Programs enabled for the existing shadow evaluator use its pinned terminology and position exceptions instead. Keep the existing environment, feature and program restrictions on the registry and formal reviews. In a review-enabled program HR can request the program assessment from details and then use the same rule-level evidence, confirmation, reason and decision history as the review queue.

## Enrollment placement and seat reservation

The enrollment placement service records versioned position association and reserved position independently. HR can activate an accepted applicant without either value. Association alone does not consume capacity. A reservation is an explicit action; the service checks enabled positions in the owning program, current revision and available capacity under the program lock. Capacity accounts for existing reservations and eligible allocation locks. Updating or releasing a reservation appends a new version and preserves prior labels. Advisory scores and allocation proposals do not activate accounts or reserve seats. Apply the enrollment placement migration and deploy the corresponding frontend/backend together. See `EnrollmentPlacements` and `EnrollmentPlacementTest`.

## Department definitions and program snapshots

- When HR creates a program or a permanent position, Laravel adds missing active definitions as enabled snapshots to programs open for setup. Run `php artisan matching:populate-positions` once on rollout. The Laravel scheduler repeats this every five minutes to cover pre-existing programs and additions deferred during active allocation runs. The program owns an independent copy. Editing or archiving a definition leaves existing copies untouched. Archived definitions remain visible in their department and cannot populate new programs or be synchronized.
- To synchronize, preview the differences and confirm the replacement. This copies all requirements and default capacities, including any fields HR previously overrode. It preserves the program position ID and enabled state. If either revision changes, reopen the preview. Seat-only changes retain embeddings.
- Disable a program position to exclude it from new matching inputs. Previous results remain intact. Allocation locks prevent disabling, changing requirements or reducing capacity below locked seats. Active runs and completed or archived programs block changes. Use the eligibility review action in applicant details when the current inputs require review.
- Deploy migration `2026_12_24_000001_add_department_position_definitions` before using the new API. Restart matching workers with the same release before allowing changes, since older workers ignore the enabled flag. Existing positions remain enabled with no definition link. Existing snapshots need no reindex. Each new snapshot uses the existing matching queue when configured. After use, rolling back the migration would discard department descriptions, definitions, links, revisions and enablement settings. Back up these tables before rollback.

## Verification

To run the Python solver, parser, and HTTP contract tests from `matching-service/`, use Python 3.11 or 3.12 with the project's dependencies and the `dev` extra installed.

```sh
python -m pytest -q
```

## Upgrading position matching

Deploy the matching service before updating Laravel and restart the matching worker. Run migrations to flag previously indexed all-zero positions as failed. Edit those positions to add matching details and save them to reindex. Reindex other existing positions to include their titles in practical similarity. Candidate embeddings are unchanged.

The solver considers every eligible position scoring at or above the threshold. It still accepts the legacy `top_k_per_candidate` field from queued runs but ignores the cutoff. Larger cycles may require more solver memory and time.

## Pending CVs and placement overrides

Generation waits for every pending CV in the eligible application pool. The worker checks again when it takes the snapshot. If a new pending CV appears before then, the run fails with `applications_pending`. Generate again after processing finishes. Review failed, OCR and missing CV counts separately. These applications remain outside the run.

When HR saves a lock, Laravel checks the current applicant and position using FastAPI’s `POST /api/v1/allocations/check-lock`. Unmet eligibility rules or a score below the minimum require HR to review the warning, enter a reason (up to 500 characters) and confirm. Replacing or deleting the lock changes the active reason. Completed reviewed runs retain the exception evidence.

## Eligibility review and generation

The [Phase 1 assessment contract](../../docs/matching-phase-1.md) and
[Phase 2 bilingual registry](../../docs/matching-phase-2.md) are for development
and test. Leave `ELIGIBILITY_SHADOW_ENABLED` off in production. The sample
registry has no approval for operational use.

See [Phase 3](../../docs/matching-phase-3.md) for the review API and
[Phase 4](../../docs/matching-phase-4.md) for the HR queue. For isolated test
cycles listed in `MATCHING_REVIEW_PROGRAMS`, assess and resolve every
actionable review before saving a lock or generating placements. Remove
or recheck old and stale locks. A changed conflict needs a fresh warning,
reason and confirmation. A review decision never reserves a seat or changes
admission.

Follow the [Phase 5 rollout, verification and recovery guide](../../docs/matching-phase-5.md)
before enabling this workflow. Only unlisted cycles with no assessment
history retain legacy generation. To pause reviewed generation, set
`MATCHING_REVIEW_ONLY=true` on both Laravel web and worker processes and
restart them with the same configuration. Preserve the list, evaluator and
review records so HR can continue reviewing.

## Optional semantic suggestions for HR

For isolated review cycles only, set `MATCHING_SUGGESTIONS_ENABLED=true` on
Laravel and FastAPI after completing the Phase 5 setup. The default is off.
Use a cached, locally served `BAAI/bge-m3` checkpoint with a resolved commit
revision. Keep the model offline. Production cannot use the test registry.

In **Review evidence**, unverified suggestions appear separately from
mandatory evidence. Expand **Model and terminology versions** to inspect
their source. **None apply** hides the list for this dialog. Reviewers can
still approve or decline the rule with a reason and confirmation while
suggestions load or fail. No suggestion changes a decision or adds an alias.

To recover, disable the flag on both services, refresh configuration and
restart the processes to clear the in-memory cache. Keep the review settings
and history intact. See the [Phase 6 verification report](../../docs/matching-phase-6.md).

## Maintaining matching terminology in development

Use the [Phase 7 evidence and reproduction guide](../../docs/matching-phase-7.md)
with isolated synthetic cycles. Confirm an HR terminology owner before setup.
The test-only registry and shadow evaluator remain unavailable in production.

1. Pause reviewed generation with `MATCHING_REVIEW_ONLY=true`. Drain pending
   jobs. Back up the database, including the review, allocation and audit tables.
   Keep the original `terminology.test-v1.json` file intact. Its digest is pinned.
2. Apply `php artisan migrate --force` including
   `2026_12_22_000001_create_matching_terminology`. Deploy the same FastAPI
   build to every replica, then deploy Laravel and the HR client. Restart the
   matching worker with the same settings and database as the web process.
   Keep `ELIGIBILITY_SHADOW_ENABLED=true` on both services. List the test
   cycles in `MATCHING_REVIEW_PROGRAMS`. Keep FastAPI private with a shared
   internal API key available only to the trusted backend.
3. Give publication permission explicitly by setting
   `MATCHING_TERMINOLOGY_PUBLISHERS` to a comma-separated list of approved
   HR user IDs in Laravel. Empty or unset freezes publishing. Refresh cached
   configuration and restart web and worker processes after changes. An
   active HR reviewer can propose. A different active HR reviewer on the
   publisher list must approve and publish. A cycle must allow recruitment.
4. Under **Vacancy Matching → Mandatory rule reviews**, assess each cycle.
   Confirm the revision and resolve any service or input errors. Ensure
   model versions match and the matching worker can reach the evaluator.
   Restore generation only after checking all open reviews and locks.

### Choose the narrowest scope

- For one application, open **Review evidence** and approve or decline the
  rule with a reason and confirmation. This does not assign a seat.
- To accept a related major, expand the proposal section of an open major
  review and choose the position-only action. Check the exact declaration,
  position and reason. This applies to all applicants with that normalized
  declaration for this position revision. It expires on changed requirements
  or reindexing. Remove it in **Manage matching terminology**. Adding and
  removing an exception queue a fresh assessment. This does not change
  lexical scores or teach the registry an alias.
- Use the bilingual search in the position editor to add a label to the
  selected field. The existing line inputs also accept custom spellings.
  An unapproved custom term remains reviewable even on identical text.
- Propose a reusable equivalent only after checking that both terms mean
  the same thing throughout the intended domain. Supply one or two spellings,
  an approved major or skill and a rationale. Omit personal data and CV
  excerpts. Neither repeated approvals nor similarity scores publish a term.
  Domain collisions and duplicate normalized spellings block submission.

### Publish, export and restore

Use **Manage matching terminology** in the proposing cycle. Review the
proposed terms and full JSON. **Preview impact** compares eligibility,
local resolutions and lexical score changes with the proposed snapshot.
It reports totals across the listed recruiting cycles with assessments.
Applicant details are limited to the selected cycle. The preview does
not predict assignment or capacity effects. Check exclusions and any
decisions that will reopen. Approve the exact preview only after verifying
the terms and scope. Re-preview after changes. Recreate a proposal if
another revision was published first.

The publication transaction records the approver, advances the common
revision and enqueues all current assessments. Every pair is checked again.
Previous decisions and lock checks cannot authorize a different registry
revision. Reconfirm locks and review unresolved cases. A failed job leaves
generation blocked. Fix its reported problem and reassess. Unlisted
historical cycles keep their results and must reassess before reuse.

Download the current or a published revision as JSON. To import, paste
the complete exported object into the import field. The `concepts` array
replaces the catalog. Preserve stable IDs, domains, bilingual labels,
aliases, approval status and `test-only` scope. The server chooses revisions.
A draft stays inactive. Use retirement to remove an individual alias.
Import, retirement and restoration all use the same approval and preview
checks. Changes are stored in the database and require no redeployment.

For recovery, freeze publishers and pause generation. Preserve the failed
run, active revision and audit history. Restore service availability and
reassess failed or outdated batches first. Propose the last validated
revision, temporarily authorize the independent recovery publisher,
preview, then approve the restore. This creates a new revision and reopens
affected cases without rewriting history. Restart suggestion processes to
clear local caches. Check the current revision in each cycle, resolve all
actionable cases, recheck locks and compare historical results before
resuming. Keep publishing frozen until the owner clears it. Never roll
back the schema to undo a publication, as that would remove the ledger.
