# Account and session lifecycle (A3)

The remediation plan groups SEC-004–006, SEC-010–011 and SEC-013 under A3.

## Rollout

1. Back up the database and retain the application encryption keys needed to read previous identities. Stop old application workers before the migration. Older code assumes only one trainer row per user.
2. Run `php artisan migrate --force`. Existing accounts receive a one-time activity baseline at migration. New accounts use their creation date until their first successful login or password setup. No historical activity dates are inferred.
3. Deploy the API and main frontend together, rebuild configuration and restart queue workers. Use a shared cache across API instances. Keep Laravel's scheduler running and check `php artisan schedule:list` for the hourly dormancy job.
4. Rollback refuses to erase saved identity history or retired trainer profiles. Use a reviewed forward migration once those exist.

## Login and recovery

- New passwords on activation, reset and change require at least 12 characters with a letter and number. The maximum is 72 bytes for bcrypt. A new password cannot equal the current one. Existing accounts retain their login credentials until a change or reset.
- Five incorrect passwords within a rolling 15-minute window lock the account for 15 minutes across clients. The user row is locked during the decision. A successful login clears the failure history. Attempts during the lock do not extend it. Session versions advance and push registrations are removed on lock. Valid recovery can clear the lock. An expired lock never restores a revoked JWT.
- Invalid logins, including locked and dormant accounts, use the same 401. Independent per-IP limits can still return 429. The audit stream records account locks as system denials without email or credential contents.

## Inactivity

- The 60-day rule is enabled by default in `config/accounts.php`. Check for an explicit `DISABLE_DORMANT_ACCOUNTS=false` override. The API rejects overdue access even before the next `php artisan accounts:disable-dormant` execution. The command retires credentials and marks dormant accounts inactive. Completed trainees follow the existing restricted exit-survey lifecycle.
- After verifying identity, an authorized operator can use `php artisan accounts:restore USER_ID` for a dormant account. The user must then request a fresh password reset. This command cannot undo supervisor retirement, dismissal or training completion.
- Session inactivity still uses `SESSION_LIFETIME` (120 minutes by default). Successful foreground reports extend only the current JWT. Tabs sharing it use its ID to share the acknowledged timestamp. Separate sessions remain independent. The server enforces the timeout even when the browser is suspended. Polling never counts as foreground activity. Existing JWTs without the new idle claim remain subject to server enforcement.

## HR changes

- Supervisor edits retain the prior name, email and phone as an encrypted snapshot with account, department, profile, actor and timestamp. Restrict access to this table and back it up with the database. Audit metadata contains IDs only. Email changes revoke old and new address tokens and require a new activation.
- A transfer revokes old JWTs, reset links and device registrations. Where historical records exist, the old profile is retired and a current profile is created in the destination department. Clients must use the ID returned by the update. Unreviewed assignments in operational programs return to pending for HR. Completed decisions, interviews and trainee records keep their original supervisor reference. Coordinate handover of ongoing training and interviews before transferring or retiring a supervisor. No replacement supervisor is selected automatically.
- DELETE retires the supervisor and preserves the identity, email reservation and historical relationships. The HR workflow refuses changes to self, training program administrators and accounts with other roles. It cannot reactivate a retired profile.
