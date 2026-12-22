# Trainee task workflow (UC-TE#03, #04, #05, #06, #16)

## Where to find it

In **frontend/main**, sign in as a trainee and open **Training Program**. Active trainees see only their own assigned tasks in the current training context. Drafts remain private to the owning supervisor. Expand a phase and select a task.

The task workspace shows instructions, resources, deadline, priority, assignee, progress, and optional subtasks. The **Next step** panel offers the action permitted by the backend. **Submissions & feedback** keeps each of the trainee's submissions and the corresponding supervisor feedback, newest first. Teammates cannot open task details, download evidence, read feedback or act on another trainee’s task.

Supervisors may stage up to 50 tasks per phase during plan creation and add further tasks after saving. Each task can include a trainee once. The same trainee may receive multiple tasks within or across phases. Each supervisor can manually create one plan during training. The plan uses the current HR program’s dates. Task deadlines must fall before the start of the final training day. HR date changes leave deadlines intact. Each affected plan shows the previous and new dates until its supervisor acknowledges that revision.

Before deployment, check for duplicate plans with `SELECT training_program_id, trainer_id, COUNT(*) FROM programs WHERE trainer_id IS NOT NULL GROUP BY training_program_id, trainer_id HAVING COUNT(*) > 1`. The uniqueness migration stops if duplicates exist. Review those records with their owners before retrying. The migration preserves legacy deadline values and existing IDs.

Supervisors can define optional subtasks in the existing create/edit task dialog. Subtasks are a supervisor-maintained checklist, read-only for trainees; their checkmarks do not approve the overall task.

## State rules

- Existing database status `pending` represents **Assigned**. Only the active assignee can start it. Starting records `started_at` once and changes the status to `in progress`.
- An in-progress task requires one to three files per submission. Each file must be a PDF, JPEG, PNG or WebP of at most 10 MiB. New GIF uploads are rejected. Existing GIF evidence remains available through authorized downloads. Submission creates a new evidence record with its submission timestamp and changes the task to `for review`.
- Only the owning supervisor can review the latest evidence. **Request Revision** changes the task to `need fix`; **Evaluate Task** approves it as `completed` and records `completed_at`.
- `need fix` permits revised evidence only when the latest evidence has a revision-request feedback. Resubmission preserves earlier evidence and feedback and returns the task to `for review`.
- A passed deadline blocks starting/uploading even if the scheduler has not yet updated the displayed database status. Already submitted work remains reviewable. Completed, cancelled, and for-review tasks are not overwritten by overdue jobs.
- Submission time is shown on each evidence entry; approved completion is separate. A trainee's upload never marks the task approved.
- Each submission creates an in-app notification for the supervisor. FCM push is queued after commit; a push outage cannot remove evidence or roll back the recorded submission.

## Deployment

Deploy backend and frontend together: starting a task now uses `POST /api/v1/task/tasks/{id}/start` (formerly GET).

From `backend`:

```sh
php artisan migrate
php artisan optimize:clear
php artisan queue:restart
```

The migration adds nullable `tasks.subtasks` JSON; existing tasks need no backfill. Continue running the configured queue worker and Laravel scheduler (`schedule:run` every minute, or `php artisan schedule:work` locally). The scheduler now also updates overdue tasks. Configure Firebase/device tokens for browser push; in-app notifications are stored independently. PHP/web-server upload limits must allow up to 30 MB plus multipart overhead per request.

For local development, run `composer serve` or `php artisan serve` from the `backend` directory. Both start at `http://127.0.0.1:8000` by default and use the same PHP upload limits as Docker. The local server keeps PHP startup warnings out of HTTP responses so Laravel can return JSON and CORS headers on upload errors.

The app downloads evidence through an authenticated JSON response and saves the file in the browser. This avoids handing an attachment response to download managers during an API request.

From `frontend/main`:

```sh
npm ci
npm run build
```

## Manual acceptance test

Use an active trainee assigned to a supervisor and department in the current training cycle. Create that supervisor's program/phase and a task for this trainee with a future deadline. Add a resource URL and two subtasks. Use a second trainee in the same team and one outside it for access checks.

1. **UC-TE#03:** As the assignee, open Training Program → phase → task. Confirm all details, resources, subtasks, and assigned status. Confirm that neither the teammate nor the outsider can list or open the task or download its evidence.
2. **UC-TE#04:** Click Start task. Confirm In progress and a recorded start time. Refresh: the state persists and Start is no longer offered.
3. **UC-TE#05:** Try a GIF, an oversized file, and four files at once. Each attempt must be rejected. Submit a PDF and a screenshot together. Confirm For review, a timestamped submission, authenticated download, and no duplicate upload action. Refresh and verify persistence.
4. **UC-TE#06:** As the supervisor, open the same task, download the evidence, and choose Request Revision with feedback. As the trainee, refresh and confirm the feedback and Changes requested status.
5. **UC-TE#16:** Upload corrected evidence using Resubmit corrected evidence. Confirm For review, two downloadable submissions, and the original feedback still present. As the supervisor, verify the new in-app notification and review the newest submission.
6. Approve the newest evidence using Evaluate Task. Confirm Completed and approved-completion time in the trainee view, with all history preserved and no start/upload controls.
7. Try another pending/in-progress task after its deadline. Starting and uploading must be blocked. A previously submitted task must remain reviewable after its deadline.
8. Repeat the UI checks in Arabic and English, including a phone-width viewport. Verify assignee-only visibility, collapsible phases, error/retry states, and authenticated downloads.

## Automated verification

```sh
# backend (test database is in-memory SQLite per phpunit.xml)
php artisan test --filter=TraineeTaskWorkflowTest
php artisan test

# frontend/main
npm test -- --run
npm run build
```

The task feature tests cover the full revision cycle, duplicate actions, deadline/active-status restrictions, team/cycle access, private evidence access, foreign-evidence review rejection, subtasks, durable notifications during a push failure, and overdue job safety. Browser smoke checks were also performed with mocked API responses for trainee and supervisor flows, downloads, refresh persistence, validation, and Arabic mobile rendering. Real FCM delivery requires testing with the deployment's configured credentials and registered devices.
