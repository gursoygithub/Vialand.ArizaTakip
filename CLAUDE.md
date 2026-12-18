## ⚠️ Altın Kural — Davranışsal

Bu kuralları her prompt'ta oku ve uygula. Geçici değil, kalıcı.

1. **Sadece açıkça istenen işi yap.** Prompt kapsamı dışında kod
   değiştirme, commit atma, refactor yapma.
2. **Hayal kurma.** Emin değilsen "bilmiyorum" veya "doğrulayamıyorum"
   de. Asla uydurma açıklama üretme.
3. **Her commit bir prompt'a bağlı olmalı.** Prompt yoksa commit yok.
4. **Şüpheliysen DUR ve SOR.** Bir bug veya iyileştirme görsen bile,
   prompt'ta yoksa rapor et, kendi başına düzeltme.
5. **Yan etkileri açıkça raporla.** "Şunu yaptım, bu da yan etki
   olarak değişti" demeyi unutma.
6. **Zaman damgası uydurma.** Bir commit'in ne zaman, kim tarafından,
   neden yapıldığını bilmiyorsan dürüstçe söyle.
7. **Testler kırıldıysa ve düzeltmek istediğin bir şey görsen bile**,
   prompt'ta düzeltme istenmemişse rapor et, kendiliğinden değiştirme.

Bu kurallar geçmişte ihlal edildi (commit 7359363, eski hash 4a24a5f,
out-of-sequence Phase 9 işi sessizce commit edildi). Bir daha
tekrarlanmamalı.

---

# CLAUDE.md — Arıza Takip Project Guide

## Tech Stack
- **Laravel** 12.x | **Filament** 3.x (admin panel, Livewire-powered)
- **Shield**: bezhansalleh/filament-shield — Spatie Permission RBAC
- **LDAP**: directorytree/ldaprecord-laravel (Active Directory)
- **Media**: spatie/laravel-medialibrary (S3 disk, collection: `task_attachments`)
- **Activity**: spatie/laravel-activitylog
- **Queue**: intended driver is `database` (`.env.example`, test site). **Production (`gg-ticket`) currently runs `QUEUE_CONNECTION=sync`** — every `ShouldQueue` notification and queued job runs inline in the web request, and the 2 supervisor workers sit idle. Switching prod to `database` is recommended (workers already run); after changing `.env` run `config:cache` and restart the container
- **Schedule**: `bootstrap/app.php` → `withSchedule()` (no Kernel.php — Laravel 12 style)

## LDAP Authentication
- Config: `config/ldap.php` + `.env` (`LDAP_DEFAULT_HOSTS`, `LDAP_DEFAULT_BASE_DN`, etc.)
- Attributes synced via `App\Ldap\AttributeHandler`, called in `AppServiceProvider` on `Synchronized` event
- **First login**: user gets `default` role. On a first install (role created by `PermissionSeeder`) it holds `view_any_team::ticket`, `view_team::ticket`, `create_team::ticket`: open requests and see only those they are involved in. Given only at role creation, so Roles-screen changes survive deploys

## Keycloak SSO (GYS, Adım 1)
- Socialite + socialiteproviders/keycloak, OIDC authorization code + PKCE. Off unless `KEYCLOAK_ENABLED=true`; then `/auth` shows a "Kurumsal Hesapla Giriş Yap" button beside the SA/LDAP form (both keep working)
- Routes: `/auth/keycloak` → Keycloak, `/auth/callback` (must equal `KEYCLOAK_REDIRECT_URI`). Config `services.keycloak`; `KEYCLOAK_CLIENT_SECRET` only in the server `.env`
- `KeycloakLoginService`: account by `users.keycloak_sub`, else (first Keycloak login) by `preferred_username` = AD username, else by e-mail; then stores the sub. Unknown person → new account with `default` role (new account needs an e-mail). Refused: inactive account, account bound to another sub
- Roles still come from the panel (Shield); nothing is read from GYS.Identity yet (guide's Adım 2 not built)
- `LDAP_LOGIN_ENABLED=false` (`auth.ldap_login_enabled`) turns the AD password login off; the form then only serves the SA break-glass login ("Sistem yöneticisi girişi"). An existing account's status is never changed by an LDAP login; inactive accounts are refused by both LDAP and Keycloak

## Leavers
- `LeaverService::handle()` runs after every HR sync (`EmployeeService`). A person has left when no HR record with their TC is active (a company move is not a leaver)
- Effects: panel account → INACTIVE and its `sessions` rows deleted (instant logout); open tickets (assigned / in progress / on hold) go back to the pool via `TicketWorkflowService::returnToPool()` (assignment ends as `left`, a hold ends, supervisor gets `ReturnedToPool`); `team_members` rows removed; a team whose supervisor left is reported once (bell) to super_admin + `update_team` holders — the supervisor is not changed automatically
- A rehired person's account stays INACTIVE until an admin switches it back on
- Logout: `App\Http\Responses\LogoutResponse` (bound in `AppServiceProvider`) sends Keycloak users to Keycloak's end-session with `id_token_hint`, back to `/auth`. Keycloak client needs `/auth` as a valid post-logout redirect URI

## Shield (Permissions)
- `default` role: request basics only (see First login above); never `ticket.view.all` / `ticket.view.company`
- All authorization via `$this->authorize()`, `@can()`, or Filament policies — never hardcode role names
- Policies live in `app/Policies/`, bound in `AppServiceProvider`
- Permissions defined in `database/seeders/PermissionSeeder.php`

## Permission Architecture (post-reform — single source of truth)

**Three-layer permission model:**

**Layer 1 — Shield Resources (CRUD)**: `view_any_X`, `view_X`, `create_X`, `update_X`,
`delete_X`, `delete_any_X`. Auto-generated by `shield:generate`. Manage from "Kaynaklar"
tab in the role editor.

**Layer 2 — Shield Pages**: `page_X`. For Filament Page classes. Manage from "Sayfalar"
tab. `canAccess()` and `shouldRegisterNavigation()` both check `page_X` — consistent.
**Always match `canAccess()` to the `page_{ClassName}` permission** Shield generates,
not a custom domain permission.

**Layer 3 — Shield Widgets**: `widget_X`. For widget classes. `canView()` checks
`widget_X` on every widget.

**super_admin passes every permission check.** `config/filament-shield.php` sets
`super_admin.define_via_gate = true` (Gate::before), so a newly added permission
never locks super_admin out. Static `canEdit()` / `canDelete()` overrides that
return false without asking the gate still apply to super_admin.
In tests, grant the needed permissions explicitly (see `EmployeeCompanyDisplayTest`).

**Custom permissions (action-level + scope-bypass)**:

Action-level (gates buttons/operations inside a surface):
- `ticket.export` — PDF/Excel export (renamed from `report.view` in the May 2026 reform)
- `user.role.assign` — role assignment in `UserResource` + `CompanyAccessRelationManager`
- `view_tc_no` — TC number column visibility
- `create_custom_*` — inline create-on-the-fly in Select fields

Scope-bypass (default scope = `created_by`; permission removes the filter):
- `view_all_companies`, `view_all_areas`, `view_all_sub_areas`,
  `view_all_sla_policies`, `view_all_groups`, `view_all_group_members`,
  `view_all_units`, `view_all_employees`, `view_all_users`,
  `view_all_subcontractors`, `view_all_subcontractor_employees`

Ticket has its own scope mechanism (NOT `view_all_tickets`):
- `ticket.view.all` — bypass all scope (canonical; legacy `view_all_tasks` removed)

**Rule of thumb**:
- Shield = "Can the user reach this surface?" (page / widget / resource)
- Custom = "Once on the surface, can they do this specific thing?"
  OR "Should the created_by scope filter be bypassed?"

**Single source of truth for role assignments**: the Shield UI
(Roller > Düzenle > Kaynaklar / Sayfalar / Araçlar / Özel İzinler).
`PermissionSeeder` is existence-only — it guarantees permission/role rows exist and
syncs `super_admin` to all permissions, but makes NO grants to admin / supervisor /
manager / technician / viewer. Those are managed exclusively via the Shield UI.

### Resource Scope (non-Ticket)

All non-Ticket resources use the `ScopedByVisibility` trait
(`app/Filament/Concerns/ScopedByVisibility`). The trait:
- Default scope: `where('created_by', auth()->id())`
- Bypassed by per-resource `view_all_X` permission (set
  `protected static string $viewAllPermission`)
- super_admin bypasses via an explicit `hasRole('super_admin')` check in the trait
- For resources needing additional WHERE clauses, override `getEloquentQuery()`
  and call `static::applyVisibilityScope(parent::getEloquentQuery())`, then chain
  extra clauses (see `UserResource` for example)

## Commands — always use `sail` prefix (Docker environment)
The `sail` binary lives at `./vendor/bin/sail` (NOT in PATH). Use it directly:
```bash
./vendor/bin/sail artisan migrate     # run migrations
./vendor/bin/sail artisan route:list  # list routes
./vendor/bin/sail artisan test        # run tests
./vendor/bin/sail composer require .. # install packages
./vendor/bin/sail artisan queue:work  # start queue worker
```
Container name depends on the compose project directory — confirm with `docker ps`.
Tests use SQLite in-memory (configured in `phpunit.xml`).
**Run tests with PHP 8.4.** `composer.lock` requires PHP ≥ 8.4; the WSL host CLI
is PHP 8.3, so host runs die in Composer's platform check. Without starting the
stack, a one-off container works:
```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/var/www/html -w /var/www/html --entrypoint php sail-8.4/app vendor/bin/phpunit --testsuite Feature
```
Use `--testsuite Feature` (or `php artisan test --testsuite=Feature`): plain
`php artisan test` fails because `phpunit.xml` lists a `tests/Unit` directory that
does not exist. **Always pass `-u "$(id -u):$(id -g)"`** to one-off containers:
run as root, they create `storage/logs/laravel-YYYY-MM-DD.log` and compiled views
owned by root, and the local app then fails every request that logs (LdapRecord
logs each bind) with "could not be opened in append mode: Permission denied".
**Pint:** run it only on new files. Many existing files are not Pint-clean and are
stored with CRLF line endings; `pint --dirty` reformats whole files and buries the
real change (Altın Kural #1).

## Branches & Production
- ⚠️ Production goes live on an **empty database** (`./deploy.sh --fresh`). Never run the new code against the old production DB: `drop_legacy_tables` deletes the old system's tables.
- **`gg-ticket` = production.** Live server: `~/ticket/gg-ticket` on `vkiosktest`
  (checked out on `gg-ticket`). The live state is the baseline — keep local
  `gg-ticket` identical to `origin/gg-ticket` and to the server.
- **Development happens on `gg-ticket-dev`** (branched from `gg-ticket` @ `b92c364`,
  2026-11-17). Merge back into `gg-ticket` only after review.
- `main`, `dev`, `gg-ticket-perm-reform` are fully merged into `gg-ticket` (stale).
- `origin/production-stable` / `production-stable-test` diverged from `gg-ticket`
  on 2025-12-16 and carry 25 commits that are **not** in production (image gallery
  rewrite, upload-limit fixes, `.gitattributes`, php.ini wiring). Evaluate before
  porting — do not merge blindly (384 commits apart).

## Infrastructure (production)
- `docker-compose.prod.yml` bind-mounts the repo: `.:/var/www`. The image's
  `COPY`, `composer install` and `npm run build` are shadowed by the host
  checkout — host `vendor/` and `public/build` are what actually run.
  Changes under `/etc/php/...` (e.g. the `Dockerfile` php2shell mitigation
  `99-php2shell-mitigation.ini`) only take effect after an **image rebuild**.
- The repo's `php.ini` is **not** wired into the image on `gg-ticket`.
- `.docker/start.sh` runs `php artisan config:cache` on every start. With a cached
  config, `env()` called outside `config/` returns `null` (unless the variable is a
  real process env var). Affected: `AuthService::login` (local admin bypass via
  `APP_ADMIN_USERNAME`/`APP_ADMIN_PASSWORD`) and `User::query()` (hides the
  `APP_ADMIN_USERNAME` user, falls back to `'sa'`).
- Supervisor (`.docker/supervisord.conf`) runs php-fpm, nginx, `schedule:work`
  and 2× `queue:work` — scheduler and workers run as **root**, php-fpm as
  `www-data` (why the 23:55 schedule pre-creates tomorrow's log with `chmod 0777`).
  Inside the container use `supervisorctl -c /etc/supervisor/supervisord.conf status`
  (plain `supervisorctl` does not find the config).
- `.env.example` is a template from another project (fr locale, `Africa/Ndjamena`,
  DigitalOcean bucket) — it does not describe this app's real variables.

## Job Dispatching
- All async work via Jobs: `MyJob::dispatch()` — never `sync` driver for production
- Schedule entries: add in `bootstrap/app.php` → `withSchedule()` callback
- Current schedule:
  - `employee:sync` — every 5 minutes (syncs employees from external SQL Server)
  - Daily log pre-creation — daily at 23:55

## Files Never to Modify
- `vendor/` — use `sail composer`
- `.env` — update `.env.example` and document changes in CLAUDE.md
- Existing migrations — always create new migrations, never edit old ones

## Conventions
- All new code in **English** (class names, column names, variables, comments)
- Turkish → English column map:
  - `bolge_id` → `area_id` | `lokasyon_id` → `sub_area_id` | `birim_id` → `unit_id`
  - `oncelik` → `priority` | `durum` → `status` | `ariza_tarihi` → `task_date`
  - `isim` → `name` | `amir_id` → `employee_id` (supervisor FK)
- UI: Filament 3.x only — code in `app/Filament/` (Resources, Pages, Widgets)
- Business logic: `app/Services/` only — never in Filament Resources
- Default pagination: `[5, 10, 25, 50]` selector, default page size `10`.
  Set globally in `AppServiceProvider::boot()` via `Table::configureUsing(...)`
  (Filament 3.x has no static prop for this — the callback fires on every
  Table instance). Do **not** override per-resource unless the table needs
  a genuinely different page size; when overriding, leave a comment
  explaining why.

## Company Access

Users are scoped to one or more companies. The canonical helper is on the User model:

```php
$user->scopedCompanyIds(): array
```

- Returns `[]` for admins (`ticket.view.all`) — caller treats as "no filter".
- Returns `[own_company_id]` for normal users (derived from `employee.company_id`).
- Returns `[id1, id2, ...]` for users granted extra access via `user_company_access`.

Pivot table: **`user_company_access`** (`user_id`, `company_id`, `granted_by`,
timestamps; UNIQUE on `(user_id, company_id)`). Eloquent relation:
`$user->extraCompanies()` (BelongsToMany with `granted_by` pivot).

Managed in the panel via the `CompanyAccessRelationManager` on `UserResource`,
gated behind `user.role.assign`.

Usage: `Ticket::scopeVisibleInTeamWorkflow` uses it for `ticket.view.company`.

## Locale & Notifications
- Carbon locale is `tr` (set in `AppServiceProvider::boot`); use `translatedFormat('d F Y H:i')` for Turkish month names in custom output. Filament tables/infolists already format via `Table::$defaultDateTimeDisplayFormat = 'd F Y - H:i'`
- Bell uses Filament `databaseNotifications`; which notices also mail is decided by `TeamTicketNotifier` (see `app/Notifications/CLAUDE.md`); FCM web-push tokens live in `fcm_tokens` (`user_id`, `token`, `is_active`, `token_hash`), dispatched via `App\Services\FcmService`
- Per-user `UserNotificationPreference` toggles channels (`mail_enabled`, `database_enabled`) per type — only the types listed on "Bildirim Tercihlerim" exist (`ticket_participant`, `team_hold`, `team_hold_overdue`); FCM follows `database_enabled`.
- Per-ticket mute: `ticket_mutes` (UNIQUE on `ticket_id, user_id`); `Ticket::isMutedBy(User)` silences informational notices only — notices that ask the person to act are never muted.

## Gotchas

### shield:generate — pass `--ignore-existing-policies`
**Always pass `--ignore-existing-policies`** when running it manually so the
hand-written policies are not replaced by generated stubs:
```bash
php artisan shield:generate --all --panel=dashboard --ignore-existing-policies
```
`InitSeeder` already passes this flag (plus `--no-interaction --panel=dashboard`),
so `migrate:fresh --seed` is safe to re-run.

## Old system removed (2026-11-19)
The original ticket flow (areas → units → groups → area-based SLA policies,
"Arıza Talepleri", Performans Paneli, Şirket Kurulum Sihirbazı, its widgets,
notifications, jobs and the `legacy.enabled` switch) and screens taken over
from other projects (taşeron, rezervasyon, ziyaretçi/araç/kart) were deleted.
Their tables were dropped on 2026-12-01 (`drop_legacy_tables`: groups,
group_members, units, sla_policies, employee_sla_policies, technicians,
subcontractors, subcontractor_employees, and `tickets.group_id/unit_id`).
All data was test data; production starts on an empty database.

## Personnel from GYS.HR (Kafka)
- `php artisan hr:kafka-check --fields --messages=5000` lists the data field names of the messages with fill counts and how many hold an 11-digit number (TC candidates); values are never printed
- `HR_SOURCE=mssql|kafka` (`config/hr.php`). mssql: `employee:sync` every 5 min (old view). kafka: Supervisor program `hr-consumer` runs `hr:consume-personnel` (exits 0 at once unless kafka); `hr:maintain-personnel` every 5 min closes records past `exit_date`, runs `LeaverService`, prunes the inbox
- Topic `gys.hr.{env}.personnel.v1`, key `personnelId`, full snapshot per message, at-least-once. `PersonnelEventHandler`: tenant filter (`HR_KAFKA_TENANT_ID`), dedupe by `eventId` (`hr_inbox_messages`), skip events older than `employees.hr_event_at` (microseconds), upsert by `employees.personnel_id`, employments/organization_assignments replaced (JSON), companies matched by `companies.external_id` (then normalized name). Broken messages → `hr_failed_messages` and committed; DB/network errors → retried, consumer exits uncommitted, Supervisor restarts it
- **No TC kimlik no** comes from HR (user decision: never store TC). Account ↔ person: `employees.keycloak_sub` (HR userId) = `users.keycloak_sub`, checked first in `User::employee()` / `Employee::panelUser()`
- Status: active while `isActive` and the exit date (last working day) is not past
- First load: HR's republish API (GYS triggers it); `system:deploy` reads the backlog with `hr:consume-personnel --until-idle` and checks broker/SASL/topic via rdkafka metadata. Logs carry only eventId/personnelId/tenantId
- `php artisan hr:kafka-check` — read-only check whatever HR_SOURCE says: broker, login, topic, then a sample from the start of each partition (no consumer group, no commit, no writes; prints counts only). Errors come with a Turkish hint (network / password / CA / ACL)
- Dev: broker `10.50.24.20:9094`, topic `gys.hr.dev.personnel.v1`. GYS allowed the producer account `gys_hr_dms` for now; get our own consumer account before production
- Image: `php8.4-rdkafka` (Dockerfile), package `mateusjunges/laravel-kafka`

## Mobile API (/api/v1)
- For the GYS mobile app (built by GYS). Spec for them: `docs/mobile-api.md` only (one file, section 0.6 lists what the app must do; keep it in step with every API change). Routes `routes/api.php`, controllers `app/Http/Controllers/Api/V1`, resources `app/Http/Resources`, requests `app/Http/Requests/Api`
- Auth (`AuthenticateMobileUser`, alias `mobile.auth`): Bearer token from `gys-mobile-auth` = HS256 JWT signed with the derived key sha256(PAYLOAD_SECRET) hex first 32 chars (confirmed with a real token 2026-12-07; `MOBILE_JWT_SECRET` overrides), checks iss/aud/exp; claim `reqId` = TC via AES-256-GCM (iv12+ct+tag16, key = sha256(PAYLOAD_SECRET) hex first 32 chars) — `MobileTokenService`. Person by `employees.tc_no` (TC comes from Kafka, field `HR_KAFKA_TC_FIELD`); account by `MobileAccountService` (reuse by TC / keycloak_sub / e-mail, else create with `default` role). Off unless `MOBILE_API_ENABLED=true` (503). `php artisan mobile:token-check <token>` checks a real token, TC masked
- **Same rules as the panel**: `TicketActionRules` decides every step (panel buttons use it too); `TicketListTabs` gives the list tabs to both; steps run through `TicketWorkflowService` / `TicketCommentService` / `SlaExemptionService`. Shield permissions `view_any_team::ticket`, `view_team::ticket`, `create_team::ticket` apply as in the panel
- Errors JSON in Turkish with `code` (bootstrap/app.php renders for `api/*`); rate limit `mobile` (`MOBILE_API_RATE_LIMIT`/min per person). Never log tokens or TCs

## Deploy & first install
- `./deploy.sh` (on the server, in the project dir): checks clean tree → `git merge --ff-only` → `docker compose up -d --build` → `composer install --no-dev -o` → `php artisan system:deploy` → chown storage/bootstrap to www-data. `./deploy.sh --fresh` for the first install (empty DB only). Compose file: `docker-compose.test.yml` if present, else `docker-compose.prod.yml` (`COMPOSE_FILE`, `COMPOSE_PROJECT`, `COMPOSE_SERVICE` override)
- `system:deploy` (`app/Console/Commands/SystemDeployCommand.php`): (1) checks while the system stays up — env, PHP ext, writable dirs, DB, install state, SA password strength, S3 write/read/delete, LDAP bind, Keycloak realm + secret (`invalid_client`), mail, HR MSSQL (fatal on `--fresh`, warning on update); any failure → nothing touched, exit 1. (2) maintenance mode → migrate → `DatabaseSeeder` (PermissionSeeder + InitSeeder: Shield **permissions only**, SA account) → personnel sync (`EmployeeService::getEmployees`; `--fresh` stops without active people, update only warns) → settings → queue → caches (production only, separate processes) → `queue:restart` → up. (3) verification in a **separate PHP process** (`--verify-only`): /up, login page, every panel screen as SA, schedule, Supervisor scheduler + workers; failure → back to maintenance, exit 1
- Never run `shield:generate` without `--option=permissions`: generated policies (e.g. `TicketPolicy`) break team-request access
- SA settings are `config('app.admin.*')` (`APP_ADMIN_USERNAME/PASSWORD/EMAIL`), never `env()` at runtime (breaks under `config:cache`)

## New Request Model — Phase 1 (2026-11-17, branch `faz-1-veri-modeli`)
Agreed redesign (agreement doc: https://claude.ai/artifact/Q5eUYYHpfbTgbNZcmjCRyB).
- **TicketType** — Arıza, IT, Elektrik… Own extra form fields in `form_fields` JSON
  (`key`, `label`, `type` = `FormFieldTypeEnum`, `required`, `options`, `help`) and a
  `location_requirement` (`LocationRequirementEnum`: hidden / optional / required).
- **Team** — belongs to exactly one type; `supervisor_employee_id` + `team_members`
  (any company); optional `work_calendar_id` (NULL = 7/24); `allow_self_assign`.
  `team_sla_policies`: one row per priority with `response_minutes`,
  `resolution_minutes`, `success_threshold`. Defaults: `Team::DEFAULT_SLA_MINUTES`.
- **WorkCalendar** — `is_24_7` or `working_hours` JSON keyed by ISO weekday
  (closed days are not stored); `observes_holidays`. **Holiday** — unique `date`.
- `tickets.ticket_type_id`, `tickets.team_id`, `tickets.custom_fields` (nullable, not
  used by the UI yet).
- Settings (`GeneralSettings`): `auto_close_days` (3), `reopen_window_days` (7).
  Decision 17: copy them onto the ticket when used, never read them retroactively.
- New models use `App\Models\Concerns\RecordsAuthors` (created_by / updated_by /
  deleted_by, safe without an authenticated user) instead of hand-written `booted()`.
- Shield permissions for the new resources: `*_ticket::type`, `*_team`,
  `*_work::calendar`, `*_holiday`. After deploying, run
  `php artisan shield:generate --resource=TicketTypeResource,TeamResource,WorkCalendarResource,HolidayResource --option=permissions --panel=dashboard --ignore-existing-policies`
  then `php artisan db:seed --class=PermissionSeeder` so super_admin gets them.

## SLA Engine & Lifecycle — Phase 2 (branch `faz-2-sla-motoru`)
Requests (`tickets.team_id` set) are driven **only** by
`App\Services\TicketWorkflowService`. Details: `app/Services/CLAUDE.md`.
- SLA clock starts when the ticket reaches the team (open / transfer / reopen),
  in the team's working time (`WorkingTimeCalculator`, holidays included).
- `ticket_sla_cycles` = one row per team arrival (targets + calendar snapshot);
  `ticket_assignments` = who held the ticket when. Handing over never resets SLA.
- Breach attribution (since 2026-12-11): somebody held it longer than the whole
  target → `person`; changed hands → `handover` (team); else `dispatch` (team).
- `ProcessTeamTicketSla` (every 5 min): response breach, resolution breach
  (+ `TeamTicketSlaBreached`), 80 % warning once per cycle (+ `TeamTicketSlaWarning`),
  auto-close. The two events have no listeners until the notification phase.

## Screens — Phase 3 (branch `faz-3-ekranlar`)
- Menu **Talepler** (`TeamTicketResource`, slug `/requests`).
- Visibility: `Ticket::scopeVisibleInTeamWorkflow(User)` — own / assigned (now or
  before) / member teams / supervised teams; `ticket.view.company` adds people of
  the viewer's companies (`scopedCompanyIds()`); `ticket.view.all` / super_admin see all.
  `ticket.view.company` is created by `PermissionSeeder` (run it after deploy).
- Access: its own Shield permissions `view_any_team::ticket`, `view_team::ticket`,
  `create_team::ticket` (Roller → "Talepler").

## Notifications — Phase 4 (branch `faz-4-bildirimler`)
- Team tickets use one notification class `TeamTicketNotification` and one
  rule book `App\Services\TeamTicketNotifier` (matrix in `app/Notifications/CLAUDE.md`).
- `TicketWorkflowService::moveTo()` dispatches via `DB::afterCommit` — a rolled-back
  step never notifies.
- SLA escalation: still-open breached cycles older than `general.sla_escalation_hours`
  (default 4, 0 = off) notify users holding `ticket.sla.escalation` (PermissionSeeder;
  super_admin has it via the seeder sync), once per cycle (`escalated_at`).
- Local dev: `MAIL_HOST=mailpit` — start it with the app container
  (`docker compose up -d --no-deps mailpit`); inbox at http://localhost:8025.
  Without it every notifying action fails (queue is `sync` locally).

## Reports, Exemptions, Satisfaction — Phase 5 (branch `faz-5-raporlar`)
- **Satisfaction**: `TicketWorkflowService::confirm($ticket, $user, ?int $score, ?string $comment)`
  — optional 1–5, comment required for 1–2; stored on the cycle (`satisfaction_score`,
  `satisfaction_comment`, `rated_at`).
- **SLA exemption** (`SlaExemptionService`, table `sla_exemptions`): requested from the
  ticket page by the person charged or the team supervisor, with an
  `ExemptionReasonEnum` + note; decided by a holder of `sla.exemption.approve` who is
  **not** the requester, the charged person, the supervisor or a team member. Approval
  sets `ticket_sla_cycles.exempted` → the cycle leaves every performance figure.
  List/decide at "Raporlar › SLA Muafiyetleri" (`SlaExemptionResource`, `/sla-exemptions`).
- **Report**: `TeamPerformanceService` + page `TeamPerformanceReport`
  (`page_TeamPerformanceReport`; supervisors see their teams, super_admin /
  `ticket.view.all` see all; CSV with `ticket.export`). Rules in `app/Services/CLAUDE.md`.
- Deploy note: run `migrate` together with the code — Filament navigation queries the
  new tables on every page.

## Panel Layout — branch `faz-6-panel-duzeni`
- **Navigation** (DashboardPanelProvider order): Talepler → Raporlar (Ekip Performans
  Raporu, SLA Muafiyetleri) → Talep Ayarları (`ui.request_settings`: Talep Tipleri,
  Ekipler, Çalışma Takvimleri, Resmi Tatiller, Bölgeler, Lokasyonlar) → Kullanıcı
  Yönetimi (Kullanıcılar, Personeller, Şirketler, Roller — Shield's group label is
  overridden in `lang/vendor/filament-shield/tr`) → Sistem (Sistem Ayarları,
  Bildirim Tercihlerim). Sort values step by 10 inside each group.
- **Dashboard** widgets (all scoped by `visibleInTeamWorkflow`, no Shield gate):
  `RequestOverviewStats`, `MyRequestQueue` (assigned to me / my teams' pool /
  waiting for my confirmation), `RequestsByStatusChart` (30 days),
  `OpenRequestsByTypeChart`.
## Known Issues (audit 2026-11-17)
Each open item needs an explicit prompt before it is touched (Altın Kural #4).
1. ✅ **Fixed in Phase 0** — login rate limiting. `AuthRequest` limits failed
   attempts per username+IP (5 / 60 s) and per username across all IPs
   (10 / 15 min, below AD lockout). Checked in `AuthController::login` before
   LDAP is contacted; cleared on success. Tests: `LoginRateLimitTest`.
3. ✅ **Fixed in Phase 0** — SLA warning spam. The warning de-dupe now uses
   `tickets.sla_warning_sent_at` (once per ticket per calendar day), stamped
   before sending. Tests: `SlaWarningDedupTest`. The breach path still uses
   `alreadySentToday` (it flips once, and `sla_breach` is always-on in the bell).
4. **SLA warning fires immediately after reassign/reopen** — the 80% ratio is
   measured from `created_at`, but those paths rebase `sla_deadline` from `now()`.
5. **Performance dashboard**: every query filters `whereBetween('resolved_at', …)`,
   so `currently_open`, `currently_on_hold` and `at_risk` are effectively always 0.
6. **Notification preferences UI is partly inert**: mail toggles have no effect
   (targeted events always mail); `ticket_closed` row matches no notification;
   `ticket_resolved` / `ticket_cancelled` are not configurable.
7. `SubArea::query()` override dereferences `auth()->user()` — throws in
   CLI/queue context if called there.
8. `User::query()` override also hides users whose `username` is `NULL`
   (`NULL != 'sa'` is not true in SQL).
10. `ListTickets` renders 9 tab badges + 2 nav-badge counts, each running
    `visibleBy()` (4–5 queries), re-polled every 60 s; bell polls every 5 s.
11. `ticket_no` = yearly `count()+1` — race-prone under concurrent creates
    (UNIQUE violation), and breaks if rows are ever force-deleted.
12. `UserService::syncFromLdap` stores a bcrypt hash of the user's **AD password**
    in `users.password` on every login.
13. `notifyCreatorOfReassignment` ignores `ticket_mutes` (other targeted rules honour it).
15. 18 `__('ui.*')` keys used in code are missing from `lang/tr/ui.php`
    (e.g. `password_min_length`, `phone_numeric`, `unknown`, `email_invalid`).
