# Training program workspaces

The HR dashboard defaults to General Overview. Program Overview opens a specific training program by URL, displays the Damascus lifecycle state, and uses that program's records. An unavailable program requires a new selection. The operational pages for Applicants, Admissions, Trainees and Content share this context. Organization, gallery and global metrics remain independent.

Program status keeps the existing distinction between registration and training. A completed program remains read-only after restore. Archived and completed programs can be opened from Training Programs for historical browsing. HR can still use the existing report, survey export, applicant export and certificate workflows.

## Isolation and cutoff

- Mutating services obtain the owning program from the record. A selected context can narrow a request, and the existing role and ownership policies still apply.
- Applicant decisions, interviews, imports and matching recheck the owning program. The existing registration-closed recruitment gap remains operational.
- Dismissal, tasks, evaluation, absence and leave writes honor the program cutoff. Evaluations retain their dedicated seven-day post-training grace period; see [evaluation lifecycle](../backend/docs/evaluation-lifecycle.md).
- Announcements target eligible trainees in one program. The migration only links a legacy announcement when all existing recipients resolve to one cohort. Unverified announcements remain in publisher history as read-only.
- Survey publication, responses and reminders stop at the training cutoff. The completion job closes published surveys, cancels scheduled ones and preserves participation rows. A named survey records the department at enrollment for historical summary filters. Anonymous surveys expose neither a department filter nor respondent identity.
- Existing certificate authorization and retry behavior remain in place. The workspace links to the certificate archive and reporting pages.

## Dashboard definitions

Filters select programs by training start date and lifecycle phase. Applications count application rows, while unique applicants count distinct national IDs. Accepted includes applications in accepted, activated, completed and dismissed states. Interview counts exclude cancellations and consider a saved evaluation a conducted interview. The submission-month chart groups by submission date and shows the applicant's current recorded outcome.

Completion divides completed enrollments by all enrollments in completed programs. Survey participation divides submitted invitations by eligible invitations, excluding explicitly excluded recipients. The dashboard distinguishes absence days from approved leave requests. Rates without an eligible denominator show a dash.

Returning-person enrollment still uses the existing single-enrollment identity rules. The migrations retain existing associations and do not infer missing legacy department snapshots from current profiles. Survey exports remain CSV and XLSX.

## Deployment

Follow the [lifecycle migration and worker restart instructions](training-program-lifecycle.md#migration-and-deployment). Review the legacy announcement ownership report in the existing publisher history after migration. Keep the queue workers and scheduler running so overdue work and missed completion transitions are reconciled.
