# Enterprise Analytics V2

The HR dashboard defaults to General Overview. The approved V2 order is filters, four KPI cards, the portfolio timeline, comparison and enrollment outcomes, then the program register. Program Overview shares the existing program selector and adds Overview, Recruitment, Training Performance, Departments, and Surveys & Certificates. Existing HR reports, historical record browsing, and certificate links remain available from the completed program context.

Executive Overview uses the same timeline and program analytics with a separate read-only access check. HR users with an Executive grant see it in the dashboard. Other explicitly granted users can open `/executive/dashboard` after signing in with their existing account.

## Executive grants

Set `EXECUTIVE_ANALYTICS_GRANTS` on the backend using the existing deployment secret or configuration system. The keys are internal user IDs. Values are non-empty lists of integer training program IDs, or the exact string `"all"` when an organization-wide grant is approved.

```dotenv
EXECUTIVE_ANALYTICS_GRANTS='{"42":[5,9],"78":"all"}'
```

The IDs above are illustrative. The default is an empty grant map. Malformed or empty entries grant no access. Apply the configuration, refresh Laravel's configuration cache if used, and reload persistent PHP workers. Remove a user from the map and repeat the deployment step to revoke the Executive grant. Existing HR and supervisor authorization remains independently enforced. The Executive endpoints expose scoped summaries and department/supervisor aggregates. No Executive endpoint edits records, issues certificates, or exports individual records.

## Data contracts

- Program filters use training start year and effective lifecycle phase. Drafts are excluded from the portfolio and Executive access. An administrative archive remains separate from the lifecycle phase.
- Portfolio metrics cover the full authorized filtered scope. The register and timeline/comparison have independent pages. When the timeline is paginated, comparison rows follow the timeline page.
- Timeline positions use ordinal calendar days. Registration and training end dates are inclusive. The admission interval is the gap between registration and training, and the completion marker uses the persisted lifecycle cutoff. Today's position comes from the server's Damascus date.
- Recruitment decisions describe current application outcomes. A pending activation figure counts accepted applications without an enrollment. Cancelled interviews are excluded.
- Enrollment statistics use the stored trainee status. Department and supervisor attribution comes from the trainee's stored enrollment keys. Missing assignments remain unattributed. Display names reflect the available organization records.
- Evaluation coverage is the ratio of active or completed trainees with a score to active or completed trainees in scope. Task completion excludes drafts and cancellations from its denominator. The task status chart uses recorded statuses. Absences count canonical records. Leave counts approved requests.
- Survey participation uses eligible recipient records and submitted responses. Executive and portfolio endpoints return aggregate counts only. Certificate progress uses the existing issuance roster, including ready, queued, generating, failed, and issued records. Zero denominators produce an unavailable percentage.

## Checks

Use the existing Laravel, Vitest, and Vite commands. `ExecutiveAnalyticsTest` covers the default denial, scoped portfolio and drill-down, and independence from HR authorization. `PortfolioTimeline.test.jsx` covers inclusive calendar intervals, row expansion, tooltip dismissal, and links. Before production rollout, use representative MySQL data and the intended deployment environment to benchmark filter, timeline, and department requests and verify PHP-worker configuration reload.
