# Enterprise readiness audit: final report (Dot.Tasks)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **6.6 / 10**, no Critical, 5 High |
| Independent re-score (EA-8, `dcc77b8`) | **7.0 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |
| Deployed | **No.** EA-1 to EA-8 are merged and none is live: the last two production deploys stopped at the mail guard (the host `MAIL_*` settings), which is an owner item |

No Critical is open. The reviewers found tenant isolation held in every probe (another company's board, task, file and component calls all refused),
viewer and editor limits enforced on the server, an automation rule that stops when its author is demoted, InfoDot sign-in with PKCE, state, nonce,
RS256 only and back-channel logout, private files that always download and are audited, and a deploy that installs exactly the tested commit and takes a
verified SQLite snapshot first. They also found the one number that held the score down: performance at scale was **3.5**.

**What the re-score found about performance, and what it cost me.** On a database of 71,400 tasks (one board of 50,000), a 10,000-task list took 26 s,
the timeline 27 s, the team page 80 s and the reports page over two minutes. The cause was an index I added in EA-2 on `tasks.deleted_at`. SQLite, with no
table statistics (as on the host), chose it for "deleted_at is null", which matches every live task, and then walked the whole table once for each row of
the "blocked by" read: 24 s with the index and 4 ms without it. It is the same mistake as Dopemine's EA-9 index, and my EA-5 measurement (8,000 tasks, one
board) could not show it. It is dropped in EA-8 and the migration no longer creates it. After the fix, on the same database: the 10,000-task list 1.5 s,
the timeline 2.7 s, the team page 5.2 s and the reports page 0.84 s. The reports page also stopped loading every open task to count the blocked ones.

**Why the target is not reached.**

1. **Performance (3.5 scored, better now but not re-scored).** The list, timeline, team and calendar pages still read every task on the board or team
   and group them in PHP: a few seconds and 60 to 130 MB at 10,000 tasks, and long at 50,000. Six people moving cards on a 10,000-task board lost 3 of 90
   moves to "database is locked". These need per-group limits and a cheaper card-placement write.
2. **Functional correctness (6.0).** Reports lost archived finished work (fixed), automation runs could execute twice or after the rule was switched off
   (fixed), "due in N days" used UTC (fixed). Moving a task to another board keeps its dependency links, two simultaneous finishes write history twice, and
   there is no task import or export.
3. **Backups and retention (O-01, S-04).** The only certain database copies are the last three deploy snapshots on the same host. The cron order pauses the
   nightly backup and every retention prune (removed tasks at 90 days, the audit log at 24 months, AI logs, notifications, failed jobs), so the stated
   retention is not enforced. These are owner decisions.
4. **Membership changes arrive at sign-in only (S-01, S-02).** A removed or demoted member keeps their role while their session stays active, and an
   open board then fails with a 500 instead of a clean refusal.
5. **Email (6.8).** A rule run that waits for approval tells no one, and the escalation outcome notices are thin.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #71 | Baseline 6.6, findings register, plan |
| EA-1 data integrity and security | #73 | Account deletion keeps shared work, membership re-check, AI cap |
| EA-2 database and deploy safety | #72 | SQLite tuning, pre-migrate snapshot, pinned commit, indexes (one of them wrong: see section 1) |
| EA-3 communication and cron | #74 | Rules run under the essential order, recipients, dedupe, mail guard, notification centre |
| CI reuse | #75 | A deploy reuses a green CI run for the exact commit |
| EA-4 audit trail | #76 | InfoDot membership, task lifecycle, sign-ins, tombstones, filters and export |
| EA-5 performance and concurrency | #77 | Bounded board, cheap live check, slimmer list, one decision, no double submit |
| EA-6 UX and accessibility | #78 | Dialog focus, titles, errors, control edge, saved, aria-sort, SSO profile, axe in CI |
| EA-7 code quality and operations | #79 | PHPStan gated, audits, Dependabot, security contact, log rotation, pinned actions |
| EA-8 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `dcc77b8`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **8.0** | Security and operations | Tenant isolation, role limits, rules re-checking their author, PKCE sign-in, private audited files, enforced CSP, clean audits; deducted for sign-in-only role refresh, a 500 for a removed member, notification rows left after account deletion, retention prunes paused, anonymous session rows |
| Functional correctness | 15% | **6.0** | Functional | Blocked tasks, recurrence, cascades and the overdue sweep held; reports lost archived work, runs could repeat or outlive their rule, dependencies survive a board move |
| UX/UI quality | 15% | **7.6** | UX and code | One coherent Job Card look, plain wording, good first run and empty states; the done tick drew a 42 px disc over the row, board colour swatches blank, a viewer shown a link that refuses them |
| Accessibility | 10% | **8.3** | UX and code | axe clean on every page, width and theme; dialogs trap and return focus, Alt+arrows move cards; Space did not open a card, several phone targets under 24 px |
| Email and notifications | 10% | **6.8** | Functional | Members only, never the person who caused it, opt-outs honoured, queued with backoff and a breaker; approvals wait silently, thin escalation notices |
| Performance and scalability | 10% | **3.5** | Functional | Board flat to 50,000 tasks; every other large view minutes (one wrong index, whole-set reads); lock failures under six writers |
| Code quality and architecture | 10% | **7.6** | UX and code | PHPStan and Pint pass, 1,507 tests, axe in CI; stale README and wiki, 292 inline styles, a 905-line component |
| Infrastructure and operations | 10% | **7.4** | Security and operations | Pinned manual deploy, snapshot with integrity check, locked crontab, probes; no verified off-host backup, no automatic recovery after a bad release |
| **Weighted total** | 100% | **7.0** | | 6.6 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| P-01 | High | The EA-2 index on `tasks.deleted_at` made the "blocked by" read of a big board take 24 s | **Fixed**: dropped by a migration, the EA-2 migration no longer creates it. Test added. 10,000-task list 25.7 s to 1.5 s |
| P-03 | High | Reports loaded whole task sets for "blocked" and "by person" (over two minutes at 71,400 tasks) | **Fixed**: both are counted in SQL by the same rule; reports page 0.84 s. Tests added |
| F-01 | High | Reports dropped archived tasks, so archiving finished work lowered the past finished count | **Fixed**. Test added |
| U-01 | High | The done tick drew a 42 px green disc that swallowed clicks (fill and press area shared one pseudo-element) | **Fixed**: the fill is its own element. Test added |
| F-02 | Medium | The escalation detector re-proposed daily after a decision | **Fixed for approved** (the task is escalated). A rejected proposal may return on a later eligible run, which an existing test records as the intended design: owner to confirm |
| F-03 | Medium | An automation run could be performed twice | **Fixed**: claimed with one conditional update; a run left claimed by a dead process is given back after 15 minutes. Test added |
| F-04 | Medium | Turning a rule off did not stop its waiting runs | **Fixed**: they are cancelled. Test added |
| F-05 | Medium | "Due in N days" used UTC dates | **Fixed**: the team's day |
| U-02, A-03 | Medium | New board swatches blank and 16 px, named by hex | **Fixed**: 28 px, named colours |
| U-03 | Medium | A viewer saw a Reports link that refused them | **Fixed**. Test added |
| U-04 | Medium | A plain POST (Create board) could be sent twice | **Fixed**: sent once, restored if the page comes back from the back button |
| A-01 | Medium | Space did not open a card | **Fixed** (on the card itself only) |
| C-01 | Medium | README and wiki contradicted the code | **Fixed** for stack, database, calendar and sign-in |
| P-02 | High | List, timeline, team and calendar read every task on the board or team | Open: now seconds, not minutes (list 1.5 s, timeline 2.7 s, team 5.2 s at 10,000 to 71,400 tasks); needs per-group limits |
| P-04 | Medium | Card placement rewrites a whole column inside one write lock; 3 of 90 concurrent moves failed | Open |
| F-06 | Medium | Moving a task to another board keeps its dependency links | Open |
| E-01 | Medium | A run waiting for approval notifies no approver | Open |
| S-01, S-02 | Medium | Role and membership refresh at sign-in only; a removed member's open board returns 500 | Open: needs InfoDot to say when someone leaves, or a periodic re-check |
| S-03 | Medium | Account deletion leaves the person's notification rows | Open |
| S-04, O-03 | Medium | Retention prunes (removed tasks, audit, AI logs, notifications, failed jobs) never run under the essential-only order; one SQLite file holds sessions, cache, queue and data | **Owner**: cron scope |
| S-05 | Medium | Anonymous requests write a session row in SQLite and are unthrottled | Open |
| O-01 | High (to verify) | No verified nightly off-host backup | **Owner**: confirm InfoDot's host backup covers key `tasks` and rehearse a restore |
| O-02 | Medium | No automatic recovery after a bad release; the smoke check does not sign in | Open |
| U-05..U-15, A-02, A-04..A-07, C-02..C-10 | Low/Med | Two "Columns" buttons, eight count tiles on Reports, phone headers and timeline, stock Jetstream team settings, ecosystem error pages, touch targets under 24 px, inline styles, a 905-line component, thin CSS/JS tests | Open: design work through the design skills |
| F-07..F-10, E-02..E-07, S-06..S-13, O-04..O-08, P-05..P-07 | Low | The remaining Low items in the reviewers' reports | Open |

## 5. Regression check

Dropping the `deleted_at` index changes only which index SQLite may use: no query result changes, and the purge, which reads deleted rows by value, is a
scheduled job over a handful of rows. The report counts return the same numbers as before for the same data, plus archived work that was wrongly left out.
The claim on a run is one conditional update inside the existing flow, and a rule turned off now cancels its waiting runs where it used to run them. The
tick fix moves the fill to its own element and leaves the press area as it was. The full suite (1,516 tests), PHPStan (the baseline shrank), Pint and
the browser job (axe sweep and dialog keyboard test) pass. Not re-measured against a real host: the index drop on the production file (the first deploy
applies the migration), and the Create board guard under a slow connection.

## 6. What the owner needs to do

1. Fix the host `MAIL_*` settings so the deploy guard passes, then deploy EA-1 to EA-8 in one release after a verified backup (the first run applies two
   migrations: audit context and the index drop).
2. Decide the cron scope so backups and the retention prunes run, confirm InfoDot's host backup includes `tasks`, and rehearse a restore.
3. Decide how a removed or demoted member loses access sooner than their next sign-in (a back-channel message from InfoDot, or a periodic re-check).
4. Confirm whether a rejected escalation may return to the queue on a later run (today it may) or never.
5. Decide the overview's arrival animations (DESIGN.md says nothing moves on arrival; the code animates it) and whether to add task import and export.
6. Set `main` branch protection (required checks, review) on GitHub.
