# Applicant reuse

In **HR → Applicants**, switch to **Previous Applicants**. The registration calendar allows one open intake at a time. The list identifies that intake and shows the latest application for each eligible identity. Choose **Create application** on the source row. The HR action names the destination and returns to the current list after creation.

- Recruitment can continue through training, so an earlier intake must have ended. Archived history counts. Submission time determines recency, with the application ID breaking ties. A final decision, negative non-cancelled recommendation, enrollment, previous training, competing recruitment or previous reuse anywhere in the history excludes the identity.
- Pending, assigned, qualified and scheduled candidates without completed interviews start at pending. The usual screening, interview and activation rules apply.
- For an interviewed applicant with a positive result, open **Applicant Details → Accept and choose supervisor**. The link identifies the original interview. HR can also reject from the table. After acceptance, reopen details to activate. Activation rechecks the interview and current supervisor, then enrolls the applicant in the destination department and program.
- An intake with a published form starts with all questions **Not Completed**. HR can use **Add answer** in details while recruitment is writable. Select the actual answer source and save. Entries are final. The existing answer row records the HR account, time and source. Missing questions have no rows. Custom questions are informational for reuse. Guest requirements are unchanged.
- HR reuses the shared profile and original document references. The source must have met the existing availability and previous-training filters. The new commitment is null. Matching cannot infer full-time availability. Contract signing remains separate. The new application starts with the source English score, including null. A confirmed replacement in the destination's English score import changes only the destination score. Assignments, answers and interview rows stay with their own applications.

## Upgrade

Use a backup and rehearse on an isolated copy. Pause application writers and workers throughout both migrations and the backend switch. MySQL may take metadata locks and commits DDL independently. Run one migration process from `backend` using `php artisan migrate:status`, then `php artisan migrate`, then `php artisan migrate:status`.

1. `2026_12_19_000001_create_applicant_identities` checks duplicate national IDs before DDL. Identical profile and document fields across distinct programs can share an identity. Conflicts stop the migration and report application IDs. Investigate those records before another attempt. The migration copies one profile per national ID, links each original application, enforces identity and program uniqueness, and then retires the old single-application index. Guest registration uses the unique identity index. Existing application fields remain historical snapshots.
2. `2026_12_19_000002_create_application_reassignments` adds a unique link per identity, enforces ownership of both applications and the optional interview, and extends the existing answer table for HR attribution. It creates no synthetic history.

Both migrations are forward-only. An old writer cannot create a valid application on this schema. If interrupted, keep writers paused and compare the migrations ledger with actual columns, indexes and keys before completing the upgrade. For a failed rehearsal, start from another isolated backup. Restoring global application uniqueness after reuse would lose history.

Before reopening writes, compare the pre-upgrade application and answer counts. The following checks should both return zero.

```sql
SELECT COUNT(*) AS missing_identity FROM applications a
LEFT JOIN applicant_identities i ON i.id = a.applicant_identity_id AND i.national_id_number = a.national_id_number
WHERE i.id IS NULL;

SELECT COUNT(*) AS repeated_intakes FROM (
  SELECT applicant_identity_id, training_program_id FROM applications
  GROUP BY applicant_identity_id, training_program_id HAVING COUNT(*) > 1
) AS duplicates;
```

## Laragon verification

Use Laragon's PHP 8.5 CLI with PDO SQLite, PDO MySQL and the extensions required by Composer, Composer 2, MySQL 8.4 and Node 24. Use PowerShell from the repository root in a clean checkout without a cached Laravel configuration. Keep existing application databases and private files separate. No reseeding is needed.

```powershell
git fetch origin feat/applicant-reuse
git switch feat/applicant-reuse
Set-Location backend
composer install
composer check-platform-reqs
$env:APP_ENV = 'testing'
$env:APP_KEY = 'base64:' + (php -r 'echo base64_encode(random_bytes(32));')
$env:JWT_SECRET = php -r 'echo bin2hex(random_bytes(64));'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = ''
php -d memory_limit=768M vendor/bin/phpunit --filter='ApplicantIdentityUpgradeTest|ApplicantReuseTest|ApplicationFormUpgradeTest'
```

For MySQL, use a **new empty** database ending in `_test` and a dedicated local non-root user with privileges only on that database. The example uses an existing local MySQL administrator to create both. Use a fresh name if either exists. Run this in the same PowerShell window. The populated upgrade test uses the empty database first and retains its fixtures, so it has its own database.

```powershell
$env:DB_CONNECTION = 'mysql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_SOCKET = ''
$env:DB_USERNAME = 'tms_reuse_runner'
$env:DB_PASSWORD = php -r 'echo bin2hex(random_bytes(24));'
mysql -h 127.0.0.1 -u root -p -e "CREATE DATABASE tms_reuse_test; CREATE DATABASE tms_upgrade_test; CREATE USER 'tms_reuse_runner'@'127.0.0.1' IDENTIFIED BY '$env:DB_PASSWORD'; GRANT ALL ON tms_reuse_test.* TO 'tms_reuse_runner'@'127.0.0.1'; GRANT ALL ON tms_upgrade_test.* TO 'tms_reuse_runner'@'127.0.0.1';"
if ($LASTEXITCODE) { throw 'Use fresh, isolated test names.' }
$env:TMS_ISOLATED_MYSQL_SERVER_UUID = mysql -h 127.0.0.1 -u root -p -Nse 'SELECT @@server_uuid'
$env:DB_DATABASE = 'tms_upgrade_test'
$env:TMS_ISOLATED_MYSQL_DATABASE = $env:DB_DATABASE
$env:APPLICATION_FORM_MYSQL_UPGRADE_DATABASE = $env:DB_DATABASE
php vendor/bin/phpunit --filter=ApplicationFormUpgradeTest
Remove-Item Env:APPLICATION_FORM_MYSQL_UPGRADE_DATABASE
$env:DB_DATABASE = 'tms_reuse_test'
$env:TMS_ISOLATED_MYSQL_DATABASE = $env:DB_DATABASE
php vendor/bin/phpunit --filter=ApplicantReuseTest
```

The two-connection race uses CLI PCNTL. Native Windows PHP skips it. On Linux with PCNTL and the same isolated MySQL settings, run `php vendor/bin/phpunit --filter=ApplicantReuseConcurrencyTest` last. It commits synthetic rows in the test database.

In a **new terminal** from the repository root, build both clients and run the Main tests. Use the development URL only after the builds.

```powershell
Set-Location frontend/guest
npm ci
npm run build
Set-Location ../main
npm ci
npm test -- --maxWorkers=3
npm run build
$env:VITE_API_URL = 'http://127.0.0.1:8000/api/v1'
npm run dev -- --host 127.0.0.1 --port 5173 --strictPort
```

For a manual walkthrough, use an isolated, sanitized local copy with synthetic accounts, a supervisor with a department, an ended intake and a visible registration-open intake with published questions. In a separate terminal, configure the local backend to use **only that copy**, its matching application key, local private files, local mail and isolated queues. Run the upgrade above, then `php artisan serve --host=127.0.0.1 --port=8000`. Sign in to `http://127.0.0.1:5173/hr/applicants?tab=list` as HR.

Exercise both paths above. Verify the source is unchanged in Historical Records, the identity disappears from Previous Applicants, and unanswered questions do not block admission. Add a single answer and check the warning count drops by one. Check the same actions at phone width in Arabic and English. Verify an attempted repeat and an attempt from a supervisor account fail. No new worker, secret, configuration switch or questionnaire policy is required.
