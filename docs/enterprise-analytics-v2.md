# Enterprise Analytics V2

The HR dashboard defaults to General Overview. The approved V2 order is filters, four KPI cards, the portfolio timeline, comparison and enrollment outcomes, then the program register. Program Overview shares the existing program selector and adds Overview, Recruitment, Training Performance, Departments, and Surveys & Certificates. Existing HR reports, historical record browsing, and certificate links remain available from the completed program context.

Executive Overview is an HR dashboard tab at `/hr/dashboard?tab=executive`. Existing HR authentication grants access automatically. The tab shows organization-wide training metrics by default and supports filtering to a specific program. Its read-only endpoints expose summaries and department and supervisor aggregates under the existing HR route middleware.

## Data contracts

- Program filters use training start year and effective lifecycle phase. Drafts are excluded from the portfolio and Executive access. An administrative archive remains separate from the lifecycle phase.
- Portfolio metrics cover the full authorized filtered scope. The register and timeline/comparison have independent pages. When the timeline is paginated, comparison rows follow the timeline page.
- Timeline positions use ordinal calendar days. Registration and training end dates are inclusive. The admission interval is the gap between registration and training, and the completion marker uses the persisted lifecycle cutoff. Today's position comes from the server's Damascus date.
- Recruitment decisions describe current application outcomes. A pending activation figure counts accepted applications without an enrollment. Cancelled interviews are excluded.
- Enrollment statistics use the stored trainee status. Department and supervisor attribution comes from the trainee's stored enrollment keys. Missing assignments remain unattributed. Display names reflect the available organization records.
- Evaluation coverage is the ratio of active or completed trainees with a score to active or completed trainees in scope. Task completion excludes drafts and cancellations from its denominator. The task status chart uses recorded statuses. Absences count canonical records. Leave counts approved requests.
- Survey participation uses eligible recipient records and submitted responses. Executive and portfolio endpoints return aggregate counts only. Certificate progress uses the existing issuance roster, including ready, queued, generating, failed, and issued records. Zero denominators produce an unavailable percentage.

## Checks

Use the existing Laravel, Vitest, and Vite commands. `ExecutiveAnalyticsTest` covers HR access, denial for guests and supervisors, and filtering of portfolio and department metrics. `PortfolioTimeline.test.jsx` covers inclusive calendar intervals, row expansion, tooltip dismissal, and links. Before production rollout, use representative MySQL data and the intended deployment environment to benchmark filter, timeline, and department requests.
