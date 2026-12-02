# SyriatelTMS — Survey Service Architecture & Implementation Blueprint

> [!NOTE]
> **Document Purpose & Implementation Readiness**
> This blueprint specifies the **Survey Service** for **SyriatelTMS** (`backend` Laravel 13 + MySQL/SQLite, `frontend/main` React + Vite, `InboxPublisher` + Firebase FCM outbox, and Laravel Scheduler/Queue workers). It contains **zero implementation code** by design—providing complete visual diagrams, operational flows, relational schema contracts, REST API specifications, concurrency invariants, and architectural recommendations so the entire feature can be implemented end-to-end without ambiguity.

---

## 1. Executive Summary & Existing System Alignment

The Survey Service enables **HR (`UserRole::TRAINING_TEAM`)** to author, clone, schedule, and broadcast dynamic surveys to trainees enrolled in a **specific `TrainingProgram` (intake/cohort)** at any point in the training lifecycle, with configurable open windows in **hours or days**, **immediate announcement + push delivery**, **daily automated reminders until submission**, **trainee response drafts**, and **form history reuse with full editing**.

### Integration Anchors in SyriatelTMS

| Existing Subsystem | Existing Component / Pattern | How the Survey Service Integrates |
| :--- | :--- | :--- |
| **Intake & Cohort Roster** | `TrainingProgram`, `Application`, `Trainee`, `User` | Targets trainees linked via `trainees.application_id -> applications.training_program_id`, filtering active trainees/users (and optionally completed trainees). |
| **Dynamic Form Engine** | `ApplicationForm`, `FormQuestion`, `QuestionOption`, `FormQuestionType` | Adopts the exact 4 question types (`text`, `number`, `single_choice`, `multiple_choice`), `DECIMAL(12,4)` numeric bounds, ordered options, optimistic `revision` checks, and post-publish structural freeze. |
| **Announcements** | `Announcement`, `AnnouncementAudience`, `AnnoncementService` | Extends `announcements` with optional `training_program_id` and `survey_id` so newly opened surveys publish a cohort-scoped announcement with an interactive deep-link CTA in `/trainee/announcements`. |
| **Inbox & Push Delivery** | `InboxPublisher`, `InboxPushDelivery`, `notification_deliveries`, `NotificationsPage.jsx` | Emits transactional inbox events (`survey_published`, `survey_reminder`, `survey_closing_soon`) with deterministic `event_key` deduplication, FCM push delivery, and 30-second client polling. |
| **Background Workers** | `routes/console.php`, `start-worker.sh scheduler`, `start-worker.sh queue` | Adds `surveys:lifecycle` (1-minute schedule) and `surveys:send-reminders` (15-minute schedule) with `withoutOverlapping()` and `Asia/Damascus` business-time discipline. |
| **Frontend Modularity** | `frontend/main/src/features/*`, `roles/hr/index.jsx`, `roles/trainee/index.jsx` | Implemented as a self-contained feature module (`src/features/surveys/`) supporting bilingual EN/AR and RTL/LTR layouts. |

---

## 2. System Context & Component Architecture

The following architecture diagram illustrates how HR, Trainees, Backend Services, Relational Storage, Scheduled Jobs, and Push Delivery collaborate inside SyriatelTMS.

```mermaid
flowchart LR
    subgraph Clients["Frontend Portals - React and Vite"]
        HRUI["HR Portal (/hr/surveys): Builder, History Picker, Analytics"]
        TRUI["Trainee Portal (/trainee/surveys): Draft Editor, Submit, Announcements"]
        SW["Firebase Service Worker and 30s Inbox Poller"]
    end

    subgraph API["Laravel 13 API Layer (/api/v1)"]
        Auth["Auth and Role Middleware - HR / TRAINEE"]
        HRCtrl["HrSurveyController - CRUD, Clone, Publish, Analytics"]
        TRCtrl["TraineeSurveyController - View, Save Draft, Submit"]
        Services["Survey Domain Services - Lifecycle, Form, Response, Analytics"]
    end

    subgraph Async["Scheduler and Queue Workers"]
        Sched["Laravel Scheduler - Lifecycle 1m and Reminders 15m"]
        ReminderSvc["SurveyReminderService - 24h and Closing-Soon Evaluator"]
        PushJob["DeliverInboxPush Queue Worker"]
    end

    subgraph Shared["Existing Notification and Announcement Core"]
        AnnSvc["Announcement Module - announcements and audiences"]
        Inbox["InboxPublisher - notifications, notifieds, outbox"]
        FCM["Firebase Cloud Messaging"]
    end

    subgraph DB["MySQL / SQLite Database"]
        SurveyDB["Survey Tables - surveys, questions, options, recipients, responses, answers, reminder_logs"]
        CoreDB["Core Tables - training_programs, trainees, applications, users"]
    end

    HRUI --> Auth
    TRUI --> Auth
    Auth --> HRCtrl
    Auth --> TRCtrl
    HRCtrl --> Services
    TRCtrl --> Services

    Services --> SurveyDB
    Services --> CoreDB
    Services --> AnnSvc
    Services --> Inbox

    Sched --> Services
    Sched --> ReminderSvc
    ReminderSvc --> SurveyDB
    ReminderSvc --> CoreDB
    ReminderSvc --> Inbox

    Inbox --> PushJob
    PushJob --> FCM
    FCM --> SW
    SW --> TRUI
```

---

## 3. Survey Lifecycle State Machine

A survey moves through strict, server-enforced states. Read/write endpoints evaluate time boundaries authoritatively (`now() >= opens_at`, `now() >= closes_at`) under row locks rather than relying solely on scheduler lag.

```mermaid
stateDiagram-v2
    [*] --> DRAFT : HR creates blank survey or clones previous form

    DRAFT --> DRAFT : Edit metadata, duration, target intake, questions, options
    DRAFT --> OPEN : Publish Now (opens_at = now, freezes form, creates recipients & announcement)
    DRAFT --> SCHEDULED : Publish Scheduled (opens_at in future, freezes form)
    DRAFT --> [*] : Delete Draft (zero responses exist)

    SCHEDULED --> DRAFT : Unpublish / Revert to Draft (before opens_at)
    SCHEDULED --> OPEN : Scheduler or Manual Open Now (now >= opens_at, fires announcement + push)
    SCHEDULED --> ARCHIVED : Cancel Scheduled Survey

    OPEN --> OPEN : Trainee Save Draft / Submit / HR Extend Deadline
    OPEN --> CLOSED : Auto-Expire (now >= closes_at) or HR Close Early

    CLOSED --> ARCHIVED : HR Archives Survey (hidden from active list, stays in History & Analytics)
    CLOSED --> CLOSED : Read-only Analytics, CSV/XLSX Export, Clone to New Draft
    ARCHIVED --> ARCHIVED : Read-only Analytics & Clone to New Draft
```

### State Invariants & Guard Matrix

| State | Form Questions Editable? | Trainee Access | Announcements & Daily Reminders | Allowed Transitions |
| :--- | :--- | :--- | :--- | :--- |
| **`DRAFT`** | Yes (optimistic `revision` guard) | Hidden (`404` / not visible) | None | Edit, Delete, Publish Now (`OPEN`), Publish Scheduled (`SCHEDULED`) |
| **`SCHEDULED`** | No (frozen at publish) | Hidden until `opens_at` | Queued until `opens_at` triggers `OPEN` | Revert to `DRAFT`, Open Now (`OPEN`), Cancel (`ARCHIVED`) |
| **`OPEN`** | **Locked / Immutable** | View, Save Draft, Submit once | Immediate announcement at open; daily reminders to `pending` & `draft` | Extend `closes_at`, Close Early (`CLOSED`), Auto-Expire (`CLOSED`) |
| **`CLOSED`** | **Locked / Immutable** | Read-only status (and own submitted confirmation) | **Stopped permanently** | View Analytics, Export, Clone to new `DRAFT`, Archive (`ARCHIVED`) |
| **`ARCHIVED`** | **Locked / Immutable** | Read-only or hidden per archive policy | **Stopped permanently** | View Analytics, Clone to new `DRAFT` |

---

## 4. Relational Data Model (Entity-Relationship Diagram)

The schema follows SyriatelTMS's existing composite foreign-key discipline (seen in `application_answers` and `answer_options`) to guarantee at the **database level** that answers cannot reference questions from a different survey, and selected options cannot belong to a different question.

```mermaid
erDiagram
    TRAINING_PROGRAMS ||--o{ SURVEYS : targets
    SURVEYS ||--o{ SURVEYS : cloned_from
    SURVEYS ||--o{ SURVEY_QUESTIONS : contains
    SURVEY_QUESTIONS ||--o{ SURVEY_QUESTION_OPTIONS : offers
    SURVEYS ||--o{ SURVEY_RECIPIENTS : invites
    TRAINEES ||--o{ SURVEY_RECIPIENTS : enrolled_as
    SURVEYS ||--o{ SURVEY_RESPONSES : collects
    TRAINEES ||--o{ SURVEY_RESPONSES : owns_draft_or_response
    SURVEY_RESPONSES ||--o{ SURVEY_ANSWERS : includes
    SURVEY_QUESTIONS ||--o{ SURVEY_ANSWERS : answers
    SURVEY_ANSWERS ||--o{ SURVEY_ANSWER_OPTIONS : selects
    SURVEY_QUESTION_OPTIONS ||--o{ SURVEY_ANSWER_OPTIONS : chosen_option
    SURVEY_RECIPIENTS ||--o{ SURVEY_REMINDER_LOGS : tracks_reminders
    SURVEYS ||--o| ANNOUNCEMENTS : publishes_announcement
    NOTIFICATIONS ||--o{ SURVEY_REMINDER_LOGS : logs_push

    SURVEYS {
        bigint id PK
        bigint training_program_id FK
        bigint source_survey_id FK
        bigint created_by FK
        string title
        text description
        string status
        boolean is_anonymous
        boolean include_completed_trainees
        boolean include_late_joiners
        int duration_value
        string duration_unit
        timestamp opens_at
        timestamp closes_at
        timestamp published_at
        timestamp closed_early_at
        timestamp closing_reminder_sent_at
        bigint revision
    }

    SURVEY_QUESTIONS {
        bigint id PK
        bigint survey_id FK
        bigint origin_question_id FK
        string prompt
        string helper_text
        string type
        boolean required
        int display_order
        decimal min_value
        decimal max_value
        int max_length
        string ui_variant
    }

    SURVEY_QUESTION_OPTIONS {
        bigint id PK
        bigint survey_question_id FK
        string label
        int display_order
    }

    SURVEY_RECIPIENTS {
        bigint id PK
        bigint survey_id FK
        bigint trainee_id FK
        bigint user_id FK
        string participation_status
        timestamp enrolled_at
        timestamp draft_started_at
        timestamp submitted_at
        timestamp last_reminded_at
        int reminder_count
        timestamp excluded_at
    }

    SURVEY_RESPONSES {
        bigint id PK
        bigint survey_id FK
        bigint trainee_id FK
        string status
        bigint revision
        timestamp last_saved_at
        timestamp submitted_at
    }

    SURVEY_ANSWERS {
        bigint id PK
        bigint survey_response_id FK
        bigint survey_question_id FK
        bigint survey_id FK
        text text_value
        decimal numeric_value
    }

    SURVEY_ANSWER_OPTIONS {
        bigint survey_answer_id PK
        bigint survey_question_option_id PK
        bigint survey_question_id FK
    }

    SURVEY_REMINDER_LOGS {
        bigint id PK
        bigint survey_id FK
        bigint survey_recipient_id FK
        string reminder_type
        string period_key
        bigint notification_id FK
        timestamp sent_at
    }
```

### Key Schema & Integrity Details

1. **Composite Foreign Keys (MySQL + SQLite Parity)**:
   - `survey_questions` has unique key `(id, survey_id)`.
   - `survey_question_options` has unique key `(id, survey_question_id)`.
   - `survey_responses` has unique key `(id, survey_id)`.
   - `survey_answers` holds `(survey_response_id, survey_id)` FK -> `survey_responses(id, survey_id)` (cascade delete) and `(survey_question_id, survey_id)` FK -> `survey_questions(id, survey_id)` (restrict delete), plus unique `(survey_response_id, survey_question_id)`.
   - `survey_answer_options` holds composite FKs on `(survey_answer_id, survey_question_id)` and `(survey_question_option_id, survey_question_id)`.
2. **True Anonymity vs Participation Separation**:
   - `survey_recipients` ALWAYS retains `(survey_id, trainee_id, user_id, participation_status, submitted_at)` so daily reminders stop immediately on submission and completion rate KPIs remain 100% accurate.
   - `survey_responses` holds `trainee_id` while `status = 'draft'` (so the trainee can resume their personal draft).
   - When `is_anonymous = true` and the trainee clicks **Submit**, the transaction atomically sets `survey_responses.trainee_id = NULL` while marking `survey_recipients.participation_status = 'submitted'`. Because SQL `UNIQUE (survey_id, trainee_id)` allows multiple `NULL` rows, historical anonymous responses remain permanently detached from trainee identity while still preventing duplicate drafts or double submissions!
3. **Clone Lineage Without Shared Mutability**:
   - Reusing an old form sets `surveys.source_survey_id` and `survey_questions.origin_question_id`, while creating **brand-new rows** in `survey_questions` and `survey_question_options`. Editing the cloned draft NEVER mutates historical surveys or past answers.
4. **Announcements Integration (`announcements` table)**:
   - Add nullable `training_program_id` (FK -> `training_programs.id`) and nullable unique `survey_id` (FK -> `surveys.id`) to `announcements`.
   - Survey-created announcements appear seamlessly in `/trainee/announcements` and show a live action button linking to `/trainee/surveys/{survey_id}`.

---

## 5. Core Operational Workflows (Sequence & Activity Diagrams)

### Workflow A: HR Creates or Reuses a Previous Form, Edits, & Publishes

```mermaid
sequenceDiagram
    actor HR as HR Manager
    participant UI as HR Survey Builder UI
    participant API as HrSurveyController & Services
    participant DB as MySQL Database
    participant Ann as Announcement & InboxPublisher
    participant Push as DeliverInboxPush & FCM

    alt Option 1: Reuse Previous Survey
        HR->>UI: Open Previous Forms Library (Filter: Same Program / All Programs)
        UI->>API: GET /api/v1/hr/surveys/history
        API-->>UI: Historical surveys list + question counts
        HR->>UI: Preview form & click "Reuse and Edit"
        UI->>API: POST /api/v1/hr/surveys/{sourceId}/clone
        API->>DB: Transaction: Deep-copy survey, questions, options into new DRAFT
        DB-->>API: New draft survey + revision=1
        API-->>UI: Load cloned draft into Form Builder
    else Option 2: Create Blank Survey
        HR->>UI: Click "New Survey"
        UI->>API: POST /api/v1/hr/surveys (training_program_id, title, duration)
        API->>DB: Insert DRAFT survey
        DB-->>API: Draft survey + revision=1
    end

    loop Iterative Authoring
        HR->>UI: Add/edit/reorder questions (text, number, single/multiple choice) & options
        HR->>UI: Set open duration (hours or days) & target Training Program
        UI->>API: PUT /api/v1/hr/surveys/{id} (expected_revision, questions[])
        API->>DB: Lock survey -> verify DRAFT & revision -> replace questions/options -> revision++
        DB-->>API: Updated draft + live eligible trainee count preview
        API-->>UI: Return saved draft + preview count
    end

    HR->>UI: Click "Publish & Send Now"
    UI->>API: POST /api/v1/hr/surveys/{id}/publish (expected_revision, start_mode="now")
    API->>DB: Begin Transaction (lock program & survey)
    API->>DB: Validate >=1 question, choice options >=2, duration valid, eligible trainees > 0
    API->>DB: Set status=OPEN, published_at=now, opens_at=now, closes_at=now+duration
    API->>DB: Bulk insert survey_recipients (participation_status='pending')
    API->>Ann: Create Announcement (survey_id, training_program_id) + announcement_audiences
    API->>Ann: InboxPublisher.publish(type="survey_published", eventId=survey.id, metadata)
    DB-->>API: Commit Transaction
    API->>Push: afterCommit: Dispatch DeliverInboxPush jobs
    Push-->>HR: Trainees receive immediate announcement + push notification
    API-->>UI: 200 OK (Survey OPEN, recipient_count)
```

### Workflow B: Trainee Draft Save, Think Period, & Final Submission

```mermaid
sequenceDiagram
    actor TR as Trainee
    participant Push as Notification / Announcement / Surveys UI
    participant API as TraineeSurveyController & ResponseService
    participant DB as MySQL Database

    TR->>Push: Tap push notification, announcement CTA, or Surveys nav item
    Push->>API: GET /api/v1/trainee/surveys/{id}
    API->>DB: Verify survey_recipients row & active status; check live deadline
    DB-->>API: Frozen questions/options + existing draft answers (if any)
    API-->>Push: Render form with countdown timer & saved draft values

    Note over TR,Push: Trainee answers partial questions, wants time to think about Q3
    TR->>Push: Click "Save Draft" (or auto-save debounce triggers)
    Push->>API: PUT /api/v1/trainee/surveys/{id}/draft (expected_revision, partial answers[])
    API->>DB: Transaction: Lock survey & response
    API->>DB: Check survey OPEN & now < closes_at & not submitted
    API->>DB: Validate answer shapes/types ONLY (skip required-field check)
    API->>DB: Upsert survey_responses (status='draft', revision++) + answers
    API->>DB: Update survey_recipients (participation_status='draft', draft_started_at)
    DB-->>API: Commit
    API-->>Push: 200 OK (last_saved_at, new_revision) — Daily reminders remain ACTIVE

    Note over TR,Push: Hours or next day later, trainee returns
    TR->>Push: Open survey -> Draft restored -> Complete remaining required questions
    TR->>Push: Click "Submit Survey"
    Push->>API: POST /api/v1/trainee/surveys/{id}/submit (expected_revision, full answers[])
    API->>DB: Transaction: Lock survey & response
    API->>DB: Check survey OPEN & now < closes_at & not already submitted
    API->>DB: Run STRICT validation (all required answered, numeric bounds, choice counts)
    API->>DB: Persist final answers; set response status='submitted', submitted_at=now
    alt is_anonymous = true
        API->>DB: Set survey_responses.trainee_id = NULL (detach identity)
    end
    API->>DB: Update survey_recipients (participation_status='submitted', submitted_at=now)
    DB-->>API: Commit
    API-->>Push: 200 OK (Read-only confirmation) — Daily reminders HALTED immediately
```

### Workflow C: Background Lifecycle & Daily Reminder Pipeline

```mermaid
flowchart TD
    Tick["Scheduler Tick - Lifecycle 1m and Reminders 15m"] --> Lock1["Batch 1: SCHEDULED Surveys where opens_at <= now"]
    Lock1 --> Promote["Under DB Lock: Resolve Eligible Trainees, Set status = OPEN, Insert survey_recipients, Publish Announcement and Push"]
    Promote --> Lock2["Batch 2: OPEN Surveys where closes_at <= now"]
    Lock2 --> Expire["Under DB Lock: Set status = CLOSED and preserve drafts as unsubmitted"]

    Expire --> Scan["Scan OPEN Surveys where now < closes_at"]
    Scan --> CheckDaily{"Elapsed >= 24h since opens_at and daily slot due?"}

    CheckDaily -->|Yes| FilterDaily["Select recipients: status in pending or draft, excluded_at IS NULL, active Trainee and User, last_reminded_at <= now - 24h"]
    FilterDaily --> MarkIneligible["Deactivated or Fired Trainee: set excluded_at and skip"]
    FilterDaily --> SplitGroup["Split Group A - Not Started vs Group B - Draft Saved"]
    SplitGroup --> Idemp["Insert survey_reminder_logs unique by recipient, daily, day_N"]
    Idemp --> PubDaily["Call InboxPublisher.publish and increment reminder_count"]

    CheckDaily -->|No| CheckClose{"Closing Soon enabled and <= 2h remaining?"}
    PubDaily --> CheckClose

    CheckClose -->|Yes| FilterClose["Select remaining pending or draft recipients not reminded in last 2h"]
    FilterClose --> PubClose["Log closing_soon, publish urgent closing reminder, set closing_reminder_sent_at"]
    CheckClose -->|No| End["Wait for next scheduler tick"]
    PubClose --> End
```

---

## 6. Dynamic Question Engine & Validation Specification

Reuses the exact core schema and decimal discipline from `ApplicationFormService` and `ApplicationAnswerService`, enhanced for long-form feedback and rich visual presets.

| Question Type (`FormQuestionType`) | Stored Answer Columns | Builder Configuration | Draft Save Validation (`PUT /draft`) | Final Submit Validation (`POST /submit`) |
| :--- | :--- | :--- | :--- | :--- |
| **`text`** | `survey_answers.text_value` | `prompt`, `helper_text`, `required`, `max_length` (default `500`, max `2000`) | Must be string if provided; trimmed length `<= max_length`; **blank allowed even if required** | If `required`, trimmed non-empty string required; length `<= max_length` |
| **`number`** | `survey_answers.numeric_value` (`DECIMAL(12,4)`) | `prompt`, `required`, `min_value`, `max_value`, optional `ui_variant` (`input`, `rating_5`, `rating_10`) | Must match signed decimal format `(max 8 whole, 4 fractional)` and respect `min_value` / `max_value` if non-empty; **blank allowed** | If `required`, value required; must match `DECIMAL(12,4)` regex & inclusive `[min_value, max_value]` bounds |
| **`single_choice`** | `survey_answer_options` (1 row) | `prompt`, `required`, ordered `options[]` (`>= 2` options at publish), `ui_variant` (`radio`, `select`) | Array of 0 or 1 valid `option_id` belonging to this question; **empty array allowed** | If `required`, array length MUST equal `1`; if optional & provided, length MUST equal `1`; valid option IDs |
| **`multiple_choice`** | `survey_answer_options` (1..N rows) | `prompt`, `required`, ordered `options[]` (`>= 1` option at publish) | Array of unique valid `option_id`s belonging to this question; **empty array allowed** | If `required`, `>= 1` unique valid `option_id`; no duplicates; all IDs belong to this question |

---

## 7. REST API Contract Overview (`/api/v1`)

All endpoints run behind `auth:api`, `EnsureApiSessionIsCurrent`, `UseRequestLocale`, and role middleware (`role:HR` or `role:TRAINEE`).

### A. HR Endpoints (`role:HR`)

| Method & Path | Purpose | Key Request Fields / Query Params | Conflict & Error Contracts |
| :--- | :--- | :--- | :--- |
| `GET /hr/surveys` | List surveys managed by HR with live KPIs | `?status=`, `?training_program_id=`, `?search=`, `?per_page=` | `200` paginated list with `targeted_count`, `submitted_count`, `draft_count` |
| `GET /hr/surveys/history` | Browse previous forms for reuse | `?training_program_id=`, `?scope=same_program\|other_programs\|all`, `?search=` | `200` historical summaries + previewable question count |
| `GET /hr/surveys/eligible-count` | Live recipient count preview before publish | `?training_program_id=`, `?include_completed=` | `200 { count, program_phase }` |
| `POST /hr/surveys` | Create new blank draft survey | `training_program_id`, `title`, `description`, `duration_value`, `duration_unit`, `is_anonymous`, `include_completed_trainees`, `questions[]` | `422` validation errors; `201` created draft (`revision: 1`) |
| `POST /hr/surveys/{survey}/clone` | Deep-clone any previous survey into editable `DRAFT` | Optional `training_program_id`, `title` override | `201` new `DRAFT` survey with `source_survey_id` & copied questions/options |
| `GET /hr/surveys/{survey}` | View survey definition (editable draft or frozen preview) | — | `200` full survey, questions, options, `can_edit`, `revision` |
| `PUT /hr/surveys/{survey}` | Save draft changes & dynamic questions | `expected_revision`, metadata, duration, `questions[]` | `409` if not `DRAFT` or `survey_stale` (`expected_revision` mismatch) |
| `POST /hr/surveys/{survey}/publish` | Freeze form, resolve roster, open now or schedule | `expected_revision`, `start_mode` (`now`\|`scheduled`), optional `opens_at` | `409` stale/already published; `422` 0 questions, `<2` choice options, or `0` eligible trainees |
| `PATCH /hr/surveys/{survey}/deadline` | Extend deadline while `OPEN` | `closes_at` or `add_value` + `add_unit` (`hours`\|`days`) | `409` if not `OPEN`; `422` if new deadline `<= now()` or `<= current closes_at` |
| `POST /hr/surveys/{survey}/close` | Close an `OPEN` survey early | Optional `reason` | `409` if not `OPEN`; immediately stops reminders & writes |
| `POST /hr/surveys/{survey}/archive` | Archive a `CLOSED` or `SCHEDULED` survey | — | `409` if currently `OPEN` |
| `DELETE /hr/surveys/{survey}` | Delete an unpublished `DRAFT` | — | `409` if ever published (only `DRAFT` deletable) |
| `GET /hr/surveys/{survey}/analytics` | Aggregated results, participation breakdown, question stats | `?department_id=` (only when non-anonymous) | `200` summary + per-question charts/stats (hides identity if `is_anonymous`) |
| `GET /hr/surveys/{survey}/responses` | Paginated individual responses (non-anonymous) or text answers | `?status=submitted`, `?page=` | Respects anonymity mode (never exposes `trainee` on anonymous surveys) |
| `GET /hr/surveys/{survey}/export` | Download results as `.xlsx` or `.csv` | `?format=xlsx\|csv` | Streams spreadsheet with question columns & metadata sheet |

### B. Trainee Endpoints (`role:TRAINEE`)

| Method & Path | Purpose | Key Request / Response Behavior | Conflict & Error Contracts |
| :--- | :--- | :--- | :--- |
| `GET /trainee/surveys` | List trainee's targeted surveys | Filter tabs: `actionable` (`pending`\|`draft`), `completed`, `closed` | Returns only surveys where trainee exists in `survey_recipients` |
| `GET /trainee/surveys/{survey}` | Load survey form + saved draft answers | Returns frozen questions, options, countdown, `response_revision`, saved answers | `403` if not a recipient of this survey or `fired` |
| `PUT /trainee/surveys/{survey}/draft` | Save partial answers as draft | `expected_revision`, `answers[]` (missing required allowed) | `409` if `survey_closed`, `already_submitted`, or `draft_stale` |
| `POST /trainee/surveys/{survey}/submit` | Validate strictly & finalize submission | `expected_revision`, `answers[]` (full validation) | `409` if `survey_closed` or `already_submitted`; `422` missing required / out-of-bounds; halts reminders |

---

## 8. Frontend UX Flow & Screen Architecture

```mermaid
flowchart TB
    subgraph HRFlow["HR Portal - /hr/surveys"]
        HRList["Surveys Dashboard - Active, Scheduled, Drafts, Closed KPIs"]
        HRCreateChoice{"Start Mode"}
        HRHistory["Previous Forms Library - Filter Same or Previous Programs, Preview, Clone"]
        HRBuilder["Dynamic Survey Builder - Cohort, Duration Hours/Days, Questions, Options"]
        HRAnalytics["Analytics and Export View - Funnel, Choice Bars, Numeric Stats, XLSX"]

        HRList --> HRCreateChoice
        HRCreateChoice -->|New Blank| HRBuilder
        HRCreateChoice -->|Reuse Previous| HRHistory
        HRHistory -->|Clone into Draft| HRBuilder
        HRBuilder -->|Publish| HRList
        HRList -->|View Results| HRAnalytics
    end

    subgraph TraineeFlow["Trainee Portal Entry Points"]
        TAnn["/trainee/announcements - Survey Announcement and CTA Button"]
        TNotif["/trainee/notification and FCM Push - Deep Link to Survey"]
        TDash["Trainee Dashboard Card - Pending Badge and Countdown"]
        TSurveyList["/trainee/surveys - Pending, Draft, Submitted, Closed"]
        TSurveyFill["/trainee/surveys/:id - Dynamic Renderer, Save Draft, Submit"]

        TAnn --> TSurveyFill
        TNotif --> TSurveyFill
        TDash --> TSurveyFill
        TSurveyList --> TSurveyFill
    end
```

---

## 9. Mature Architectural Notes & Recommended Enhancements

1. **Short-Duration ("Hours") Closing-Soon Reminder**:
   - Because HR can open a survey for **hours** (e.g., 6h or 12h), a strictly 24-hour reminder would never fire before close. Adding an automatic **"Closing Soon" reminder** (`2 hours` before `closes_at` when total duration `>= 4 hours` and no reminder was sent within the previous `2 hours`) prevents missed submissions on same-day pulse surveys.
2. **Optional Anonymity Mode (`is_anonymous`)**:
   - Training feedback surveys frequently ask trainees to evaluate trainers, curriculum, or HR processes. Detaching `survey_responses.trainee_id` at submission time while retaining `survey_recipients.participation_status = 'submitted'` gives HR **both** honest anonymous feedback AND exact daily-reminder tracking + completion percentages.
3. **Deadline Extension & Early Close Controls**:
   - If response rate is only 45% near expiry, HR should be able to **Extend Deadline** (e.g., +24 hours or +2 days) rather than re-creating and re-sending the entire survey from scratch. Conversely, **Close Early** stops unnecessary reminders once 100% of trainees have submitted! (Bonus rule: if `100%` of targeted recipients submit before `closes_at`, daily reminders naturally have zero eligible targets—and HR can optionally close early or configure auto-close!).
4. **Richer Survey Question Presets Over the Same 4 Core Types**:
   - Keep the backend validation model strictly aligned with the 4 `FormQuestionType` enums (`text`, `number`, `single_choice`, `multiple_choice`), while adding:
     - Configurable `max_length` (e.g., `500`–`2000` chars) for open-ended survey text vs the guest form's strict `100`-character limit.
     - Optional `ui_variant` metadata (`rating_5`, `rating_10`, `likert_5`) so numeric questions render as interactive star/scale buttons on the frontend while storing clean `DECIMAL(12,4)` values for min/max/average analytics.
5. **Cross-Cohort Comparison via `origin_question_id`**:
   - When HR clones a standard post-training feedback form from Intake 2026-Q1 to Intake 2026-Q2 without altering Q1–Q5, `origin_question_id` lets future analytics compare cohort satisfaction trends side-by-side.
6. **Cohort Edge Cases (Fired / Newly Activated Trainees)**:
   - Always re-verify `TraineeStatus !== FIRED` and `UserStatus === ACTIVE` inside the daily reminder worker and submission endpoint so dismissed trainees stop receiving internal survey notifications immediately.
   - Support an explicit `include_completed_trainees` toggle so HR can send post-graduation exit surveys right after a `TrainingProgram`'s `end_date` passes.
7. **Auto-Save Debounce + Explicit Save Draft UX**:
   - Provide an explicit **"Save Draft"** button (giving trainees clear confidence their answers are persisted while thinking) alongside an optional dirty-state leave-page warning (`useEvaluationDiscardGuard` pattern already exists in `src/features/evaluation/`) and visible `"Draft saved at HH:MM"` timestamp.
8. **Analytics & Spreadsheet Export Parity**:
   - Replicate the existing `openspout`/`phpspreadsheet` export pattern (`ApplicantExport` / `EnglishScoreWorkbook`) so HR can download survey results as formatted Excel workbooks containing a summary sheet (completion rate, question averages/percentages) and a responses sheet.
9. **Bilingual (EN / AR) & Timezone Discipline**:
   - All deadlines (`opens_at`, `closes_at`) display in `Asia/Damascus` timezone alongside relative countdowns (`"Closes in 1 day, 4 hours"`), using `dir="auto"` on HR-authored prompts and option labels just like `ApplicationQuestions.jsx`.

---

## 10. Implementation Sequence Checklist (For Future Execution)

1. **Database Migrations**: Create `surveys`, `survey_questions`, `survey_question_options`, `survey_recipients`, `survey_responses`, `survey_answers`, `survey_answer_options`, `survey_reminder_logs`, and additive `announcements` columns (`training_program_id`, `survey_id`), with MySQL + SQLite composite FK compatibility.
2. **Backend Domain & Services**: Models, Policies (`SurveyPolicy`), Enums (`SurveyStatus`, `SurveyDurationUnit`, `SurveyParticipationStatus`), Services (`SurveyBuilderService`, `SurveyLifecycleService`, `SurveyResponseService`, `SurveyReminderService`, `SurveyAnalyticsService`, `SurveyExportService`).
3. **Controllers, FormRequests & Routes**: `HrSurveyController` and `TraineeSurveyController` under `/api/v1/hr/surveys` and `/api/v1/trainee/surveys`, plus `Notification.php` destination metadata & `AnnoncementService` exclusion of manual mutation on survey-bound announcements.
4. **Console Scheduler & Tests**: Register `surveys:lifecycle` and `surveys:send-reminders` in `routes/console.php`; write PHPUnit feature & MySQL concurrency tests covering draft locking, deadline cutoff races, daily reminder idempotency, anonymity detachment, and cloning immutability.
5. **Frontend (`frontend/main`)**: Create `src/features/surveys/` (API client, HR Dashboard/Builder/History Modal/Analytics, Trainee List & Draft/Submit Renderer), wire `/hr/surveys` and `/trainee/surveys`, update `NotificationsPage.jsx` `DESTINATIONS`, update `AnnouncmentPage.jsx` CTA card, and add EN/AR translations + Vitest coverage.
