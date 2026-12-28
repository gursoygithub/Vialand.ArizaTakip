# Services Guide

## Rule
All business logic lives in `app/Services/`. Never put business logic in Filament Resources,
Widgets, or Observers (observers trigger services, they don't contain logic).

## FcmService (`App\Services\FcmService`)
- `sendToUser(User, string $title, string $body, ?string $url): void` / `sendToUsers(Collection, …)` — fans out to each user's `fcm_tokens` rows
- `PUSH_VIA_GYS=true`: every push (phone and browser) is handed to GYS's Notification service over Kafka (`GysPushPublisher`, topic `erp.notification.requested.v1`; browsers: recipient `DeviceToken`; phones: recipient `UserId` = the person's Keycloak id, because our screens live inside the GYS app which registers the phone with GYS — `PUSH_GYS_PHONES_BY_PERSON`, default on, template `ticket.push` filled from `data.title`/`data.body`); no Firebase key file is used. `SendPush` carries a message id fixed at queue time, so retries are not second pushes. The browser service worker is served by the route `/firebase-messaging-sw.js` from `services.firebase` (web config in `.env`).
- Phones (mobile app, `fcm_tokens.channel = mobile`) use their own Firebase project (`FIREBASE_MOBILE_CREDENTIALS`) and a `notification` block built from `App\Support\MobilePush`; each push is one queued `SendPush` job. `PUSH_ONLY_TO` (test sites) sends every phone push to that one person. The next line is about browsers
- **Data-only messages** — no `notification` key is sent to FCM; all payload is in the `data` field (`title`, `body`, `url`). This ensures the browser's `onMessage` handler fires in the foreground so Filament can render its own toast instead of the OS notification system intercepting the message.
- Tokens stored in `fcm_tokens` (`user_id`, `token`, `token_hash`, `is_active`)

## Async / Scheduled Work

## Other Services (data sync — SQL Server / LDAP)

These services handle external data synchronization and are scheduled or called from Artisan commands:

- `AuthService` — LDAP authentication (bind with the user's DN + password); delegates user create/update to `UserService`; also handles a local admin bypass login (`APP_ADMIN_USERNAME` / `APP_ADMIN_PASSWORD`, plain `===` compare, creates the user + `super_admin` role on first use). It reads these with `env()` at runtime — under `config:cache` (prod) they resolve to `null` unless set as real container env vars. Entry point is `AuthController` (`/auth`), **not** `Filament\Pages\Auth\LoginPage` (the panel's `->login()` is commented out). No login throttling.
- `PersonnelEventHandler` — one GYS.HR Kafka personnel message (hr.personnel.changed.v1): tenant filter, eventId dedupe, stale-event skip, upsert by personnelId, companies by external_id. Throws `InvalidPersonnelMessageException` for broken messages. Called by `hr:consume-personnel`.
- `LeaverService` — after each HR sync: people with no active HR record (by TC) lose panel access (status + sessions), their open tickets return to the team pool, team seats are removed, teams they supervised are reported to team managers once. Idempotent.
- `KeycloakLoginService` — Keycloak (SSO) login → panel account: by `keycloak_sub`, then AD username (`preferred_username`), then e-mail; stores the sub; creates unknown people with the `default` role; refuses inactive accounts and sub clashes. Entry point `KeycloakController` (`/auth/keycloak`, `/auth/callback`).
- `UserService` — syncs user from LDAP `ActiveDirectory\User` to local `users` table (create or update, matched by `ldap_guid` OR `username`); maps LDAP attributes; new users get the `default` role. Writes `users.password = Hash::make(<AD password>)` on every login. Writes `users.employee_id = employees.employee_id` (the external personnel number / `UNIQUE_ID`, **not** `employees.id`). The Eloquent `User::employee()` relation joins on **email**, not on this column.
- `EmployeeService` — syncs employees from SQL Server `sqlsrv2` connection (`_TGRY_PERSONEL` table); batched upsert.
  - **Split upsert**: `processBatch()` splits buffer into `$withEmail` and `$withoutEmail` groups. Blank/null email rows upsert WITHOUT updating the email column — preserves existing admin-entered or previously synced value.
  - **Orphan user relinking**: after all batches complete, queries `User::whereNull('employee_id')` and links each to matching Employee by email. Logs count of relinked users.
  - **Company auto-creation**: `processBatch()` upserts companies via `normalized_name` (UPPER TRIM) before employee upsert — idempotent.
- `TechnicianService` — syncs technicians from SQL Server `sqlsrv2` connection; same pattern as EmployeeService
- `DailyReportService` / `ReportService` — **dead leftovers** from another project (attendance / card readings). Their target tables `daily_reports` and `reports` do not exist in this schema; the commands calling them (`report:*`, `reports:90days`, `cu-daily-report`) are not scheduled and would fail. `report:stream` is declared by two classes.

## Notifications (Filament-compatible)
- All ticket notifications return `FilamentNotification::getDatabaseMessage()` from `toDatabase()` so the panel bell renders title/body/icon/action
- Mail: the 8 targeted events (see `app/Notifications/CLAUDE.md`) always send mail regardless of `mail_enabled` config; `TicketStatusChangedNotification` and `TicketCommentNotification` are database-only
- Per-user channel preferences via `UserNotificationPreference` (`mail_enabled`, `database_enabled` per event type) — see `app/Notifications/CLAUDE.md`

## WorkingTimeCalculator (`App\Services\WorkingTimeCalculator`)
- `addWorkingMinutes($from, $minutes, ?WorkCalendar)` / `workingMinutesBetween($from, $to, ?WorkCalendar)`
- NULL calendar or 24/7 calendar that ignores holidays = plain clock time; otherwise only `hoursFor(weekday)` windows count, observed holidays skipped. Throws after 400 days without working time
- Holidays are cached per instance — resolve a new instance (it is not a singleton)

## TicketWorkflowService (`App\Services\TicketWorkflowService`) — team tickets only
| Action | Who | From → To | SLA effect |
|---|---|---|---|
| `open` | requester | — → OPEN | cycle 1 starts now; required custom fields enforced |
| `assign` | team supervisor (or super_admin) | OPEN/ASSIGNED/IN_PROGRESS → ASSIGNED | new assignment period, deadline unchanged; the previous holder's `used_minutes` is kept |
| `selfAssign` | team member, if `allow_self_assign` | OPEN → ASSIGNED | same |
| `startWork` | assignee | ASSIGNED → IN_PROGRESS | first start stops response clock (`responded_at`, `response_breached`) |
| `hold` / `resume` | assignee / assignee or supervisor | IN_PROGRESS ⇄ ON_HOLD | an active `HoldReason` (panel: Bekleme Nedenleri) and a note, always; paused working minutes push both deadlines. A reason with `waits_for_requester` tells the requester (action) and their note resumes the request (`resumeOnRequesterReply`) |
| `resolve` | assignee | IN_PROGRESS → RESOLVED | outcome decided now; clock pauses awaiting confirmation; `auto_close_at` = now + setting |
| `confirm` | requester | RESOLVED → CLOSED | cycle sealed `on_time`/`breached`; `reopen_until` = now + setting |
| `rejectResolution` ("Çözülmedi") | requester, reason | RESOLVED → IN_PROGRESS | same cycle continues, waiting time not charged, `resolution_rejections`++ |
| `autoClose` | scheduler | RESOLVED → CLOSED | as confirm, `closed_by` NULL |
| `reopen` | requester within window | CLOSED → ASSIGNED (resolver) or OPEN | new cycle from now; previous outcome kept |
| `cancel` | requester before work starts, else supervisor | active → CANCELLED | outcome `cancelled`; a breach already passed stays flagged |
| `reject` | supervisor, `RejectionReasonEnum` | OPEN/ASSIGNED → REJECTED | outcome `rejected` |
| `transfer` | supervisor, reason | OPEN/ASSIGNED/IN_PROGRESS → OPEN | old cycle `transferred` (charged to nobody) — or `breached` when its deadline had already passed (charged to whoever held it at the deadline, no resolver); new team clock from now |
- The priority is the requester's choice at opening and is never changed afterwards (it is the SLA promise). A wrong priority is corrected in the reports through an SLA exemption (`ExemptionReasonEnum::WrongPriority`), not on the request
- Violations throw `App\Exceptions\TicketWorkflowException` with a Turkish user message
- `flagResolutionBreach` / `flagResponseBreach` / `elapsedRatio` are the scheduler entry points

## TeamPerformanceService (Phase 5)
- `report($from, $to, User $viewer, ['team_ids' => [...], 'ticket_type_id' => ?])` → `summary`, `teams`, `types`, `priorities`, `categories`, `people`, `companies`, `late` (the late requests; subject and link only when the viewer may open them), `hold_reasons`. `trend($to, $viewer, $filters, 6)` → the same figures per month. Holds count in the period they started in. A request several people of one company worked on is one request of that company
- **Rules for managers: `docs/performans-hesaplama.html`; keep both in step**
- Unit = request (a reopened one counts once). It counts once resolved, or as soon as it is late (also open, and when cancelled late). Rejected, transferred in time and exempted never count
- Team late = team deadline passed. **Person late** = `TicketWorkflowService::latePeople()`: held the request longer, in total, than `resolution_minutes + grace_minutes` (their clock starts when they get it; holds and waiting for confirmation excluded)
- `breach_attribution`: person / handover (changed hands) / dispatch (reached the person late); refreshed by the sweep while the request is open
- After "Çözülmedi" the holder has at least `general.resolution_grace_percent` of the target left (`grace_minutes`)
- `ticket_sla_cycles.worked_minutes` is sealed at `resolve()` (cleared by `rejectResolution()`), so a past average does not follow later members, shifts or pruned HR days; cycles without it are worked out live
- A period reaching into today holds what is still open and late, even when `$to` is a `now()` of a moment ago
- Colours: `TeamPerformanceService::tone()`, gray below 5 requests
- `personReport(Employee)` → `summary`, `last30` (by `ended_at`), `teams`, `priorities` — same person rules as `report()`, all teams, no viewer filter (the employee page is already scoped); adds `target` (avg cycle `success_threshold`) and `rated`. `currentWorkload(Employee)` → open team tickets held (`ACTIVE_STATUSES`) and those with `sla_breached`
- Quality: `reopened` (a next cycle on the same team exists) and `resolution_rejections` go to the resolver; satisfaction to the resolver and team; resolution time = working minutes `started_at → resolved_at` minus `paused_minutes`

## SlaExemptionService (Phase 5)
- `canRequest(cycle, user)`: breached, not exempted, no pending/approved request; user = charged employee, team supervisor or super_admin
- `canDecide(exemption, user)`: pending; has `sla.exemption.approve` (or super_admin); not requester / charged employee / team supervisor / team member
- `approve` (sets `cycle.exempted`) / `reject` (note required); notifies approvers on request and the requester on decision (`TeamTicketNotifier`)
- **Who may manage a team** is answered only by `DelegationService` (`may`, `managesTeam`, `supervisorRecipients`): the supervisor, super_admin, or a delegate holding the right on that team through a running delegation (`delegations` table, Vekaletler screen). Never check `supervisor_employee_id` directly for rights or supervisor notices. The grantor is a person (`grantor_employee_id`, may never have logged in); managers (`canManageAll`) may record a delegation for anybody, `created_by_user_id` keeps who entered it. Delegations hold only while the grantor still has what they gave; delegated rights cannot be delegated again; a history row carries `on_behalf_of_employee_id` ("… adına") only when that step used a delegated right (`actingFor($user, $team, $right)`): never on notes, nor on what the person may do as member, assignee or requester.
- **Work calendar** (GYS.HR `hr.work-calendar.changed.v1`, `hr:consume-work-calendar` every 5 min when `HR_KAFKA_WORK_CALENDAR_TOPIC` is set): `WorkCalendarEventHandler` stores days and UTC intervals per (personnel, company); `WorkCalendarService::workMinutes` counts a person's WORK time (days without a plan fall back to the team calendar). `TicketWorkflowService::heldMinutes` uses it, taking out `ticket_sla_pauses` periods; cycles paused before pauses were kept as periods stay on the team rule. The team clock (due dates) runs while at least one member works (`TeamClock`).
- **New notes** (`TicketViews::withNoteCounts()` / `withNewNotes()`): somebody else's notes since the person last opened the request (`ticket_views`) or wrote on it; muted requests and notes older than the kept visits never count. Used by the list's "Notlar" column, its filter and `GET /tickets`
- **Open request page**: live. `App\Livewire\RequestNews` (page footer) looks every 5 s and dispatches `request-changed`; the script in `filament.partials.request-news` then draws the page again in place, but never while a form window is open. Notices of notes open at the note (`#not-{id}`), on an open page without reloading it. Whoever loses sight of the request is sent to the list (`ViewTeamTicket::hydrate`). The list polls every 10 s
