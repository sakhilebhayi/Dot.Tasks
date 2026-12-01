# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Tasks)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Tasks on 2026-12-01.
- Structure copied from InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.

**What was audited:** `main` at `3bc281d`. `gh repo view` confirms `main` is the default branch. Production runs the same commit: deploy run 46043789753 (2026-11-27) logged `== Deployed: 3bc281d`.
- Live site: `https://tasks.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch`), so merging does not deploy.
- The framework is Laravel 13 (`laravel/framework ^13.8`) with Livewire 3.8, Jetstream teams and Fortify. The SSO client is `packages/dot-sso-client`.

**Method:**
- Four read-only audits in parallel:
  - security, tenant isolation, roles and privacy;
  - email, notifications, cron and audit trails;
  - functional correctness, performance, code quality, CI and operations;
  - UX/UI and accessibility.
- Suspected defects were reproduced with throwaway tests in scratch copies, never in the repository: 9 security probes and 5 notification probes, all reproduced.
- Tooling: the full PHPUnit suite, the frontend build, `migrate:fresh`, the cache commands, Pint, Larastan (with a temporary config, as the repo has none), `composer audit` and `npm audit`.
- A rendered pass on a local copy (SQLite, seeded team with admin, editor and viewer accounts, signed in through the Dusk test route): axe-core 4.10 (WCAG 2.2 AA plus best practice) over 34 URLs at 375, 768 and 1440 px in light and dark mode (204 loads), plus scripted keyboard and focus flows.
- Live checks from an ordinary client: headers, status codes, the SSO sign-in path, exposure probes, `/up/scheduler`, mail DNS, and the last deploy's log.
- Every High finding was re-checked against the code by hand.

Nothing in production was changed and no real data was touched. The repository is public, so reproduction detail for the security findings is kept in the owner's private audit folder (`~/Dot/tasks-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 7 Livewire root components plus 22 task components, 40 service classes, 25 models, 83 routes (21 closures, all behind auth), 31 migrations | file counts, `route:list` |
| PHP tests | **1,418 tests, all pass**, 5,615 assertions, 0 skipped, 33.6 s on SQLite. CI also runs them on PostgreSQL. The suite needs about 210 MB: at PHP's default 128 MB `php artisan test` stops on memory, not on a failing test | `phpunit` |
| Browser tests | 41 Dusk tests in 5 files, run in CI and in the deploy gate (green for `3bc281d`) | `ci.yml`, run 46043789753 |
| Build | `composer install`, `npm ci`, `npm run build`, `migrate:fresh`, `config/route/view/event:cache` all succeed | local |
| Static analysis | Larastan is installed but has **no configuration and no CI step**. With a temporary config on `app/`: level 0 clean, level 3 = 279 errors, level 5 = **415 errors** (233 involve untyped relations and `currentTeam`) | `phpstan analyse` |
| Style | `pint --test` **fails on 2 files**. Not run in CI | `pint --test` |
| Dependencies | `composer audit`: **47 advisories in 8 packages**. Most are in the passkey libraries pulled in by Fortify (passkeys are off, so not reachable). Reachable: symfony/mailer (TLS requirement bypass), routing ×2, http-kernel, serializer ×2. `npm audit --omit=dev`: 0 | audits |
| Live headers | CSP **enforced**, nonce-based, with a report URI (still allows `'unsafe-eval'` and any `https:` for `connect-src` and `form-action`). HSTS 180 days. `X-Frame-Options: SAMEORIGIN`, nosniff, Referrer-Policy, Permissions-Policy | `curl -I` |
| Live sign-in | `/login` 302 to `/sso/login` | `curl` |
| Live exposure | `.env`, `.git/config`, `storage/logs/laravel.log` return 403 (host page). The app-folder paths that the last deploy's smoke check reported as 200 (`/tasks/.env`, `/tasks/artisan`, `/tasks/database/database.sqlite`) return **403/404 with no file content** from an ordinary client (checked 2026-12-01). `/.well-known/security.txt`, `/security` return 404 | `curl` |
| Last deploy | Run 46043789753 deployed `3bc281d` and then went **red** at the smoke check, on the app-folder probe above. That is the known runner false positive (the host's bot page answers the runner with 200). The site is healthy, but the release history shows a failed deploy | deploy log |
| Production state | Database is **SQLite** (deploy log). Document root is `public/`. Cron runs in runner mode (`~/.dot-cron.d/tasks.cron`). `/up/scheduler`: scheduler heartbeat 4 s old, queue heartbeat 42 s old | deploy log, live |
| Cron (essential-only) | `dot:cron-status`: **runs** the scheduler and queue heartbeats and `tasks:check-due-soon`; **paused**: `tasks:run-rules`, `tasks:detect-escalation-candidates`, `tasks:publish-metrics`, `model:prune` (audit events), `tasks:purge-removed`. The essential list is not empty, and the matching was tested to keep the heartbeats (including the `Schedule::job` one, matched by its name) | probe test, `dot:cron-status` |
| Backups | The host-level nightly backup (InfoDot `tools/backup-host.sh`, 02:40, with a daily pull to the owner's Mac) includes `tasks` (SQLite). The repository's own docs say there is no backup, and the deploy's rollback copy is a hot `tar` taken before maintenance mode | InfoDot `docs/programme/BACKUPS.md`, `deploy.yml:262-265` |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address | `dig` |
| Accessibility (axe) | **0 violations on all 204 loads** apart from one false positive (the list grip's target size; its hit area is extended by CSS). The keyboard flows found what axe cannot: see X-01 to X-05 | `ux-axe.json`, flows |
| Performance (local, in-memory SQLite) | Query count is constant (9–12) from 200 to 8,000 tasks. Board view: 401 ms / 3.8 MB at 200 tasks, **4.9 s / 45 MB at 8,000**. List view 2.2 s at 200 tasks. Every open view reloads itself every 20 s | scratch test |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **7.0** | **No cross-company leak found.** Tenant isolation is unusually disciplined: every id from the browser is re-scoped to the team or parent record before a policy check, Livewire model properties cannot be swapped, another team's task returns 404, and the role matrix is enforced on the server.<br>Points lost on:<br>• one member's account deletion permanently destroying shared company boards (S-01, High);<br>• InfoDot removals and demotions applied late or never (S-02);<br>• one AI budget shared by every company (S-04);<br>• 47 dependency advisories (S-05);<br>• incomplete POPIA rights (S-06). |
| Functional correctness and regression stability | 15% | **7.0** | 1,418 PHP and 41 Dusk tests, green on SQLite and PostgreSQL. A script found **no inert control** on any page.<br>Points lost on:<br>• delayed automations, the overdue trigger and escalations silently inert under the cron order (E-01, E-06);<br>• the account-deletion data loss (S-01);<br>• a double-approve race on escalations (Q-03);<br>• the last release reporting red. |
| UX/UI quality and usability | 15% | **7.5** (rendered) | The Job Card language is coherent at three widths in both themes, the copy and empty states are strong, and the UI is permission-aware (a viewer sees no controls they cannot use).<br>Points lost on:<br>• no busy or disabled state on submits, so a double tap can create two tasks (U-01);<br>• autosave with no confirmation (U-02);<br>• the phone board and timeline (U-03, U-07);<br>• off-brand Jetstream screens and a password form shown to SSO accounts (U-04). |
| Accessibility | 10% | **6.5** (rendered, no screen reader) | axe-clean everywhere, a skip link, a fully managed phone drawer, and a real keyboard alternative to drag (Alt+arrows, announced).<br>Points lost on:<br>• the task panel, which every view opens, fails modal focus management outright (X-01, High);<br>• other dialogs partly managed (X-02, X-03);<br>• every signed-in page titled "Dot.Tasks" (X-04);<br>• errors not linked to fields (X-05);<br>• control borders at about 1.6:1 (X-06). |
| Email and notification reliability | 10% | **6.5** | What exists is well built: Dot.Notify calls are queued after commit with timeouts, retries, a circuit breaker and idempotency keys; in-app notifications respect preferences and are team-scoped; the queue worker drains every 2 minutes.<br>Points lost on:<br>• a notification sender paused by the cron order (E-01, High);<br>• an email opt-out bypass (E-02);<br>• task titles reaching people who left the team (E-03, E-04);<br>• a due-soon dedup that drops reminders (E-05);<br>• an unguarded mail transport (E-07). |
| Performance and scalability | 10% | **5.5** | N+1 queries are solved and pinned by a test.<br>Points lost on:<br>• production SQLite with no busy timeout, no WAL and deferred transactions, none of it settable from `.env` (P-01, High);<br>• whole-board loads (P-02) reloaded every 20 s per open view (P-03);<br>• a heavy list view (P-04);<br>• missing foreign-key indexes (P-05). |
| Code quality and architecture | 10% | **6.5** | Clean service layer, mostly transactional, a large suite.<br>Points lost on:<br>• Larastan unconfigured and ungated with 415 level-5 errors (Q-01, High);<br>• Pint red and ungated (Q-02);<br>• an 863-line `TaskDetail`;<br>• comments and docs drifting from the code. |
| Infrastructure and operational reliability | 10% | **5.5** | Deploy engineering is careful: CI gate, staged assets, rollback copy, maintenance-mode trap, forced production settings, flocked crontab with read-back, good `/up`, `/ready` and `/up/scheduler` probes. A nightly host backup exists.<br>Points lost on:<br>• no consistent database snapshot before `migrate` (O-02);<br>• deploy not pinned to the tested SHA (O-03);<br>• CI and deploy cancelling each other (O-04);<br>• a smoke check that turns every deploy red (O-01);<br>• no required checks on `main`, unrotated logs, Guardian not wired. |
| **Weighted total** | 100% | **6.6 / 10** | (7.0×0.20 + 7.0×0.15 + 7.5×0.15 + 6.5×0.10 + 6.5×0.10 + 5.5×0.10 + 6.5×0.10 + 5.5×0.10 = 6.63) |

**Gate:** no Critical finding is open, so the score stands. The brief still requires every High to be resolved before the target can be claimed. There are **5 Highs**: S-01, E-01, P-01, Q-01 and X-01.

**Withdrawn on checking:** one auditor rated the smoke check's "app folder answered 200" as a possible Critical exposure. From an ordinary client the same paths return 403/404 and no file content, so it is recorded as O-01 (a false-positive smoke check), not as an exposure.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only email and notification jobs until the ecosystem is built (`config/dot_cron.php`). Here the essential list holds `tasks:check-due-soon`, and the heartbeats are kept. **But `tasks:run-rules` also sends notifications and is paused** (E-01). Adding it is within the letter of the order; EA-3 proposes it for the owner's confirmation. The other paused jobs (escalation detection, the purge of removed tasks, the audit prune, metrics) do not send mail directly; their side effects are recorded as E-06, A-05 and D-01.
- **Backups:** the pre-deploy backup for every EA deploy is InfoDot `backups.yml` for this app: mode=run, then mode=verify.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision.

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | **High** | Deleting one member's account permanently deletes every board that member created on a company team, every task on those boards, and that member's comments anywhere. The Removed page, the 90-day restore and the audit log are all bypassed. A member who may not delete a board can destroy one this way, and an operator honouring an erasure request does the same damage | `create_tasks_tables.php:14,33,54` (`owner_id`, `task_list_id`, `user_id` all `cascadeOnDelete`); `DeleteUser.php:21-29`; `config/jetstream.php:65`; probe test; private file |
| S-02 | Medium | People removed or demoted at InfoDot keep their access until a later sign-in through the InfoDot hand-off; on the OIDC sign-in path their memberships are never re-synced | `EcosystemAuthController.php:138-140`; `SsoController.php:175`; `EnsureCompanyEntitled`; private file (**Owner**: confirm `DOTSSO_ENABLED` and whether InfoDot sends back-channel logout on membership change) |
| S-04 | Medium | One monthly AI token cap is shared by every company, and any member, viewers included, can spend it through the summary action. One company can switch AI off for all the others | `AiClient::overCap()`; `TaskDetail.php:835-841` |
| S-05 | Medium | 47 published advisories in 8 locked PHP packages, including the symfony/mailer TLS-requirement bypass | `composer audit` |
| S-06 | Medium | POPIA rights incomplete: SSO accounts cannot delete themselves (the dialog asks for a password they never set); no personal-data export; AI logs keep full prompts forever; team deletion leaves attachment files on disk; the privacy policy describes a "mock breakdown" fallback that the code does not have, and does not name the AI provider or the transfer abroad (s72) | `delete-user-form`; `TaskDetail.php:796-803`; `resources/markdown/policy.md:17` |
| S-07 | Low | The admin-only "Business" dashboard view can be opened by any member by changing a public Livewire property (totals of boards they can already read); an unknown value gives a 500 | `Dashboard.php:59-70`; probe test |
| S-08 | Low | The live-update channel for a private Inbox board authorises any teammate, and the broadcast carries the whole board record (no task data) | `TaskListChannelAuthorizer`; `TaskBoardUpdated` |
| S-09 | Low | Deleting your own comment also deletes other people's replies, with no audit record and no re-check of comment rights | `TaskDetail.php:673-682`; probe test |
| S-10 | Low | `POST /auth/ecosystem` has no rate limit, and each request calls InfoDot | `routes/web.php:22-24`; probe test (80 requests, no 429) |
| S-11 | Low | Hardening: CSP `'unsafe-eval'` and open `https:` in `connect-src`/`form-action`; `SESSION_ENCRYPT` false; the private disk has `serve => true` (unused today); `/api/user` returns the whole user model | `config/filesystems.php:36`; live headers |

### Audit trails

The security audit's S-03 (audit gaps) is split into A-01 to A-05 below.
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| A-01 | Medium | Membership and role changes made by the InfoDot sync (the main way membership changes) write no audit row; local role changes record no old or new role | `SyncTeamsFromInfoDot.php:137-141,159`; probe test |
| A-02 | Medium | Task archive, delete and bulk archive record nothing and do not say who did it, although restore is recorded. Custom-field deletion bypasses the observer through a query delete, losing every value with no record | `TaskArchiveService.php:22-41,71-82`; `TaskTable.php:287`; `ManageFields.php:75`; probe test |
| A-03 | Medium | No sign-in, refused sign-in, sign-out, 2FA, password or account-deletion events, and no IP or user agent on audit rows | no `Auth\Events` listeners; `audit_events` schema |
| A-04 | Medium | History is destroyed with its subject: task activity cascades when a removed task is purged (and the purge itself is not logged); `audit_events.team_id` cascades, so deleting a team erases its audit log, and team deletion is not logged | migrations; `PurgeRemoved` |
| A-05 | Low | Not audited: comment deletion, label changes, invitations sent or cancelled, team rename, rule-run approve/decline/retry, escalation decisions, saved-view deletion, preference changes, file downloads | `AppServiceProvider:46-48`; `AuditedSetup` |
| A-06 | Low | The audit prune (24 months) is paused by the cron order; task activity has no retention at all; `/audit` has no filters or export; no tamper evidence | `routes/console.php:31` |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | Medium | Under the cron order, delayed rule actions, rule retries and the "overdue" trigger never run, and the escalation queue never fills. The UI still offers them with no notice. Tests do not catch it because `phpunit.xml` sets `DOT_CRON_ESSENTIAL_ONLY=false` (see E-01, E-06) | `Automations.php:309-345`; `AutomationCatalog.php:22,80-92` |
| Q-03 | Medium | Escalation approve and reject are check-then-act with no transaction: two admins at once send the event and the email twice | `EscalationQueue.php:39-70,94-120` |
| F-02 | Low | Some multi-write paths are not transactional (`TaskEditor::set/assign/setDates`; attachment removal deletes the file before the row) | `TaskEditor`; `TaskAttachments::remove` |
| F-03 | — | Verified: no inert control. Every `wire:` and `$wire` target resolves to a real method; no placeholder copy | script over all views |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| X-01 | **High** | The task panel, opened from every view, is marked as a modal dialog but manages no focus: focus stays on the card behind it, Tab walks the page behind, Escape does nothing, and closing drops focus to `<body>`. Keyboard and screen-reader users lose their place on every task they open | `task-detail.blade.php:3-15`; keyboard flow at 1440; `ux-shots/flow_task_panel_1440.png` |
| X-02 | Medium | New task dialog: focus stays on the trigger, Escape does not close it, an empty submit drops focus to `<body>` | `create-task.blade.php` |
| X-03 | Medium | Quick add, the find palette and the Columns dialog do not trap focus; quick add and find drop focus after Escape or save | flows |
| X-04 | Medium | Every signed-in page is titled "Dot.Tasks": `AppLayout` has no `$title` property, so the title each page passes never reaches the layout (WCAG 2.4.2) | `app/View/Components/AppLayout.php`; `layouts/app.blade.php:7` |
| X-05 | Medium | Validation errors are not linked to their fields (no `aria-invalid`, `aria-describedby` or live region) | quick add, rendered |
| X-06 | Medium | Control borders (inputs, the tick ring, the drag grip) are about 1.6:1 in light and 1.7:1 in dark mode, below the 3:1 for non-text contrast (WCAG 1.4.11); axe does not check this | `job-card.css:200,221,252` (`--control`) |
| X-07..X-12 | Low | Panel labelled "Task" for every task; list grip target size made explicit; the "Added to…" toast may not be announced and removes its only action after 6 s; sort headers lack `aria-sort`; local `/login` (not reachable in production) lacks landmarks and uses undefined colour variables; the inline column "Add task" is not announced | flows, source |
| U-01 | Medium | Almost no busy or disabled state on Livewire submits (quick add, New task, comment, finish, inline add, Columns "Add"): a second tap on a slow connection can create a duplicate (the R-48 class of bug) | templates |
| U-02 | Low | The task panel autosaves with no "Saved" confirmation | rendered |
| U-03 | Low | Phone board: one 327 px column per screen, no scroll snap, no column indicator (a non-drag move exists) | 375 px shots |
| U-04 | Low | Jetstream leftovers are off-brand (Title Case, "Whoops!", 98 gray/indigo/red utility classes in 20 files) and the profile shows a password form to SSO accounts | profile, error pages |
| U-05 | Low | Overview entrance animations contradict `DESIGN.md` ("Nothing in it moves on arrival"); reduced motion is honoured | `DESIGN.md` |
| U-06 | Low | 282 inline `style=""` attributes; error pages hard-code colours outside the tokens | source |
| U-07 | Low | My Day repeats "Nothing here." four times for a new user; the timeline is nearly unusable at 375 px | rendered |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** | `tasks:run-rules` sends notifications (rule "notify", "assign" with in-app and email, approval requests, comment mentions, and the "a rule did not run" notice) but is **paused** by the essential-only list. Delayed and retried runs stay waiting forever, with no error | `config/dot_cron.php:19-21`; `routes/console.php:23`; `Automations.php:171-195,203-209,290-306,309-345`; `dot:cron-status` (**Owner**: confirm adding it to `essential`) |
| E-02 | Medium | Creating a task with an assignee sends the assignment email even when the assignee has turned that email off; every other path checks | `CreateTask.php:135-138`; probe test |
| E-03 | Medium | People removed from a team keep their task assignments and keep receiving due-soon reminders (in-app and email) with task and board names; recurring tasks copy a departed assignee onto new occurrences | `CheckTasksDueSoon.php:47-74`; `RemoveTeamMember`; `TaskRecurrenceService.php:86`; probe test |
| E-04 | Medium | The "rule did not run" notice goes to a rule author who has left the team, with the task title. Approval results and escalation emails also skip the membership check (Low) | `Automations.php:143-147,186-195`; `TaskApprovals.php:49`; `EscalationQueue.php:65-68`; probe test |
| E-05 | Medium | The due-soon dedup window is exactly 24 hours on a daily job, so a few seconds of start-time jitter drops the next day's reminder; in-app and email dedup disagree | `CheckTasksDueSoon.php:61-65`; probe test |
| E-06 | Medium | Escalation detection is paused and is the only source of escalation proposals, so no escalation email can be sent; a `deploy.yml` comment still says it runs (**Owner**: decide) | `routes/console.php:24`; `deploy.yml:45-47` |
| E-07 | Medium | The mail transport is unguarded: `MAIL_MAILER` defaults to `log`, From defaults to `hello@example.com`, and the deploy checks APP_URL, Reverb and Redis but not `MAIL_*`. Invitations and claim codes could go to the log unnoticed | `config/mail.php:17,114`; `deploy.yml` (**Owner**: confirm the host's `MAIL_*`) |
| E-08 | Low | `EssentialCronTest` does not assert by name that the heartbeats and due-soon survive, nor that the `schedule:run` listener fires | `tests/` |
| E-09 | Low | The escalation email has no preference or opt-out | `NotificationPreferences.php:10-28` |
| E-10 | Low | Team invitation mail is sent synchronously and uncaught after the row is written: an SMTP failure gives a 500 and an invite with no email | `InviteTeamMember.php:32-37` |
| E-11 | Low | `SendNotifyEvent` swallows its final failure (a log line only), so the failed-jobs watch never sees abandoned emails | `SendNotifyEvent` |
| E-12 | Low | Notification centre: no mark-read or mark-all on the full page; the unread badge never refreshes; a `notifications-refresh` listener is wired to mark-all-read; links open the board, not the task; scheduled-job links use `APP_URL` (`http://` in `.env.example`) | `notifications/index.blade.php:19`; `NotificationBell.php:37` |
| E-13 | Low | The `notifications` table is never pruned; removed members keep old notifications with task titles | schema |
| E-14 | Low | Stock Laravel mail theme and Jetstream's default invitation copy | `resources/views/vendor/mail` |
| E-15 | Medium | DMARC `p=none` with no `rua`; SPF softfail | `dig` (**Owner**: DNS) |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | **High** | Production runs SQLite with `busy_timeout`, `journal_mode` and `synchronous` all `null` and `DEFERRED` transactions, hard-coded so `.env` cannot change them. Requests, sessions, the database cache, the queue worker, the scheduler heartbeat and the 20 s refresh all write to the same file; `lockForUpdate` in card placement does nothing on SQLite. Expect "database is locked" under concurrent use (the Dot.Design run measured 43–56 of 72 concurrent saves lost with these settings) | `config/database.php:40-44`; `TaskPlacement.php:61` |
| P-02 | Medium | Board, list and team views load every task on the board (eager-loading subtasks only to count them); archived tasks are unbounded. 8,000 tasks: 4.9 s and 45 MB per board render | `TaskBoard.php:49-58,104-111`; scratch measurement |
| P-03 | Medium | Every open board, list, calendar, timeline, My Day and team view reloads itself fully every 20 s, plus a separate timer on rules | `resources/js/drag.js:136-149` |
| P-04 | Medium | The list view emits about 527 KB of HTML per 100 rows (full member, column and priority selects in every cell) | `partials/table-cell.blade.php:5-31` |
| P-05 | Medium | Missing indexes: `task_lists.team_id` and `owner_id` (hit by every team scope), `tasks.parent_id`, `task_comments.task_id`, `labels.team_id`, `task_label.label_id`, `tasks.creator_id`, `tasks.deleted_at`, `ai_breakdown_logs.task_id` | SQLite pragma |
| P-06 | Low | Scheduled jobs scan without bounds (one notifications query per task in due-soon; `whereDate` defeats the index); the overdue sweep rescans up to 500 tasks per rule every 5 minutes | `CheckTasksDueSoon.php:35-72`; `Automations::sweepOverdue` |

### Code quality and CI
| ID | Sev | Finding |
| --- | --- | --- |
| Q-01 | **High** | Larastan is installed but has no configuration and no CI step; level 5 shows 415 errors, some real (`match` without a default over saved rule data, a docblock naming a non-existent class, a dead `??`) |
| Q-02 | Medium | `pint --test` fails on 2 files and is not gated |
| Q-04 | Low | `TaskDetail` is 863 lines (its view 546); about ten components repeat a `team()` resolver |
| Q-05 | Low | Dead code: the `inspire` command, `deploy/*.service` and supervisord files unusable on cPanel, `/up/realtime` probing Redis the host does not have (and echoing the exception message publicly) |
| Q-06 | Low | CI runs PHP 8.4 and the host version is not recorded; no coverage measure; the suite needs `memory_limit` raised in `phpunit.xml` |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | Medium | The deploy smoke check probes the app folder over HTTP even when the document root is `public/`, and the host's bot page answers the runner with 200, so the last release reports **failed** although it is healthy. A real failure would look the same | |
| O-02 | Medium | No consistent database snapshot before `migrate --force`: the rollback copy is a hot `tar` taken before maintenance mode, three kept, in the same home directory. The repo docs (`deployment.md:255`) say there is no backup, unaware of the host nightly job | |
| O-03 | Medium | Deploy is not pinned to the commit CI tested: the runner builds and tests `github.sha`, the host runs `git reset --hard origin/main` | |
| O-04 | Medium | CI and deploy share a concurrency group with `cancel-in-progress`: the push CI for `3bc281d` was cancelled when the deploy started | |
| O-05 | Medium | `main` has no required checks and no required reviews | **Owner** |
| O-06 | Medium | Logs never rotate (`LOG_STACK=single` in `.env.example` and the documented production env) and `LOG_LEVEL` defaults to debug | partly owner (host `.env`) |
| O-07 | Low | Guardian health (503, no token) and realtime probes are not live; `queue:prune-failed` is not scheduled | **Owner**: Guardian token |
| O-08 | Low | No Dependabot, no `SECURITY.md`, no `security.txt`, no audit step in CI; actions pinned by tag only | |
| O-09 | Low | Docs drift: `deployment.md` says CI is SQLite-only and deleted tasks cannot be restored; `deploy.yml` still says "INERT / not merged" and "Nothing polls" | |
| D-01 | Low | The purge of removed tasks (90-day promise) is paused by the cron order, so the retention the Removed page states is not enforced | **Owner**: decide |

## 4. Verified sound (positive evidence)

**Tenant isolation and roles**
- Every id the browser sends is looked up inside the right team or parent before anything happens: board tasks through a team-scoped board query, a task's subtasks, comments, checklist items, approvals and attachments through that task, labels, fields, templates and rules per team, cross-board moves per team, saved views per user and board, dashboard layouts per team, user and view.
- A policy check follows every lookup. Opening another team's task or board returns 404 (tested for the panel and `/lists/{id}`).
- Livewire model properties cannot be swapped by the client; sensitive ids are also `#[Locked]`.
- Ids that link records are checked against the team: assignees, labels, blockers (same board only), collaborators, approvers (only the named approver can decide), custom fields, and every reference inside an automation rule. Rules re-check that their author is still a member before acting.
- The role matrix holds on the server: viewers read only; editors create and update; admins and owners delete, archive and manage labels, fields, rules, audit and integrations; member and role management is owner-only, so nobody can raise their own role. Internal notes are hidden from viewers in the thread, the AI summary input and notifications.

**Files, XSS and injection**
- Attachments are stored on the private disk under server-chosen paths, type-checked by content, size-limited, downloaded as `application/octet-stream` with nosniff, and deleted on removal and purge. Downloads check the file belongs to the task.
- Comments are escaped piece by piece with only mention highlighting added; project links must be `https`; every raw output is server-authored; no `x-html`.
- Every model lists its fillable fields; raw SQL pieces are fixed or bound; LIKE wildcards are escaped; the CSV export is safe against formula injection and is audited.

**Sign-in and SSO**
- InfoDot hand-off: POST-only, exact-host Origin check, single-use tokens, session regenerated, redirects limited to safe in-app paths; an unverified local account is not taken over (claim-code flow); a mismatched InfoDot id is refused.
- OIDC client: PKCE, one-time state, nonce, token age and lifetime checks, signed single-use back-channel logout that deletes sessions, rate-limited claim codes.
- Local login and registration are blocked while SSO is on; public registration is closed; login limiter 5/min; app 300/min; Livewire 900/min.

**Notifications**
- Dot.Notify calls are queued after commit, have 5 s timeouts, 3 tries with backoff, a circuit breaker and stable idempotency keys, are HMAC-signed at send time, and carry no comment text; logs hold no addresses or secrets.
- In-app notifications respect preferences; comment, mention and event recipients are team-scoped; actors never notify themselves; broadcasts use private channels with fail-closed auth.
- The queue worker runs every 2 minutes with `retry_after` 90 > worker timeout 60 > job timeout 15, so jobs do not run twice.
- The essential-only matching works and keeps the heartbeats and due-soon reminders (probe test); `/up/scheduler` shows both heartbeats fresh in production.
- Recurring tasks are created when a task is completed, not by the scheduler, so the cron order does not affect them.

**Audit log**
- Append-only with no edit or delete path, visible only to owners and admins of the current team; the observer captures setup changes from every code path, rules included; the report export is audited.

**Functional, performance and operations**
- 1,418 tests and 41 Dusk tests green; constant query counts up to 8,000 tasks, guarded by `LargeBoardTest`; transactional card placement with a stale-move guard; recurrence and automation runs idempotent through unique indexes.
- Deploy: confirm input, branch check, CI gate, manifest check, staged assets, rollback copy (mode 600, keeps 3), maintenance-mode trap, orphan-migration quarantine, forced `APP_DEBUG=false` and `APP_ENV=production`, flocked verified crontab, `queue:restart`, a retrying smoke check with a debug-page probe.
- Probes: `/up`, `/ready` (database, pending migrations, cache, storage, scheduler), `/up/scheduler`. Custom error pages.

**Accessibility and UX**
- axe: 0 violations on 204 loads (one false positive). `lang` set, one `h1` per page, no horizontal overflow at any width, a working skip link.
- A real keyboard alternative to drag (Alt+arrows, announced through a live region, focus kept on the card).
- Icon buttons named; ticks are `role="checkbox"` with `aria-checked`; the phone drawer is fully managed.
- Viewers see no controls they cannot use, and setup pages explain why; good first-run and empty states; full dark token set; reduced motion honoured.

## 5. Remediation plan

One PR per phase, each merged on green CI with the owner's go-ahead. Deploys:
- one at a time, never overlapping another Dot deploy;
- each preceded by InfoDot `backups.yml` for this app (key `tasks`): mode=run, then mode=verify.

Phases follow the brief's priority order. Each fix gets a regression test, and each phase re-runs the full suite, Dusk and the probe tests, and checks that the fix adds no new problem (the Dot.Design lesson: a fix there held a SQLite write lock and broke concurrent saves).

| Phase | Scope | Findings |
| --- | --- | --- |
| **EA-1 Data integrity and security** | Stop account deletion from destroying shared data: `task_lists.owner_id` and comment/activity authors become nullable with `nullOnDelete` ("Former member"); `DeleteUser` hands shared boards to the team owner and writes an audit row; only the user's own Inbox goes. Re-sync memberships on every sign-in path (and a cached per-request membership check). Per-team AI cap plus a per-user AI rate limit; summaries need edit rights. `composer update` for symfony, web-auth and spomky packages. Dashboard view guard; Inbox channel uses the board policy and broadcasts only the id; comment deletion keeps others' replies ("comment removed"); throttle `/auth/ecosystem`; pin CSP `connect-src`/`form-action`; turn off private-disk serving; trim `/api/user`. SSO-safe self-deletion (fresh SSO sign-in instead of a password), a "download my data" export, retention for AI logs, and file clean-up on team or user purge. Privacy policy update (**owner approves wording**) | S-01, S-02, S-04..S-11 |
| **EA-2 Database and deploy safety** | SQLite settings from `.env` with safe defaults (WAL, `busy_timeout` 5000, `synchronous=NORMAL`, `IMMEDIATE`), with a concurrency test that proves no lost writes and no long-held lock. Consistent snapshot (`VACUUM INTO` inside maintenance mode, then `PRAGMA integrity_check`) before `migrate`. Pin the deploy to the CI-tested SHA. Separate CI and deploy concurrency groups. Make the app-folder smoke probe content-aware and skip it when the document root is `public/`. Missing indexes (additive migration) | P-01, O-01..O-04, P-05 |
| **EA-3 Communication and cron** | Add `tasks:run-rules` to the essential list (**owner confirms**) and strengthen `EssentialCronTest` (named jobs, listener fires). Show a notice in the rules UI while delayed actions are paused, and the same for escalations if they stay paused. Email opt-out on task create. Unassign on member removal; filter due-soon, rule-failure, approval and escalation recipients by membership; recurrence skips departed assignees. Dedup due-soon per due date. Mail guard in deploy (fail on `log` in production, `no-reply@infodot.co.za` fallback). Invitation mail queued with failure handling. Report the final Notify failure to `failed_jobs`. Notification centre: mark-read and mark-all, badge refresh, task-level links, https links, pruning. Branded mail theme and invitation copy | E-01..E-14, F-01 |
| **EA-4 Audit trail** | Record membership and role changes from the InfoDot sync (with old and new role); task archive, delete, restore and purge; custom-field and label changes; comment deletion; invitations; team rename and deletion; rule and escalation decisions; file downloads; sign-in, refused sign-in, sign-out, 2FA and account deletion, with IP and user agent. Keep audit rows when a team is deleted (no cascade; keep an archived team id). Keep a tombstone of purged task history. `/audit` filters and CSV export | A-01..A-06 (S-03 in the security audit) |
| **EA-5 Performance and functional** | Count subtasks instead of loading them; per-column limits with a count; bound archived lists. Replace the 20 s full reload with a cheap version-stamp check. Slim the list cells (shared selects). Bound the scheduled scans. Escalation decisions as conditional updates in a transaction; the remaining multi-write paths in transactions. Busy and disabled states on every Livewire submit (no duplicate tasks). Measure board, list and save times on SQLite before and after | P-02..P-04, P-06, Q-03, F-02, U-01 |
| **EA-6 UX and accessibility** | One shared dialog wrapper (focus in, trap, Escape, focus return) for the task panel, New task, quick add, find and Columns. Page titles through `AppLayout`. An error component with `aria-invalid`, `aria-describedby` and a live region. A 3:1 control-edge token. Panel label, `aria-sort`, toast announcement, saved confirmation, phone board snap and indicator, My Day and timeline at phone width. Restyle the Jetstream leftovers and hide password panels for SSO accounts. Wire the axe sweep and keyboard flows into CI. Design work goes through the installed design skills inside the recorded Job Card direction, with the Impeccable check before it is called done | X-01..X-12, U-02..U-07 |
| **EA-7 Code quality, CI and operations** | Commit a Larastan config at level 5 (typed relations and `currentTeam` first, then a baseline with a falling count) and gate CI on it. Pint clean and gated. `composer audit`, `npm audit` and `composer validate` in CI, Dependabot, actions pinned by SHA. `SECURITY.md` and `security.txt`. Log rotation defaults. Schedule `queue:prune-failed` (non-essential; owner decides). Remove dead code. Reconcile the docs (SQLite, CI jobs, restore, backups) | Q-01, Q-02, Q-04..Q-06, O-06..O-09 |
| **EA-8 Independent re-score** | Three fresh reviewers who did not do the work, on the merged result. Fix what they find. Write `docs/programme/EA_FINAL_REPORT.md` with the Phase 12 scorecard and the Phase 13 deliverables | all |

## 6. Owner items (not done here)

| Item | Exact action |
| --- | --- |
| Cron order | Confirm `tasks:run-rules` joins the essential list (it sends notifications). Decide whether escalation detection, the purge of removed tasks and the audit prune run as recorded exceptions, or stay paused with a notice in the UI and the privacy record |
| Mail | Confirm the host `.env` has a working `MAIL_*` (as copied from InfoDot for Dot.Files and Dot.Design), then approve one test send to an address you name |
| Notify | Confirm `NOTIFY_INGEST_*` is set on the host; teams without an InfoDot team id get no email by design |
| SSO | Confirm whether `DOTSSO_ENABLED` is on in production and whether InfoDot sends a back-channel logout when someone leaves a company (S-02) |
| DMARC | Move `_dmarc.infodot.co.za` from `p=none` to `p=quarantine` with a `rua` address once mail is confirmed; tighten SPF from `~all` to `-all` |
| Privacy policy | Approve the updated wording (EA-1 drafts it) |
| Backups | Run InfoDot `backups.yml` mode=inventory once to confirm the `tasks` key is found since the document root moved to `public/` |
| Guardian | Set the Guardian token on the host so `/guardian/health` and its failed-jobs check go live |
| Logs | Set `LOG_STACK=daily` and `LOG_LEVEL=warning` in the host `.env` (EA-7 changes the defaults) |
| Branch protection | Your call: require the three CI jobs on `main` |
| Screen reader | A manual VoiceOver or NVDA pass by a person |
