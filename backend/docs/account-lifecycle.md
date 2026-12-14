# Account and session lifecycle (A3)

The remediation plan groups SEC-004–006, SEC-010–011 and SEC-013 under A3.

## Rollout

1. Back up the database and retain the application encryption keys needed to read previous identities. Stop old application workers before the migration. Older code assumes only one trainer row per user.
2. Run `php artisan migrate --force`. Review accounts older than the configured cutoff before rollout. The migration uses the latest successful login for each user in the security audit log. It leaves unknown login dates null, so existing accounts created at least 60 days ago without a recorded login will be blocked immediately. Check access for administrators too. Where available, import verified successful login dates before enabling the cutoff. Keep the application encryption keys available to read saved password hashes.
3. Deploy the API and main frontend together, rebuild configuration and restart queue workers. Use a shared cache across API instances. Keep Laravel's scheduler running and check `php artisan schedule:list` for the hourly dormancy job.
4. Rollback refuses to erase saved identity history or retired trainer profiles. Use a reviewed forward migration once those exist.

## Configuration

Laravel reads these environment settings in `config/auth.php` under `auth.accounts`. Rebuild the configuration cache and restart long-running workers after changing them.

| Setting | Default | Use |
| --- | --- | --- |
| `DISABLE_DORMANT_ACCOUNTS` | true | Enable blocking and scheduled deactivation |
| `AUTH_INACTIVITY_DAYS` | 60 | Time since login or creation |
| `AUTH_PASSWORD_MIN` | 12 | Minimum password length in characters |
| `AUTH_PASSWORD_HISTORY` | 5 | Previous hashes to keep in addition to the current password |
| `AUTH_LOGIN_ATTEMPTS` | 5 | Failed logins before lockout |
| `AUTH_LOGIN_WINDOW_MINUTES` | 15 | Rolling failure window |
| `AUTH_LOCK_MINUTES` | 15 | Lock duration |
| `SESSION_LIFETIME` | 120 | Interactive idle timeout in minutes, configured in `config/session.php` |

Use positive integers for numeric settings. Keep the password minimum within the bcrypt limit. The main frontend reads the minimum from the public `GET /api/v1/auth/password-policy` endpoint and defaults to 12 if unavailable. The backend always enforces its configured minimum.

## Login and recovery

- New passwords on activation, reset and change require at least 12 characters with uppercase and lowercase letters, a number and a symbol. The maximum is 72 bytes for bcrypt. The current password and previous five passwords are excluded by default. Previous hashes are encrypted and omitted from user responses. History begins when a password is replaced or cleared after deployment. Existing accounts retain their login credentials until a change or reset.
- Five incorrect passwords within a rolling 15-minute window lock the account for 15 minutes across clients. The user row is locked during the decision. A successful login clears the failure history. Attempts during the lock do not extend it. Session versions advance and push registrations are removed on lock. Valid recovery can clear the lock. An expired lock never restores a revoked JWT.
- The first five denials return the same 401 for every account state. Further denials for that IP and normalized email return 429 with Retry-After for the remaining window, including missing accounts. Other clients still face the database account lock but receive the generic 401 until they reach their own threshold. Independent per-IP limits can also return 429. Use a shared cache supporting atomic locks. The audit stream records account locks as system denials without email or credential contents.

## Inactivity

- The 60-day rule is enabled by default in `config/auth.php`. The cutoff uses `last_login_at` or, when absent, `created_at`. Polling, foreground reports and password changes never move the login date. Check for an explicit `DISABLE_DORMANT_ACCOUNTS=false` override. The API rejects overdue access even before the next `php artisan accounts:disable-dormant` execution. The command retires credentials and marks dormant accounts inactive. Completed trainees follow the existing restricted exit-survey lifecycle.
- After verifying identity, an authorized operator can use `php artisan accounts:restore USER_ID` for a locked or dormant account. This clears the lock, invalidates sessions and outstanding reset links, removes the password and forces a fresh password setup. The user must request a new reset link. Restoration grants one inactivity window to finish recovery. The first successful login clears that grace period. This command cannot undo supervisor retirement, dismissal or training completion.
- Session inactivity still uses `SESSION_LIFETIME` (120 minutes by default). Successful foreground reports extend only the current JWT. Tabs sharing it use its ID to share the acknowledged timestamp. Separate sessions remain independent. The server enforces the timeout even when the browser is suspended. Polling never counts as foreground activity. Survey-only tokens allow trainee survey routes and logout only. The frontend does not report activity for those tokens. Existing JWTs without the new idle claim remain subject to server enforcement.

## HR changes

- Supervisor edits retain the prior name, email and phone as an encrypted snapshot with account, department, profile, actor and timestamp. Restrict access to this table and back it up with the database. Audit metadata contains IDs only. Email changes revoke old and new address tokens and require a new activation.
- A transfer revokes old JWTs, reset links and device registrations. Where historical records exist, the old profile is retired and a current profile is created in the destination department. Clients must use the ID returned by the update. Unreviewed assignments in operational programs return to pending for HR. Completed decisions, interviews and trainee records keep their original supervisor reference. Coordinate handover of ongoing training and interviews before transferring or retiring a supervisor. No replacement supervisor is selected automatically.
- DELETE retires the supervisor and preserves the identity, email reservation and historical relationships. The HR workflow refuses changes to self, training program administrators and accounts with other roles. It cannot reactivate a retired profile.
