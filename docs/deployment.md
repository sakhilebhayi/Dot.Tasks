# Deploying Dot.Tasks

Production target: `https://tasks.infodot.co.za`, on the shared cPanel account that also runs the other Dot apps. This document describes the deploy pipeline in `.github/workflows/`.

**Production state.** The site is live on this pipeline. The subdomain's document root is the app's own `public/` folder (the docroot move; the app folder is not under the web root). **The production database is a SQLite file.** Deploys are manual (`workflow_dispatch` of `deploy.yml`, from `main`); nothing deploys on a push.

**Backups.** Two layers:

- **Nightly host backup** (not in this repository): InfoDot's `tools/backup-host.sh` runs on the host at 02:40 and backs up every Dot app, this one included; the copies are pulled to the owner's Mac daily. Before an EA deploy, InfoDot's `backups.yml` (mode=run, then mode=verify) takes and checks one on demand.
- **Pre-deploy snapshot** (this pipeline): every deploy copies the SQLite database with `VACUUM INTO` once maintenance mode is on, checks the copy with `PRAGMA integrity_check`, and only then changes code or runs migrations. See "Database" below.
- **On MariaDB** (rehearsed in `mariadb.yml`, not used in production): the deploy makes a `.sql.gz` with `mariadb-dump` instead (`scripts/deploy/mariadb-copy.php`), reads it back to the end and checks that every table is in it. Restore into an empty database: `php artisan down; gunzip -c <copy> | mariadb <database>; php artisan up`.

| Workflow | Runs | What it does |
|---|---|---|
| `ci.yml` | every PR, pushes to `main`; called by `deploy.yml` as its gate | Three jobs on PHP 8.4: **tests** (PHPUnit on in-memory SQLite, including `SqliteConcurrencyTest`, which also runs writer processes against a SQLite file), **postgres** (the same suite on PostgreSQL 16) and **browser** (Dusk against a built app on a SQLite file). No Pint and no deploy-style asset build. |
| `drift.yml` | manual, **read-only** | Compares every tracked file of `main` with the host's copy (sha256) and prints counts and paths. |
| `deploy.yml` | manual: `confirm=deploy` (`adopt` was the one-time takeover) | See "What a deploy does". |

Both manual workflows refuse to run from any branch except `main`. A deploy ships **the commit the run started on** (`github.sha`): the CI gate tests it, the runner builds the frontend from it, and the host checks out exactly that commit (see "What a deploy does").

**CI jobs (EA-7).** `quality` (Pint, PHPStan level 5 with a baseline that may only fall, `composer validate --strict`, `composer audit --locked`, `npm audit`), `tests` (PHPUnit on in-memory SQLite, plus the SQLite-file concurrency test), `postgres` (the same suite on PostgreSQL 16) and `browser` (Dusk, the axe-core sweep and the dialog keyboard test). Every action is pinned to a commit; Dependabot proposes updates weekly (composer, npm) and monthly (actions). The PHPStan baseline (`phpstan-baseline.neon`) is mostly Livewire `#[Computed]` properties that Larastan cannot see without a Livewire extension, which would be a dependency change and needs approval; fix an error and delete its line, and CI keeps the rest from growing. Logs rotate daily (14 files kept; the deploy changes `LOG_STACK=single` to `daily`), and failed jobs older than 30 days are pruned daily once the cron order allows it.

**CI concurrency.** `ci.yml`'s group is `ci-<workflow>-<event>-<ref>`. Inside `deploy.yml`'s gate the workflow and event are the caller's (`Deploy to Production`, `workflow_dispatch`), so a release's gate and the push CI of the same commit never cancel each other. Only pull requests cancel an older run of the same branch; every push to `main` runs to the end.

## History: the stack the first release carried

Kept for reference: the first release carried a trunk with these PRs stacked on it. Their work is on `main` today (for example the `App\Providers` classes from #5 exist).

| PR | Branch | What it adds | Migrations / data |
|---|---|---|---|
| #3 | `fix/tasks-integrity` | AI breakdown fix, tenancy scope, validation, `/up/realtime` no longer leaks detail | indexes on `tasks` (additive) |
| #4 | `feat/sso-redeem` | signed InfoDot SSO redeem | `teams.infodot_team_uuid` (nullable, unique) |
| #5 | `fix/tasks-fortify-jetstream` | restores `app/Providers`, `app/Actions`, `TeamPolicy`, which were never in git | none |
| #7 | `feat/task-workflows` | viewer role, role-aware policies, labels | none stated |
| #8 | `feat/task-workflows-filters-archive` | board filters, My tasks, archive and soft delete | `tasks.archived_at`, `tasks.deleted_at`, `task_lists.archived_at` (plain nullable timestamps) |
| #9 | `feat/task-workflows-collab` | mentions, dependencies, dashboard stats | `tasks.creator_id`, new `task_dependencies` |
| #10 | `feat/notify-events` | task events to Dot.Notify (queued job) | none |

At the time, on the trunk alone, `bootstrap/providers.php` lists `App\Providers\*` classes that **do not exist** (PR #5 shows `POST /login` answering 500 with "Rate limiter [login] is not defined" and registration failing). Laravel skips missing providers silently, so the app boots but sign-in and registration are broken. **Do not deploy before #3 to #5 are merged into the trunk.** (The stack tip was served locally with a production `.env`: `/`, `/login`, `/up` answered 200 and `POST /up` 405 with no debug page.)

Migrations are not run by `adopt` (unless you ask), but **a normal `deploy` always runs them**. The rollback copy contains a SQLite file; it does **not** contain a PostgreSQL or MySQL database.

None of these migrations rewrites existing rows according to their PR descriptions (columns, indexes and a table are added). Back up anyway: nothing here has been run against production data, and the Postgres paths were only exercised on a throwaway local database.

## Reverb does not run here

This app broadcasts over Reverb (`deploy/reverb.service` is for a VPS). Reverb is a long-lived websocket server and shared cPanel allows no daemons, so **the pipeline never starts, reloads or proxies it**. What happens instead:

- The frontend is built on the runner with no `VITE_REVERB_*` values. The bundle then never creates `window.Echo`, so browsers never open a websocket (checked in `resources/js/echo.js`: it only initialises when `VITE_REVERB_APP_KEY` is set).
- What stops: the task board stops updating for other people while it is open (resources/views/livewire/tasks/task-board.blade.php subscribes to private-task-list.{id} and does nothing without window.Echo). Nothing else in Tasks is live.
- The open board, list, calendar, timeline, My Day and team views reload themselves every 20 s (`pulse()` in `resources/js/drag.js`; skipped while the tab is hidden, offline, dragging or typing), so other people's changes appear within about 20 s.
- Set `BROADCAST_CONNECTION=log` in the host `.env`. With `reverb`, every broadcast job is queued for a server that does not exist and fails (the deploy prints a warning when it sees `reverb`). `.env.example` ships `reverb`.
- To get live updates later you need a host that can run `php artisan reverb:start` under a supervisor, a TLS websocket proxy, and a rebuild with `VITE_REVERB_*` set at build time. That is a separate piece of work, not a setting.

## Scheduler and queue (cron)

The pipeline installs these through the account's **shared crontab**, marked `# dot-tasks`:

```
* * * * * cd <app folder> && <php> artisan schedule:run > storage/logs/cron-scheduler.log 2>&1 # dot-tasks
* * * * * cd <app folder> && <php> artisan queue:work --stop-when-empty --tries=3 --timeout=60 --max-time=50 > storage/logs/cron-queue.log 2>&1 # dot-tasks
```

`schedule:run` is needed because `routes/console.php` schedules the jobs that send notifications: `tasks:check-due-soon` (07:00) and `tasks:run-rules` (every five minutes: delayed and retried rule actions, the "overdue" trigger, rule notifications); without the line no due-soon reminders go out and no rule runs, with no error. Under the owner's essential-only cron order (`config/dot_cron.php`, `php artisan dot:cron-status`) only those two and the heartbeats run. Paused until the order is lifted: `tasks:detect-escalation-candidates` (07:30; the Escalations page says suggestions are paused), `tasks:purge-removed`, the audit `model:prune`, `tasks:prune-notifications` (03:50 UTC: read notifications older than 90 days, unread older than 180; `--dry-run` counts without deleting) and `tasks:publish-metrics`.

**Mail (EA-3 E-07).** Team invitations and claim codes are Laravel mail; reminders and assignment emails go through Dot.Notify. The deploy stops before changing anything when `MAIL_MAILER` is `log`, `array` or unset, and prints the mailer and the sender's domain only. The sender falls back to `no-reply@infodot.co.za` and the name to `APP_NAME` (`Dot.Tasks`). An invitation whose email the mail server refuses is withdrawn and the admin is told. `queue:work` is needed for `SendNotifyEvent` (PR #10) and for the `ShouldBroadcast` board event. Note `.env.production.example` says `QUEUE_CONNECTION=redis` and the shipped `deploy/queue-worker.service` runs `queue:work redis`: do not copy either; the cron worker uses whatever `QUEUE_CONNECTION` the `.env` says (`database`).

How the write is made safe (copied from the Dot.Agents/Dot.docs pipelines, after two incidents):

- The write takes the account-wide lock `~/.dot-crontab.lock` (`flock`, waits up to 120 s), because deploys of different apps can coincide and one crontab is shared by every Dot app.
- `crontab -l` can transiently answer *empty*. A read counts only if it is non-empty or the host says "no crontab for"; it is retried five times, and the pipeline **refuses to write** after five bad reads (an empty read once led a pipeline to install an empty crontab and kill Dot.Mines' scheduler for six weeks).
- Only lines carrying `# dot-tasks` are replaced; every other line is kept. After the write the crontab is read back: the number of other lines must be unchanged and ours must be exactly 2, otherwise the previous crontab is written back and the run fails.
- If a hand-made cron line for this app exists (no marker) it is left alone and a warning says so: delete it in cPanel (Cron Jobs) or the scheduler and worker run twice.
- Each line writes its last output to `storage/logs/cron-scheduler.log` / `cron-queue.log` (overwritten every minute): read these first when a job seems not to run.
- `queue:restart` runs after the write so a worker that started before the release exits and the next minute's worker has the new code.
- The queue worker is cron-driven (`--stop-when-empty --max-time=50`, one per minute), not a daemon. Jobs wait up to a minute for a worker. Do not use the repository's `deploy/queue-worker.*`, `deploy/scheduler.*` files here: they are for a server with systemd or Supervisor.

## Database: SQLite in production

The production database is one SQLite file. Web requests, sessions, the database cache and queue, the cron worker and the scheduler heartbeat all write to it, so `config/database.php` sets the connection up for concurrent writers. Each value can be changed from `.env`; the defaults are the safe ones and need no entry:

| `.env` | Default | Why |
|---|---|---|
| `DB_BUSY_TIMEOUT` | `5000` | A writer waits up to 5 s for the lock instead of failing at once with "database is locked". |
| `DB_JOURNAL_MODE` | `wal` | Readers never block the writer and the writer never blocks readers. Needs a local disk (the cPanel home folder is). Creates `<file>-wal` and `<file>-shm` beside the database. An in-memory database (the test suite) stays in `memory` mode. |
| `DB_SYNCHRONOUS` | `normal` | The safe pairing with WAL: a power cut can lose the last commit, never corrupt the file. |
| `DB_TRANSACTION_MODE` | `IMMEDIATE` | A transaction takes the write lock when it begins, so a read-then-write (card placement reads a column and renumbers it; adding a card reads the column's last position) waits its turn instead of failing when it upgrades its lock, which `busy_timeout` cannot help with. `lockForUpdate()` does nothing on SQLite; this is what serialises those writers. |

Proof (`tests/Feature/SqliteConcurrencyTest.php`, runs in CI): six PHP processes boot the app against one SQLite file and move and add cards on one board at the same time (240 operations). With these settings all 240 land, none sees "database is locked", no two cards share a position, `integrity_check` is `ok`, and the slowest single operation waits about 0.3 s. With the old settings (DEFERRED, rollback journal) the same run lost 210 of 240 to "database is locked".

Keep transactions short. Nothing slow runs inside one today: notifications to Dot.Notify, Dot.Analytics and Dot.Files calls and the AI breakdown happen after the commit (queued jobs use `afterCommit`, automations use `DB::afterCommit`). A new transaction must not call out over HTTP, send mail or do file work while it holds the write lock: every other writer waits for it, and after 5 s they fail.

The first request after a deploy switches the file to WAL by itself (the setting is persistent in the file).

**Pre-deploy snapshot.** Every deploy, right after `php artisan down` and before the code changes or a migration runs, copies the database with `VACUUM INTO` (plain PHP PDO; the host needs no `sqlite3` command), opens the copy and requires `PRAGMA integrity_check` = `ok`. The copy is `~/dot-tasks-db-<mode>-<time>.sqlite`, mode 600, outside every web root; the newest three are kept. If the snapshot cannot be taken or does not check out, the site is brought straight back up on the release it was running and the run stops: no code and no migration was changed. The database file inside the tar rollback copy is a hot copy taken while the site was still serving; the snapshot is the restore point.

Restore a snapshot (over SSH, in the app folder): `php artisan down`; `cp ~/dot-tasks-db-<mode>-<time>.sqlite <database file>`; `rm -f <database file>-wal <database file>-shm`; `php artisan up`. Restore the code to the matching release too if a migration changed the schema (the tar copy, or a deploy of the earlier commit).

## Prerequisites checklist

Do these once, in this order. A box ticked here means the item exists on the host or in GitHub, not just that you decided it.

**Domain and host**

- [ ] DNS for `tasks.infodot.co.za` points at the cPanel account, and AutoSSL has issued a certificate (the smoke check requests `https://tasks.infodot.co.za`).
- [ ] cPanel subdomain `tasks.infodot.co.za` with its docroot at `~/tasks.infodot.co.za`.
- [ ] MultiPHP: PHP 8.4 for that subdomain (`composer.json` needs `^8.3`, CI tests 8.4), and `php -v` over SSH shows the same version (cron and the pipeline run the CLI `php`). Extensions: the PDO driver you chose, `mbstring`, `openssl`, `curl`, `fileinfo`, `tokenizer`, `xml`, `ctype`, plus `intl` and `bcmath` (CI installs both).
- [ ] `composer`, `git`, `rsync` and `flock` exist for the SSH user (the pipeline fails with a clear message when `flock` is missing). There is no Node on the host and none is needed.
- [ ] An SSH key for GitHub Actions in the cPanel account's `authorized_keys`, and the host's key fingerprints for `DEPLOY_KNOWN_HOSTS`.

**Database**

- [ ] Production uses SQLite (`DB_CONNECTION=sqlite`; `DB_DATABASE` an absolute path, or unset for `database/database.sqlite`). The suite also runs on PostgreSQL 16 in CI; and on MariaDB 11.4 in `mariadb.yml`. `.env.example` defaults to PostgreSQL for development. With the document root on `public/`, the database file is not under the web root.

**The app folder (first install, by hand)**

The pipeline updates a live install; it does not create one. Layout, as on the other Dot apps on this account:

```
~/tasks.infodot.co.za/            docroot (what the web server serves)
  index.php            shim: <?php require __DIR__.'/tasks/public/index.php';
  .htaccess            Laravel rewrite rules
  build -> tasks/public/build     (the deploy creates this link if it is missing)
  images -> tasks/public/images ; apple-touch-icon.png, favicon-16x16.png, favicon-32x32.png, robots.txt  (each -> tasks/public/<name>)
  tasks/                the app folder = DEPLOY_PATH (artisan is here)
```

- [ ] Put a copy of the code in `~/tasks.infodot.co.za/tasks/` (cPanel Git clone of `main`, or an upload; it need not be current: `adopt` replaces tracked files) and create `.env` there (skeleton below). `.env` must exist, or the deploy stops before touching anything.
- [ ] `php artisan key:generate --force` once on the host. Jetstream two-factor secrets are encrypted with it: changing it later breaks them.
- [ ] The docroot files above. Tasks's `public/` has **no `.htaccess` in git**, so there is nothing to copy: create `~/tasks.infodot.co.za/.htaccess` with the stock Laravel rules (Dot.Central's copy):

  ```apache
  <IfModule mod_rewrite.c>
      <IfModule mod_negotiation.c>
          Options -MultiViews -Indexes
      </IfModule>

      RewriteEngine On

      # Handle Authorization Header
      RewriteCond %{HTTP:Authorization} .
      RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

      # Handle X-XSRF-Token Header
      RewriteCond %{HTTP:x-xsrf-token} .
      RewriteRule .* - [E=HTTP_X_XSRF_TOKEN:%{HTTP:X-XSRF-Token}]

      # Redirect Trailing Slashes If Not A Folder...
      RewriteCond %{REQUEST_FILENAME} !-d
      RewriteCond %{REQUEST_URI} (.+)/$
      RewriteRule ^ %1 [L,R=301]

      # Send Requests To Front Controller...
      RewriteCond %{REQUEST_FILENAME} !-d
      RewriteCond %{REQUEST_FILENAME} !-f
      RewriteRule ^ index.php [L]
  </IfModule>
  ```
- [ ] The app folder itself must not be downloadable. Once the document root is `public/` (as in production now) it is not under the web root and the probe is skipped. Otherwise the deploy writes a `Require all denied` `.htaccess` into the app folder, and after the release the probe requests `/tasks/.env`, `artisan`, the SQLite file and six more paths. A 200 counts as a leak only when the body really is that file (`APP_KEY=` in `.env`, `SQLite format 3` at the start of the database, `ComposerAutoloaderInit` in `vendor/autoload.php`, ...): the host's bot page and the app's own pages also answer 200 to a runner. Bodies are never printed.
- [ ] Remove any hand-made cron lines for this app in cPanel (the pipeline installs its own).

**Host `.env` skeleton** (no secret values here; fill them on the host only)

```
APP_NAME="Dot.Tasks"
APP_ENV=production
APP_KEY=                      # php artisan key:generate --force, on the host, once
APP_DEBUG=false
APP_URL=https://tasks.infodot.co.za

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=error

DB_CONNECTION=sqlite
DB_DATABASE=/home/<user>/tasks.infodot.co.za/tasks/database/database.sqlite
# DB_BUSY_TIMEOUT, DB_JOURNAL_MODE, DB_SYNCHRONOUS, DB_TRANSACTION_MODE: leave unset (safe defaults, see "Database")

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=database
BROADCAST_CONNECTION=log      # not reverb: see "Reverb does not run here"
FILESYSTEM_DISK=local

MAIL_MAILER=smtp
MAIL_SCHEME=smtp              # or smtps, as the host's SMTP requires
MAIL_HOST=
MAIL_PORT=
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS="no-reply@infodot.co.za"
MAIL_FROM_NAME="${APP_NAME}"

# SSO through InfoDot (the secret must equal ECOSYSTEM_SECRET_TASKS in InfoDot's .env)
INFODOT_REDEEM_URL=https://infodot.co.za/api/ecosystem/redeem
INFODOT_PLATFORM_KEY=tasks
INFODOT_SERVICE_SECRET=

# Platform switcher links: one DOT_<KEY>_URL per platform in config/ecosystem.php
DOT_INFODOT_URL=https://infodot.co.za
# DOT_<KEY>_URL=https://<key>.infodot.co.za for each app you link to

# Optional AI task breakdown (without a key the UI says "AI breakdown unavailable")
ANTHROPIC_API_KEY=

# Email via Dot.Notify (blank = nothing is sent)
NOTIFY_INGEST_URL=
NOTIFY_INGEST_SECRET=
NOTIFY_PLATFORM_KEY=tasks

# Copies of task files in Dot.Files (blank = the action stays hidden).
# FILES_PLATFORM_SECRET here equals DOT_SERVICE_SECRET_TASKS on Dot.Files.
FILES_PLATFORM_SECRET=

# Back to report-only without a deploy, if the enforced script policy blocks something.
# SECURITY_CSP_REPORT_ONLY=true
```

Why these values: `QUEUE_CONNECTION`, `CACHE_STORE` and `SESSION_DRIVER` must be `database` (there is no Redis; `.env.production.example` says `QUEUE_CONNECTION=redis`). `APP_ENV=production` and `APP_DEBUG=false` are forced by every deploy anyway. The `DOT_*_URL` values matter: `config/ecosystem.php` defaults them to `https://<key>.infodot.app`, which is not where these apps run, and the platform switcher builds its links from them. Mail: with `MAIL_MAILER=log` (the default) verification and password-reset emails vanish; use the SMTP account the other Dot apps use.

**InfoDot (the SSO hub) and Dot.Notify**

- [ ] In **InfoDot's** `.env`: `ECOSYSTEM_SECRET_TASKS` = a new random value (`openssl rand -hex 32`). In this app's `.env`: `INFODOT_SERVICE_SECRET` = the same value, `INFODOT_PLATFORM_KEY=tasks`. Until the secret is set, SSO sign-in does not call InfoDot.
- [ ] Mark `tasks` live in InfoDot's platform registry. InfoDot refuses to redeem tokens for platforms not marked live, so every sign-in would be refused with 403. (In this repo's copy of `config/ecosystem.php` each platform has an `active` flag; InfoDot's own registry is the authority.)
- [ ] Check that InfoDot's `ECOSYSTEM_TRUSTED_DOMAINS` (named in InfoDot's `docs/deployment-cpanel.md`) allows `tasks.infodot.co.za`.
- [ ] Companies: the first sign-in by an InfoDot owner or admin creates the company's team here, linked by `teams.infodot_team_uuid`; a team that predates SSO is linked by hand with `php artisan infodot:link-team {team} {infodot-team-uuid}` (see the SSO PR).
- [ ] Email through Dot.Notify is **off** until `NOTIFY_INGEST_URL` (the full endpoint, `https://notify.infodot.co.za/api/ingest/events`) and `NOTIFY_INGEST_SECRET` are both set in this `.env`. The secret must equal `NOTIFY_INGEST_SECRET_TASKS` in **Dot.Notify's** `.env`; the company must be linked in Notify (`php artisan infodot:link-team`) and must switch the events on in Notify's Connected apps page. Sends are queued, so the cron worker must be running. Events: `task.assigned`, `task.due_soon`, `task.escalated`, `task.mentioned`.
- [ ] This app reads no `ANALYTICS_*` variables (the only analytics reference in `config/ecosystem.php` is the `DOT_ANALYTICS_URL` link target).

**GitHub**

- [ ] Repository secrets: `DEPLOY_HOST` (`tasks.infodot.co.za`), `DEPLOY_USER`, `DEPLOY_SSH_KEY`, `DEPLOY_KNOWN_HOSTS`. `DEPLOY_PATH` is optional; set it to `/home/<user>/tasks.infodot.co.za/tasks` to skip discovery (without it the app is the one `artisan` within two levels of `~/tasks.infodot.co.za`; zero or several is an error, not a guess). Do not set `DEPLOY_PATH` to a folder outside `~/tasks.infodot.co.za`: the docroot is taken as its parent folder.
- [ ] No GitHub environment or required reviewer is configured by these files. If you want a second pair of eyes before a release, add a protection rule yourself.

## First deploy, in order

1. Tick the checklist above, then take a **database backup** in cPanel and copy `.env` (and `APP_KEY`) somewhere safe.
2. If the folder already holds a running copy of the app, run **Drift Report** (`drift.yml`, from `main`) and read it: how many tracked files differ, which are absent, host-only migrations.
3. Run **Deploy to Production** with `confirm=adopt`. It makes a rollback copy, turns the folder into a checkout of `origin/main` without deleting anything untracked (`.env`, `storage/`, uploads), installs dependencies, ships the build, forces `APP_DEBUG=false` and `APP_ENV=production`, **lists** pending migrations (it does not run them), rebuilds caches, installs the cron lines and checks the site.
4. Read the pending-migration list and the stacked-PR table above. Back up again if the list contains a data-changing migration.
5. Run **Deploy to Production** with `confirm=deploy` (or `adopt` with `migrate=migrate` if you want the takeover to migrate). It runs the CI gate first, then everything above, and always migrates.
6. Open the site, sign in through InfoDot, and watch `storage/logs/cron-queue.log` once to see a worker run.

## Every release after that

Run **Deploy to Production** with `confirm=deploy`, started from `main`. It ships the commit `main` pointed at when the run started.

## What a deploy does

1. **Check the inputs**: `confirm` must be `deploy` or `adopt`; the run must start from `main`. The run's commit (`github.sha`) is recorded: it is the one commit tested, built and deployed.
2. **CI gate**: the whole of `ci.yml` (SQLite, PostgreSQL and Dusk jobs) on that commit. Red means nothing was touched. It runs in its own concurrency group, so a push to `main` cannot cancel it.
3. **Build on the runner** from that commit (the checkout is verified), `npm ci && npm run build`, Node 22, then check `public/build/manifest.json`: every `resources/css|js/...` path an `@vite()` call asks for is a manifest key, and every built file exists and is non-empty.
4. **On the host**: a rollback copy `~/dot-tasks-<mode>-<time>.tgz` (the newest three kept; excludes `vendor`, `node_modules`, `storage/logs`, `public/build`); a fetch of `main` and a check that the tested commit is on it (equal to `origin/main`, or behind it with a warning if `main` moved on while the gate ran; anything else stops the run before maintenance mode); maintenance mode; the **SQLite snapshot** (above; a failure brings the site back up and stops); `git reset --hard <tested commit>`, checked afterwards; host-only migration files moved to `~/dot-tasks-quarantine-<time>/`; `composer install --no-dev`; `.env` invariants; the staged build swapped into `public/build` and mirrored into the docroot's `build/`; migrations; targeted cache clears and rebuilds; `php artisan up`.
5. **Cron lines** (above).
6. **Smoke check from the runner**: `/` and `/login` answer 200 (or `/login` hands over to `/sso/login`), `/up` answers 200, every built CSS and JS file answers 200 from `/build/`, and a `POST /up` (a harmless 405) does not return a debug page. Each page is asked up to three times (the host's edge firewall sometimes refuses a runner IP with 403).
7. **App-folder probe**: skipped when the document root is `public/`; otherwise content-aware, as in the checklist above.

Never touched: `.env` (except forcing `APP_DEBUG` and `APP_ENV`), `storage/`, `database/` (the SQLite file is only read for the snapshot, and changed by the migrations), uploads.

## If a run fails

- **Before maintenance mode** (inputs, CI gate, build, SSH, upload, the early host checks, the tested commit not on `main`): the site is still serving the previous release. The log says so. Fix and re-run.
- **The SQLite snapshot fails**: the site is brought back up at once on the release it was running (code and database unchanged) and the run is red. Usually disk space or a wrong `DB_DATABASE`; the PHP error is in the log.
- **After the snapshot** (code, composer, migrations, caches): the site is left **down on purpose**, with the rollback copy's and the snapshot's names in the log, rather than guessing at an automatic rollback. Read the log, fix the cause and re-run the workflow in the same mode (a clean run brings the site up), or restore by hand.
- **After `php artisan up`** (cron lines or smoke check): the site is serving the new release; the run is red because a cron line could not be written or a check failed. Read the message; the previous crontab is restored if verification failed.

## Rollback

Code and files: over SSH, put the site in maintenance mode, `tar xzf ~/dot-tasks-<mode>-<time>.tgz -C <app folder>` (tracked files, `.env`, `storage/`), `composer install --no-dev`, rebuild the caches, `php artisan up`. A deploy ships the commit its run started on, so reverting a release for good means reverting the commit on `main` and deploying that.

Database: restore the pre-deploy snapshot as described under "Database" (not the SQLite file from the tar, which is a hot copy). Older points: the nightly host backup. Several migrations have a `down()` that is lossy or a no-op, so restore a snapshot rather than rolling migrations back.

## How to read the log

- Lines starting `==` are the host script's own progress (rollback copy name, release before and after, forced invariants, pending migrations, docroot build state, crontab result).
- `::warning::` lines are things the pipeline saw and did not change: `APP_URL` is `http://`, `BROADCAST_CONNECTION=reverb`, `redis` or `sync` drivers, a stray unmarked cron line, a failed `queue:restart`.
- On the host: `storage/logs/laravel-*.log` or `laravel.log` (depending on `LOG_STACK`), `storage/logs/cron-scheduler.log`, `storage/logs/cron-queue.log`, and `php artisan queue:failed` for jobs that gave up. There is no `server-logs.yml` in this repo (InfoDot has one); use the cPanel terminal.
- The smoke check prints each URL and status. A 403 or 000 after three tries is the host or its firewall, not the app; a 500 on `/login` is the app.

## Known limits

- The EA-2 changes (snapshot, pinned commit, content-aware probe) were exercised against a fake local host: a normal deploy, a commit not on `main`, a failing snapshot, `main` moving on during the run, and a takeover of a folder without `.git`. Their first real run is the next release.
- The shared-crontab block was run against a fake `crontab` (empty first reads, other apps' lines, a stray line, a bad read-back); `flock` itself was not exercised (macOS has none), the real file lock is only as good as the reference pipelines that use it.
- No Reverb (above): no live updates, by design, until a host that can run it exists.
- `/up/scheduler` shows whether cron fires; nothing watches it yet. A dead cron stops `tasks:run-rules`, so rules, delays and dated triggers wait.
- Database backups: the nightly host backup and the pre-deploy SQLite snapshot (above). Restoring is by hand. For a non-SQLite driver the pipeline takes no snapshot; it prints the driver and warns.
- After restoring a backup, run `php artisan tasks:verify-restore --connection=restore --against=pgsql`. It checks migrations, row counts, encrypted values against this `APP_KEY`, and a sample of attached files. Attachments are on the disk under `storage/app/private`, so a database backup alone does not bring them back.
- A deploy always migrates; there is no "deploy without migrating" except in `adopt`.
- A release deploys the commit its run started on; there is no way to pick an older commit or tag except reverting on `main`.
- One server, one crontab, one queue: the worker count is whatever `* * * * *` and `--max-time=50` give you.
- `ci.yml` runs PHPUnit on SQLite and PostgreSQL and the Dusk browser tests. It does not run Pint or PHPStan (EA-7), and `mariadb.yml` runs PHPUnit on MariaDB 11.4.
- `deploy/scheduler.cron` / `scheduler.service` / `scheduler.timer` (PR #9) and `deploy/queue-worker.*` are for a server with its own crontab or systemd; the pipeline installs the cPanel equivalents instead.
- A removed task is restored from the Removed page within 90 days; the purge after that is a scheduled job that is paused under the essential-only cron order (audit D-01).
