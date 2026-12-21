# Matching placements

Laravel owns CV storage, queueing, and allocation history. The FastAPI service in `matching-service/` handles CV parsing, position embeddings, assignment optimization, and explanations over the `/api/v1` HTTP contract. It was imported from [fuzzy-tribble at `5c3d89a`](https://github.com/Omqr25/fuzzy-tribble/tree/5c3d89aa20e68020c7b87ff489b079591d72c53b).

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

In the HR dashboard, open **Placements** and select the cycle. Add department positions and define requirements, eligibility rules, and seats. The position list shows indexing progress and supports retrying embeddings. Reindex each position after changing the model. Click **Generate Placements** when the cycle has completed CV extractions and indexed positions. The dashboard shows readiness and run status. A completed run includes assigned positions, alternatives, unassigned reasons, seat deficits, and explanations. HR can lock selected placements for a later run. Historical results record the placements and locks used for that run, and the regular applicant workflow handles placement decisions.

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
