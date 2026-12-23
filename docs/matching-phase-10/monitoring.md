# Cycle monitoring and HR checklist

Use with the [pilot runbook](../matching-phase-10.md). Only synthetic
rehearsal is in scope today. The checker reads aggregate JSON from standard
input. It has no application credentials, database access, outbound calls,
storage, scheduling or ability to pause a worker. It cannot authenticate
counts or detect a swapped applicant. The authorized operators must verify
each source and act on the result.

## HR shift card · English

- At handover check completed, pending, missing, OCR and failed CVs, open
  pairs, oldest case and available reviewer hours. Assign a reviewer and
  backup. Escalate an unstaffed queue or a missed deadline to the HR lead.
- Compare independent decisions first. Check each automatic exclusion,
  every case and exception, all unexpected non-placements and the approved
  sample in each language. Record actual review minutes. A review does
  not reserve a seat. HR makes the final decision.
- Stop publication immediately for an unexplained exclusion, unauthorized
  placement, disclosure, missing case, stale decision or inconsistent totals.
  Contact the rollout owner and operations through the approved channel.
  Keep evidence in the authorized view. Obtain both signatures before expansion.

## بطاقة مناوبة الموارد البشرية · العربية

- عند تسلّم المناوبة، تحقّق من أعداد السير الذاتية المكتملة والمعلّقة والمفقودة والتي تحتاج إلى تعرّف ضوئي على النص وتلك التي تعذّرت معالجتها. راجع حالات المطابقة المفتوحة وعمر أقدم حالة وساعات المراجعة المتاحة. حدّد المراجع والبديل وأبلغ مسؤول الموارد البشرية عند نقص التغطية أو تجاوز المهلة.
- قارن النتائج أولاً بقرارات مستقلة. افحص كل استبعاد آلي وكل حالة مراجعة واستثناء وكل عدم إسناد غير متوقع، وراجع العيّنة المعتمدة لكل لغة. سجّل وقت المراجعة الفعلي بالدقائق. الموافقة على الأهلية لا تحجز مقعداً. القرار النهائي للموارد البشرية.
- أوقف النشر فوراً عند استبعاد غير مبرّر أو إسناد غير مصرّح به أو كشف بيانات أو غياب حالة أو قرار مبني على بيانات قديمة أو تعارض في الأعداد. أبلغ مسؤول الإطلاق وفريق العمليات عبر القناة المعتمدة. احتفظ بالأدلّة ضمن نطاق الصلاحيات. يلزم توقيع الموارد البشرية والعمليات قبل التوسّع.

## Collect one consistent snapshot

At intake, on assessment, at each shift change, on any material change,
after every run and before publication, reconcile in the authorized cycle
view. Use the same cutoff throughout. Keep program, assessment and run
references, revisions, source checks, sampling plan and reviewer
attestations in a separate access-controlled record. Confirm fresh status
and matching pins. Repeat on drift. A failed, stale, queued or unavailable
response has no successful counts. Stop and investigate. Do not copy
applicant identifiers, terms, evidence or free text to the worksheet.

Use [synthetic.json](synthetic.json) as the exact field list. Start each
actual collection from verified sources. Never carry example values or
default incidents to false. Use null for whole sections not yet available
(`assessment`, `results`, `inspection`). Never substitute zero for unknown.

| Section | Independent sources and units |
| --- | --- |
| Intake | Count applications in Laravel's program-scoped `eligibleForMatching()` before filtering on CV. Partition once by absent storage reference or stored CV status using run readiness. Investigate unrecognized states. HR accounts for every missing, OCR and failed CV separately from solver non-placement. |
| Assessment | Check each completed application against every current position exactly once. Compare review overview counts with the latest completed assessment. Use original pair states and separately count approved, declined and actionable unresolved pairs. No score warning is a case. |
| Case integrity | Independently count rules needing review on original `needs_review` pairs as `expected_cases`. Compare fingerprints and rule indexes with current cases before entering `cases`. Count current approvals and declines as `decided_cases`. Open rules under declined pairs are `inactive_open_rules`. Other open rules are actionable. Count distinct affected applicants. Enter whole minutes since the oldest actionable case was created, or null when none. Recheck on reopen. |
| Trends | For each domain, count distinct completed applicants with `unresolved_major` or `unverified_keyword` in original rule evidence. Within authorized review, group recurring unknowns by domain and term, affected people and minutes. An unverified skill can also reflect insufficient evidence. Never export terms or auto-approve aliases. Count distinct currently decided applicants and those whose current approve/decline reverses a prior decision on the same case after reopening. Count position-specific exception applications by pair. |
| Results | Use a single completed run and its frozen review snapshot. Check exact eligible input membership, unique rows, original admission state, positions, seats, threshold, eligibility or current confirmed exception, matching lock actor, reason and freshness. Verify no qualifying free seat for a capacity reason. Check all run summary counts independently. Count confirmed exception locks and applied overrides separately. Reconcile assigned plus each of the three solver reasons. HR identifies unexpected non-placements among unassigned. |
| Language | HR uses one independently recorded document group per completed application, English, Arabic or bilingual. Never infer language from a name or UI setting. Count assigned and acceptable assignments against the sealed reference, ordinary assignments excluding override locks and the number inspected from that pool. Compare precision and placement coverage by group, with denominators. Compare like-for-like paired evidence separately for fairness. Hold claims if labels, groups or sample sizes are inadequate. |
| Performance | Operations captures elapsed milliseconds from enqueue through durable completion, peak worker and service RSS separately in MiB rounded up, effective PHP and container limits, queue wait, retries, failed jobs and timeouts. Keep stage breakdowns and p50, p95 and worst across runs in the restricted record. Stop for unapproved margin breaches or a stranded job. |
| Inspection | Count independent HR comparisons for every completed applicant, inspected automatic ineligible pairs with all failed rules, all rule cases, override locks plus position-specific exception uses, and unexpected unassigned results. Enter actual total reviewer minutes rounded up. Compare hours, oldest age and outstanding workload against staffed capacity. Never shrink the queue to meet a target. |
| Incidents | Require an explicit boolean for every trigger. On any trigger follow [stop and recover](../matching-phase-10.md#stop-and-recover) immediately, even when the worksheet is incomplete. |

## Run the arithmetic check

From `matching-service/` with the project environment active, rehearse with

```sh
python -m tools.pilot_cycle < ../docs/matching-phase-10/synthetic.json
```

For an approved collection use protected input and output in the authorized
environment. Do not send output to shared logs. Track each cycle separately.

| Output | Action |
| --- | --- |
| `await_*`, `resolve_reviews`, `finish_inspection` | Incomplete, exit 1. HR finishes reviews or inspections. Operations verifies any outstanding work. |
| `invalid_worksheet`, `unexpected_*`, `*_mismatch`, `pause_and_escalate` | Exit 1. Withhold results. Investigate collection errors and trigger immediate recovery for a safety event or unreconciled run. |
| `reconciled_requires_signoff` | Exit 0 means the supplied counts reconcile. Compare all private evidence to acceptance targets. Obtain the [exit record](../matching-phase-10.md#exit-record). This status cannot authorize a release. |

The synthetic example is deliberately below accuracy targets. The checker
withholds all metrics for fewer than five completed people and each rate
unless both numerator and complement reach five. It withholds the entire
language table if any group fails that rule. Null means suppressed or
undefined. Five is a conservative rehearsal setting subject to privacy
review. Keep exact counts, age, elapsed review effort and case-level
comparisons restricted. Before retaining any aggregate report, review
small cells, complementary totals and differencing across snapshots.
Withhold the entire report if identification remains possible. Apply
approved retention and deletion schedules to temporary worksheets.
