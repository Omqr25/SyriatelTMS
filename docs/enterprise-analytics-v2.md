# Enterprise Analytics V2

The HR dashboard defaults to Portfolio Overview, which contains filters, four KPI cards, the Training Register timeline, program comparison, and enrollment outcomes.

Administrative Analytics at `/hr/dashboard?tab=analytics` combines the former program and executive views. One searchable program selector scopes program status and timeline, recruitment and admission, training performance, department and supervisor distribution, and surveys and certificates. Reports, historical records, and certificate links remain available from the historical program context. Legacy dashboard links resolve to the equivalent analytics scope.

The read-only analytics endpoints use the existing HR route middleware. The view refreshes from the source records every minute while visible and when the browser regains focus.

## Data contracts

- Portfolio filters use training start year and effective lifecycle phase. Drafts are excluded from Portfolio Overview and all-program analytics. HR can select a draft directly to review its planned schedule. An administrative archive remains separate from the lifecycle phase.
- Portfolio metrics cover the full authorized filtered scope. The register and timeline/comparison have independent pages. When the timeline is paginated, comparison rows follow the timeline page.
- Timeline positions use ordinal calendar days. Registration and training end dates are inclusive. The admission interval is the gap between registration and training, and the completion marker uses the persisted lifecycle cutoff. Today's position comes from the server's Damascus date.
- Recruitment decisions describe current application outcomes. A pending activation figure counts accepted applications without an enrollment. Cancelled interviews are excluded.
- Enrollment statistics use the stored trainee status. Department and supervisor attribution comes from the trainee's stored enrollment keys. Missing assignments remain unattributed. Display names reflect the available organization records.
- Evaluation coverage is the ratio of active or completed trainees with a score to active or completed trainees in scope. Task completion excludes drafts and cancellations from its denominator. The task status chart uses recorded statuses. Absences count canonical records. Leave counts approved requests.
- Survey participation uses eligible recipient records and submitted responses. Executive and portfolio endpoints return aggregate counts only. Certificate progress uses the existing issuance roster, including ready, queued, generating, failed, and issued records. Zero denominators produce an unavailable percentage.

## Checks

Use the existing Laravel, Vitest, and Vite commands. `ExecutiveAnalyticsTest` covers HR access, denial for guests and supervisors, portfolio pagination, and scoped analytics. `PortfolioTimeline.test.jsx` covers inclusive calendar intervals, row expansion, tooltip dismissal, and links. Before production rollout, use representative MySQL data and the intended deployment environment to benchmark filter, timeline, and department requests.
