# Local installation

## Prerequisites

Git, PHP 8.5 CLI (64-bit), Composer, MySQL, Node.js 24/npm (the documented local verification baseline), QPDF on PATH, and Python 3.11 or 3.12 for matching. Enable PHP PDO MySQL, mbstring, XML/DOM, GD, ZIP, curl, fileinfo, OpenSSL and other extensions required by Composer. Use `composer check-platform-reqs` to verify. On Windows use the same PHP executable and PATH in Laragon and terminal; restart terminals after changing PATH.

## Backend

Create an empty MySQL database and configure its name and credentials in the copied environment file. From the repository root:

```powershell
cd backend
Copy-Item .env.example .env
composer install
php artisan key:generate
php artisan jwt:secret
php artisan config:clear
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

On Linux use `cp .env.example .env`. Do not overwrite existing environment files or regenerate keys on an existing installation. Run the initial DatabaseSeeder only on a fresh local database; it creates a fixed-email account and is not safe to rerun blindly. The evaluation catalog migration automatically seeds the seven default criteria; no separate seeding command is needed. Never run migrate:fresh against retained data.

## Initial local HR account

DatabaseSeeder creates the Training Team user in local/development/testing environments with email `training_team@syriatel.test`. Its factory generates a random 40-character password outside testing; set your own before login. From backend:

```php
php artisan tinker
$user = App\Models\User::where('email', 'training_team@syriatel.test')->firstOrFail();
$user->password = Illuminate\Support\Facades\Hash::make('REPLACE_WITH_YOUR_LOCAL_PASSWORD');
$user->save();
exit
```

Replace the placeholder with a unique password satisfying the configured policy (default minimum 12 characters, uppercase, lowercase, digit and symbol). Use this only on a fresh local account, not as a production password-reset procedure. Avoid retaining the password in terminal history. Production seeding creates roles only; production HR provisioning requires an approved procedure.

## Frontends

Open separate terminals from the repository root. Copy each .env.example to .env, configure the API URL and public integration settings, then install and run:

```powershell
cd frontend/main
Copy-Item .env.example .env
npm ci
npm run dev -- --port 5173
```

```powershell
cd frontend/guest
Copy-Item .env.example .env
npm ci
npm run dev -- --port 5174
```

If a lockfile is absent, use npm install and review the resolved versions. Open the URLs printed by Vite. Configure Turnstile before testing public registration; see [guest deployment](../backend/docs/guest-turnstile.md).

## Background processes

Run each command in its own backend terminal:

```sh
php artisan queue:work --sleep=3 --tries=3 --timeout=60
php artisan schedule:work
php artisan certificates:work
php -d memory_limit=512M artisan queue:work applicant_exports --queue=applicant-exports-excel,applicant-exports --sleep=3 --tries=1 --timeout=900 --max-jobs=20
php artisan queue:work matching --queue=matching --sleep=3 --tries=3 --timeout=1800
```

Restart the export worker when it exits after its job limit. Start matching only after configuring the Python service and shared secret. Linux process supervision and PCNTL are recommended for production timeout enforcement.

## Matching service

From matching-service, create a Python virtual environment, activate it, copy .env.example to .env and generate a random shared secret (for example, `php -r 'echo bin2hex(random_bytes(32));'`) and configure INTERNAL_API_KEY to match Laravel's MATCHING_SERVICE_API_KEY. Do not retain the example key. Use the local model fallback unless external processing is approved.

```sh
python -m venv .venv
# Activate .venv using the command appropriate to your shell.
python -m pip install .
python -m uvicorn app.main:app --host 127.0.0.1 --port 8001
```

The initial model load may take time and require network access. Check /ready before starting matching jobs. See [matching runbook](../backend/docs/matching.md).

For Windows PowerShell, activate the Python environment with `.\.venv\Scripts\Activate.ps1`; on Linux use `source .venv/bin/activate`. If activation is restricted, invoke the virtual environment's Python executable directly.

## Initial verification

Check PHP and QPDF versions, composer platform requirements, migration status, scheduler list, API /up, both portals, HR login, and matching /ready. Test mail, public registration, exports and certificates with synthetic data. These instructions require an actual clean-install verification before release acceptance.
