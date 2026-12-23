# Shared Knowledge — Decisions & Gotchas

The team's shared memory. Anything non-obvious that would otherwise be re-discovered the
hard way belongs here: environment traps, architectural decisions and their *why*, and
known issues. All agents read this before starting work.

**Adding an entry:** append under the right section with a date. Keep each entry short —
what it is, and what to do about it. Promote recurring plan-file gotchas up here.

---

## Environment & setup gotchas

### Old time zone names depend on the system tzdata
Chrome still reports names like `Asia/Calcutta`. CI (PHP 8.4.28, Nov 2026) no longer lists them, most likely
because Debian/Ubuntu PHP uses the system tzdata, which moved those links to the optional `tzdata-legacy`
package (not verified). Then `timezone:all_with_bc` rejects them, while macOS accepts them. `App\Support\Profile\Timezones::canonical()` maps them to
the current name before validation (profile preferences, `PATCH /api/v1/me`) and in
`User::localTimezone()`. Tests must not assert that an old name is stored.

### Brainitive project keys are Brainitive cards
`BRAI-*` keys in this project (for example `BRAI-41`) identify cards on the Brainitive
project board, not Jira issues. When a user references one, start with the Brainitive MCP
board tools. Only check Jira/Atlassian if the user explicitly asks for that external
tracker.

### Shared Inertia props must work without a session
A 405 (wrong HTTP method) is rendered before any route middleware, so there is no session.
`HandleInertiaRequests` flash props read `$request->hasSession()` first — otherwise the error
page itself crashed with a 500 (fixed with BRAI-76, test in ErrorPagesTest).

### GitHub webhooks are stateless API routes
`/api/webhooks/github/{uuid}` lives in `routes/api.php` (no session/CSRF); the per-project
secret (encrypted column) is the only auth, checked with `hash_equals` over the raw body.
Deployments are matched by window: what reached the deployed ref after the previous successful
deploy to that environment (`github_connections.deployments`). Keep processing idempotent
(upserts keyed by item+kind+repo+identifier) — GitHub redelivers. Since v1.42.0 this is the legacy
mode; the GitHub App webhook is `/api/webhooks/github-app` (see "GitHub App vs manual webhooks").

### E2E suite (Playwright, BRAI-96): how it works and the traps it found
Details in `e2e/README.md`; this lists what isn't obvious.

- **Every run is isolated.** Each local run starts its own `php artisan serve --no-reload` on
  `E2E_PORT` with its own Postgres database, `brainitive_e2e_<port>`. `--no-reload` makes it pass
  the e2e environment through instead of re-reading `.env`. `e2e:reset` refuses anything but
  `APP_ENV=e2e` plus an e2e database.
- **A busy port stops the run (v1.49.0).** A server left over from an earlier run (app on `E2E_PORT`,
  realtime on `E2E_PORT + 101`) keeps that run's environment and code; reusing it silently failed every
  journey whose env var or realtime feature came later. Reuse only with `E2E_REUSE_SERVER=1`.
- **`APP_ENV=e2e` ignores `public/hot`.** `composer run dev` writes it in the same checkout, and the e2e
  server then served Vite dev URLs: no `/build` assets for the offline shell, loads from another host.
- **One session per worker** (the worker fixtures in `fixtures.ts`). Laravel's flash data
  (validation errors, toasts) belongs to a session, and workers sharing one session consumed each
  other's flash.
- **A new `request.newContext()` inside the runner inherits the project's `storageState`.** Pass
  an empty one explicitly, or a "fresh" login is really the owner's existing session (`/login` then
  just redirects).
- **Cache `/build/assets` in memory** (`assets.ts`). `php artisan serve` closes every connection,
  an app page loads about 200 chunks, and parallel runs ran out of loopback ports
  (`ERR_ADDRESS_INVALID`, blank pages).
- **Mail.** e2e mail goes to `storage/e2e/mail-<port>.log` (the `mail` log channel), and
  `mail.ts` follows invite and verification links. Laravel's log transport has already decoded
  quoted-printable bodies, so don't decode again (it corrupts `=17…` in links).
- **Nightly Firefox / WebKit traps (fix/nightly-e2e-browsers, v1.51).**
  - `page.route` + a service worker: Chromium still sees the requests of a controlled page, WebKit
    doesn't — a spec that answers app requests with `route()` passes in the per-push Chromium run and
    hangs or fails only nightly. Every such spec needs `test.use({ serviceWorkers: 'block' })`.
  - WebKit without GPU compositing (Playwright, WebKitGTK) repaints large `filter: blur()` layers and
    every `backdrop-filter` element on each frame. The homepage (an animated 120 px blurred background
    + ~15 backdrop-blurred cards) dropped to 0–3 frames per second, so every click waited for
    "element is stable" until the test timed out. The homepage uses radial gradients and no card
    backdrop blur now; keep `backdrop-filter` to bars that overlay scrolling content.
  - Debounced Inertia visits (search fields) that fire after the test moved on interrupt the next
    `page.goto` in WebKit: wait for the URL the visit produces first.
  - Two Escapes back to back (close a Radix Select, then its dialog): wait for the listbox to be gone
    in between — while it is closing it is still the top dismissable layer and eats the second Escape.
- **Every button.** The crawler (`crawler.ts`, project `crawl`) clicks every control on every
  page it can reach, plus their menus and dialogs, and fills and submits form dialogs. Destructive
  requests are answered with a reload (`409` + `X-Inertia-Location`). `networkidle` returns at
  once on a loaded page, so the crawler counts in-flight requests itself.

App bugs it found (all fixed, each with a test). Patterns to keep:

- **Plain `throttle:N,M` shares one counter per IP or user across every route.** Always add a
  prefix: `throttle:10,1,<route name>`. `RouteThrottleTest` fails on an unprefixed one.
- **Laravel writes the whole session at the end of every request; the last write wins.** A
  background fetch that started before a form submit wiped the submit's validation errors.
  Read-only fetches fired on page load or polled get `ReadOnlySession`:
  `page-sticky-notes.index`, `notifications.index`, and `notifications.unread-count` (every 30 s).
  Every new background GET needs it too.
- **Inertia sends `X-Requested-With` too.** "JSON for XHR" endpoints must exclude
  `X-Inertia`, or Inertia forms get JSON (`storeLabel`, `storeItemType`).
- **Key counters:** `Project::bumpCounter()` increments under a row lock. Reading the loaded
  model and incrementing later handed parallel requests the same key. Ticket keys are unique per
  helpdesk, not per instance (project keys repeat across workspaces).
- **The Lexical mention picker only runs with `projectId`.** The issue comment editor missed it,
  so comments couldn't @mention anyone.

### dev.brainitive.app: staging on the production server, isolated
`pre-release` deploys to `/var/www/brainitive-dev` on the same server as production (BRAI-95).
- **Isolation:**
  - **PHP:** its own pool `brainitive-dev` (user `brainitive-dev`, socket
    `php8.4-fpm-brainitive-dev.sock`, `open_basedir` = the dev folder), never the shared
    `www-data` pool.
  - **Files:** `.env` is 640 `ubuntu:brainitive-dev`; `storage` and `bootstrap/cache` are closed
    to others (ACLs for ubuntu + brainitive-dev), except `storage/app/public`.
  - **Database:** Postgres role and DB `brainitive_dev`, with no privileges on production tables.
- **Settings:** `APP_ENV=staging`, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, no scheduler, no
  queue worker.
- **Access:** behind basic auth (`/etc/nginx/brainitive-dev.htpasswd`; the credentials are in
  `~/.brainitive-dev-basic-auth` on the maintainer's Mac) and noindex.
- **Deploy guard:** the deploy refuses to run unless the folder, `APP_ENV=staging` and
  `DB_DATABASE=brainitive_dev` all match. Keep that guard on anything destructive.
- **E2E on dev:** after every deploy, all journeys run against dev.brainitive.app. Before that,
  `e2e:prune` deletes all `@example.test` users and their data (database cascades), and
  `E2eSeeder` reseeds them. Never invite a test user into a real workspace: prune refuses then,
  to protect shared work.
- **Journeys on dev differ from local:** `APP_ENV=staging`, so no `X-E2E-*` opt-ins (skip with
  `test.skip(REMOTE, …)`); live editing is on (realtime server), so page drafts save via
  `…/collab/draft`; the host is `dev.brainitive.app`, not localhost; and global data (e.g. item
  types with `project_id` null) is shared with whoever uses dev — don't assume it's empty.
- **Production `.env`** was world-readable (664; every site's PHP runs as `www-data`). It has
  been 640 since 2026-10-23 (`www-data` reads it through `webdev`). An own FPM pool for production
  would isolate it fully.

### Git worktrees with a symlinked `vendor/` run the MAIN checkout's code (2026-10-24)
PHP resolves `__DIR__` through symlinks, so a worktree whose `vendor` links to the main checkout
autoloads `App\`, `Database\` and `Tests\` classes **from the main checkout**, and PHPUnit even
boots the main checkout's app (`Application::inferBasePath()` = dirname of vendor's real path):
its routes, migrations and code. New classes are "not found", changed ones silently run the old
version — tests can pass without testing your change. **Give every worktree a real copy:**
`cp -R <main>/vendor vendor` (then `composer dump-autoload -o` there); `node_modules` may stay a
symlink. Check with `(new ReflectionClass(SomeController::class))->getFileName()`: it must point
into the worktree. (BRAI-70 worked around it with an `auto_prepend_file` that sets
`APP_BASE_PATH`; the copy is simpler.)

**Per-worktree test DB: create it owned by the app's DB user.** `createdb -h /tmp
brainitive_test_<name>` makes *your OS user* the owner; on Postgres 15+ the app's `DB_USERNAME`
then can't create tables in `public` and every PHPUnit test fails with "permission denied for
schema public". Use `createdb -h /tmp -O <DB_USERNAME> brainitive_test_<name>` (or `ALTER DATABASE
… OWNER TO …` + `ALTER SCHEMA public OWNER TO …` on an existing one).

### Outgoing webhooks: sync queue, signature, private targets (v1.39.0, BRAI-104)
- **Sync queue (dev.brainitive.app, e2e, small self-hosted installs):** `WebhookDispatcher` sends a
  delivery caused by a web request **after the response** (`dispatch()->afterResponse()`), so a slow or
  dead endpoint never slows down or breaks the request. Only one attempt there (a sync job can't be
  released for a retry); Redeliver sends it again. At most 25 per request and 15 s in total, with a
  5 s timeout per attempt (a bulk action, a template or a slow receiver — also behind the public
  ticket / lead endpoints — would otherwise hold the PHP worker for minutes); the rest are logged as
  failed "Not sent" and don't count towards auto-disable. Manual
  sends (Send test, Redeliver) and console runs go inline (`dispatch_sync`). With a real queue:
  queued, 4 tries, backoff 30 s / 2 min / 10 min.
- **Never break the caller:** `DomainEvents` reports (doesn't throw) failures, except in unit tests
  (`runningUnitTests()`) so payload bugs surface. Deliveries are created in `DB::afterCommit` — a
  rolled-back change sends nothing.
- **Signature:** `X-Brainitive-Signature: sha256=` + hex HMAC-SHA256 of `"{X-Brainitive-Timestamp}.{raw body}"`
  with the webhook secret (timestamped against replays; the BRAI-93 lead-form webhook signs the body
  only). `X-Brainitive-Delivery` = the delivery uuid; the envelope `id` stays the same on a redelivery.
- **Private targets** (localhost, 10/8, 169.254…): refused by `OutboundUrl` on save and before every
  attempt. `WEBHOOKS_ALLOW_PRIVATE_TARGETS` exists for the e2e receiver only and is ignored unless
  `APP_ENV=e2e` (`WebhookUrl::allowPrivate()`); https is required in production and staging.
- **Secret:** encrypted + `$hidden`; never an Inertia prop. Returned by store / rotate / reveal as JSON
  with `Cache-Control: no-store`.
- **Payloads** carry ids, keys, titles, URLs, status names and people as `{id, name}` — no member
  emails, no rates (amounts only on `billing_report.*`). Ticket payloads include the contact's name and
  email and lead payloads the lead's fields (agents / admins see them in the app). Builders never load
  relations on the caller's model (it may be serialized into the response afterwards).
- **e2e:** the receiver is a Node server on 127.0.0.1 inside the spec's worker; the spec is skipped
  against dev.brainitive.app. It deletes its webhook at the end — other journeys create issues in the
  same workspace in parallel. The crawler (`e2e:crawl`) fills URL fields with `https://example.com/`,
  so a crawl run can create a webhook that posts to example.com.

### Inbound email webhooks: provider answers, replay cache, hidden address (v1.40.0, BRAI-124)
- **Status codes are for the provider's retry logic.** Postmark stops retrying on 403, Mailgun on 406;
  everything else (401, 5xx) is retried for hours. So permanent refusals (unknown recipient, no sender,
  stale / replayed Mailgun signature, too large) answer 403 / 406, a wrong token or signature 401 (a
  misconfigured secret loses nothing once fixed), and a pipeline failure on a sync queue 500.
- **Mailgun replay:** HMAC-SHA256 of `timestamp.token` with the signing key, timestamp within
  `INBOUND_MAIL_REPLAY_WINDOW` (900 s), and each token once (`Cache::add` for 2× the window). The
  token is released again when processing fails, so the provider's retry gets through. Duplicates of
  a *message* are `InboundMail::receive()`'s job (dedupe on Message-ID; a message without one gets a
  stable `postmark-<id>@inbound.invalid` / `noid-<sha256>` id).
- **Recipient = envelope first** (`OriginalRecipient` / `recipient`): a Gmail auto-forward keeps the
  customer's `To: support@their-company`, only the envelope carries our address. `+tag` is ignored
  for the lookup and kept in `InboundMessage::$to` (routing tokens).
- **The address is a capability.** Anyone who knows it can open tickets, and `Helpdesk` is passed whole
  as an Inertia prop on several pages, so `forwarding_local_part` is `$hidden` and only the Email tab's
  JSON endpoint (helpdesk `update`) reveals it. Regenerate = a new random part; the old one stops at once.
- **Attachments go to `storage/app/inbound-mail/<uuid>/`, not `sys_get_temp_dir()`:** the queued job may
  run in another process. Random file names; the client's name is only metadata (`InboundPayloads::filename`).
- **e2e** turns forwarding on in `e2e/env.ts` (`INBOUND_MAIL_*`, Postmark). dev.brainitive.app has no
  inbound domain, so `helpdesk-forwarding.spec.ts` skips there.

### Inbound email pipeline, threading and loops (v1.40.0, BRAI-79)
- **Libraries:** ext-imap is gone from PHP 8.4, so IMAP is `webklex/php-imap` (MIT), used only for its
  socket protocol (`ImapProtocol`: LOGIN, SELECT, UID SEARCH UNSEEN, RFC822.SIZE, `BODY.PEEK[]`, STORE,
  MOVE with COPY+EXPUNGE fallback). Parsing is `zbateson/mail-mime-parser` (BSD-2): webklex's own
  parser leaves RFC 2047 words (subjects, names, file names) undecoded without ext-imap. webklex's
  `fetch()` matches single items by the requested name, so `BODY.PEEK[]` is fetched together with `UID`
  (multi-item path) and read back as `BODY[]`.
- **Dedupe in the same transaction.** `receive()` inserts the `helpdesk_inbound_emails` row (unique
  helpdesk + sha256 of the Message-ID) inside the transaction that creates the ticket / reply: a crash
  rolls both back, a concurrent delivery hits the unique index → DUPLICATE. Ignored / rejected mail is
  recorded too (audit + dedupe). A row with status `failed` (unexpected error) is retried on the next
  delivery. Notifications and DomainEvents run after the commit and never undo it.
- **Poller crash safety:** `BODY.PEEK[]` doesn't set `\Seen`; `markProcessed()` runs after
  `receive()`. A crash in between leaves the mail unread and the next run gets DUPLICATE and only marks
  it. Mail without Message-ID is keyed `imap.<mailbox>.<uidvalidity>.<uid>@inbound`. Only UNSEEN mail
  is imported: a mailbox someone reads in a client loses mail (documented: support-only mailbox).
- **Threading:** In-Reply-To / References matched against `ticket_email_messages` (in + out, this
  helpdesk, not trashed), then the subject tag `[KEY #token]` (token = first 10 hex of
  HMAC(`ticket-mail|uuid`, APP_KEY); rotating APP_KEY breaks only the subject fallback). The subject
  text alone never threads. No `+t<token>` sub-address: plus addressing isn't supported everywhere and
  a bounced reply would be lost.
- **Who may reply:** the ticket's contact or an address that was on Cc of the first message
  (`tickets.metadata.email.participants`); anyone else → REJECTED `not_participant` (visible in the
  mailbox log), and `Authentication-Results: dmarc=fail` → REJECTED `dmarc_fail`. Knowing a ticket key
  or Message-ID is not enough. A forwarded thread answered by a colleague is rejected in v1.
- **Loops:** ignored: `Auto-Submitted` ≠ no, `Precedence: bulk|junk|list|auto_reply`, `X-Autoreply`,
  `X-Autorespond`, `List-Id` / `List-Post`, mailer-daemon / postmaster / `Return-Path: <>` /
  `X-Failed-Recipients` / `multipart/report`, our `X-Brainitive-Loop` header, mail from the mailbox or
  app address, and Message-IDs we sent. Plus at most 10 new tickets per sender, helpdesk and hour.
  Our acknowledgment carries `Auto-Submitted: auto-replied`; agent replies don't (they are personal).
  Exception: Gmail's forwarding confirmation (`forwarding-noreply@google.com`, BRAI-124 setup) is never
  filtered and never acknowledged; no-reply senders get no acknowledgment.
- **Outgoing:** a helpdesk with an enabled mailbox emails agent public replies itself (Message-ID fixed
  before the job, stored on the reply; In-Reply-To / References from the thread; Cc participants) and
  skips `TicketReplyNotification` for the contact — never both. Email tickets get the threaded
  acknowledgment instead of `TicketCreatedNotification`. Internal notes never send.
  `TicketResolvedNotification` is unchanged (link mail from the app address). App-mailer mode sends
  *from the app address* with Reply-To the mailbox (sending as the customer's domain from our servers
  fails SPF / DMARC); SMTP mode sends from the mailbox address. Without a mailbox (forwarding-only
  helpdesks) the old notifications go out; `TicketMailer::replyAddress()` is where that could change.
- **Sockets to user hosts:** `MailHost` = `OutboundUrl::publicAddress()` (all resolved IPs public) +
  mail-port allowlist + TLS required; the socket connects to the checked IP and TLS verifies the host
  name (`peer_name`). Private hosts / no TLS only in e2e, or `APP_ENV=local` +
  `HELPDESK_MAIL_ALLOW_PRIVATE_HOSTS`. Login errors shown to admins have the password scrubbed.
- **e2e:** `HELPDESK_MAIL_FAKE` (e2e only) binds `FakeMailboxConnector` and skips DNS; the password
  `wrong-password` fails the login. `helpdesks.mailbox.e2e-receive` (registered only with
  `APP_ENV=e2e`) feeds a fixture, optionally with `reply_to_ticket` (In-Reply-To = the ticket's last
  outgoing Message-ID). A local GreenMail container (`greenmail/standalone`, IMAP on 143, SMTP on
  2525, `APP_ENV=local` + the private-hosts flag) is handy for trying the real client by hand.

### Recurring issues: dates, catch-up and the actor (v1.40.0, BRAI-123)
- **Dates are calendar maths, the zone only picks "today".** `RecurrenceSchedule` works on `Y-m-d`
  dates (midnight UTC), so DST never moves an occurrence. An occurrence is due from **local midnight**
  in the template's `timezone` (the creator's `localTimezone()` when it was saved) — Berlin's Monday
  starts at 22:00 UTC in summer and 23:00 UTC in winter. The command runs every 15 minutes, so issues
  appear shortly after local midnight. The scheduler query looks up to UTC today + 1 day (UTC+14).
- **Every date comes from the rule, not from the previous date** (unlike list tasks'
  `TaskListItem::nextDueDate()`, which chains `addMonthNoOverflow` and drifts Jan 31 → Feb 28 → Mar 28).
  Monthly day 29–31 clamps to the month's last day, so 31 = "the last day"; yearly Feb 29 → Feb 28 in
  common years and Feb 29 again in leap years. Monthly "the nth / last X" supports X = 0 (any weekday
  Mon–Fri: first / last business day). Weekly intervals count weeks (Monday-based) from the start date's
  week.
- **Idempotent + no flood.** The runner locks the template row and only looks at dates after
  `last_occurrence_date`; `recurring_issue_occurrences` is unique on (template, date) as a backstop.
  After downtime only the **latest** missed date is created (`latestBetween`), the others are skipped.
  `active_from` (the local day the template was created, its schedule changed or it was resumed) is the
  floor: a start date in the past, an edited schedule or a pause never backfill old dates.
- **Count** (`max_occurrences`) counts issues actually created (skipped dates don't count); `end_date` is
  inclusive. When either is reached `next_occurrence_date` becomes null ("Ended").
- **Actor = the template's creator.** The console has no user, and `Assignments::item()` stays silent
  without one, so the runner signs the creator in for the create (`Auth::setUser`, then `forgetUser` /
  the previous user back). The assignee gets the normal `item_assigned` from `ItemObserver` (silent when
  the creator assigned themself), history / events / automations see the creator. If the creator can no
  longer create issues on the board (or the board is gone / has no columns) the template **pauses** with
  `last_error`; whoever resumes it becomes its creator. An assignee who left the project → unassigned
  issue; a type / priority / label no longer in the project → the default / dropped. Description
  mentions are not re-notified on every occurrence.
- **e2e trigger:** `recurring-issues.e2e-run` is only registered when `APP_ENV=e2e` (and the action
  aborts 404 otherwise); dev and production have no such route. The spec skips the "created on the
  board" part with `REMOTE`. A POST to an unregistered URL answers 405 (the GET `Route::fallback`
  matches), not 404.
- **New subfolders under `resources/js/components/`:** even an explicit lowercase `git add
  resources/js/components/recurring/X.tsx` was recorded as `Components/recurring/X.tsx` (the folder is
  new to git and macOS reports the on-disk `Components`). Fix the index entry with `git rm --cached
  <Components path>` + `git update-index --add --cacheinfo 100644,$(git hash-object -w <file>),<lowercase
  path>`, then check `git ls-files -s | grep -i <name>`.

### Workflow automation: when rules run, as whom, and why they never loop (v1.40.0, BRAI-63)
- **Only events with a subject reach the engine.** `DomainEvents::emit(..., subject: $item|$ticket)`. A new
  path that creates tickets (e.g. `InboundMail::receive()`) must pass `subject: $ticket` on its `ticket.created`
  emit, or rules never see those tickets. Without an enabled rule for the project + trigger it costs one
  indexed `exists` query (`AutomationEngineTest::test_without_an_enabled_rule_the_hook_costs_one_query`).
- **When:** after commit (a rolled-back change starts nothing), and inside an HTTP request only after the
  controller returned (global `DeferAutomations` middleware) — the board's create form syncs labels *after*
  the insert, so an inline run would miss them. Console / queue / plain tests start the run right after the
  commit, which can be inside the observer of the creating save. On the sync queue (dev, e2e) the run
  executes before the response, so the redirect already shows the result.
- **No loops:** while a run executes `AutomationRunner::running()` is true and `seen()` ignores every event,
  so automation changes never start rules (webhooks still fire for them). Recurring issues and other
  scheduled creators are *not* automation-made: their issues start rules like any user's.
- **Idempotency:** unique (rule, version, event id). Event ids are deterministic where the event happens
  once (`item.created:<id>`, `ticket.created:<id>`, `item.commented:<comment id>`, `item.due:<id>:<date>`)
  and fresh uuids for repeatable events (moves, assignments). Conditions are pre-checked before a run is
  created (a non-matching event leaves no row) and checked again when it starts.
- **As whom:** the rule's `actor_id` (whoever saved it last). The runner `Auth::setUser($actor)` for the run
  and restores the previous user, so history and "X assigned you" name the actor. Assigning yourself stays
  silent, as everywhere — **except from a rule** (v1.41.2 fix): a rule acting as you that assigns you still
  notifies you, worded "Automation “<rule>” assigned you" (`AutomationRunner::ruleName()` is non-null only
  while a run's actions execute → `Assignments::item` / the ticket assign action pass it as `$automation` to
  `ItemAssignedNotification` / `TicketAssignedNotification`). Missing / suspended / no-longer-member actor → run `skipped`; a policy denial per
  action → that action `error`. A switched-off rule or a newer version skips queued runs.
- **Retries:** each action runs in its own transaction together with saving its result; a retried run
  skips actions already `ok` / `skipped`. A cache lock (180 s) keeps two workers off one run (the job
  releases itself when busy); `RunAutomation::failed()` marks the run `error`.
- **Due date passed** uses the actor's time zone, only due dates of the last 2 days (no flood when a rule
  is switched on), at most 200 new events per rule and run.
- **e2e:** rules on the shared seeded project affect every parallel spec that creates issues there; scope a
  rule with a unique "Title contains" word and delete it at the end (`automations.spec.ts`).
- **There is no global flash toast.** Pages show `flash.success` themselves (the automation pages use
  `components/automations/useFlashToast.ts`).
- **Conditions are `{field, operator, value}` + rule `condition_match` all | any (v1.42.0, BRAI-144).**
  `AutomationCatalog` (`CONDITION_FIELDS`, `OPERATORS`, `CUSTOM_FIELD_OPERATORS`) is the single source of
  truth for which operators a field has; the builder only renders `forFrontend()`. Legacy `{type, value}`
  conditions are normalised on read (`AutomationDefinition::normalizeCondition`) even after the data
  migration `2026_10_31_180100_convert_automation_conditions` — keep it (its `down()` is a no-op).
- **"Not" operators (`is_not`, `not_in`, `has_none`, `not_contains`, …) are true for an empty value** —
  "label is not Bug" matches an issue without labels. Add `is_not_empty` when that's not wanted.
- **Custom-field conditions (`custom:<item_field id>`) fail closed** when the field is archived / deleted
  or its type no longer fits the operator (described "(field removed)"). Custom fields have no
  multi-select type, so no multi-select family exists yet.
- **Dates in conditions** ("within the next n days", before / after, overdue) use the rule actor's time
  zone (`User::localTimezone()`, like `DueDateTrigger`); the dry run uses the current user's. Overdue =
  open (no `completed_at`) and due day over or due time today passed. "Reporter" = `reporter_id`, else
  `created_by`. Runs store the checked conditions (`automation_runs.conditions`); older runs show none.

### Quick capture: conversion is idempotent by row lock, not by request id (BRAI-70)
`CaptureConversion::convert` locks the capture (`lockForUpdate`) inside one transaction; a capture
that is already processed returns its target (`replayed`, HTTP 200) whatever the second request
asked for, so a double click or a retry never creates a second item. A failure anywhere (policy,
validation, `ProjectIssues` without columns, the final update) rolls the target back and leaves
the capture in the inbox. Inbox ownership grants nothing: the destination's own policy is checked
through `ContentCapture::authorize`. The UI calls the feature **Captures** because the sidebar's
"Inbox" is notifications. The **C** shortcut goes through `isCaptureShortcut()` (`lib/captures.ts`):
no modifiers, not in inputs / contenteditable / textboxes / Excalidraw / open dialogs or menus.

### Meeting notes → issues: the model proposes, the server verifies, a person creates (BRAI-62)
- **Extraction never writes.** Only `meeting-notes.store` creates anything, after the user's review,
  and it re-authorizes board (`createItems`), source doc (`view`) and assignees (`ProjectMember`) on
  every call — also on a retry with a known idempotency key, so a key never outlives a permission.
- **Idempotency reuses `mcp_requests`** through `IdempotentRequest::run` (tool `meeting-notes.create`,
  key = a UUID the dialog makes per review). Same key + same payload replays (200, `replayed`); same
  key + different payload is a 409. No migration was needed; rows are pruned after 7 days.
- **Notes are data.** They go to the provider between a random per-request boundary
  (`<notes-{hex}>`), and the system prompt says to ignore instructions inside them. The real guard is
  `ProposalReview`: a proposal whose excerpt isn't found in the notes (case, whitespace, Markdown
  emphasis and typographic quotes ignored) is dropped and counted (`dropped`, shown in the UI). A
  quote must be at least 3 words / 12 characters or a whole line of the notes ("Fix CI"), so a
  common word can't pass as evidence. A suggested owner must also be named in the notes; otherwise
  the proposal has no assignee.
- **Dates:** a deadline is used only if its phrase is in the notes. With a meeting date + timezone
  the model may resolve "by Friday" (accepted from meeting − 31 days to + 2 years); without them a
  date is kept only when the phrase holds the year and the day (a full calendar date). Otherwise the
  text is shown with a hint and the date stays empty. The dialog's meeting date **defaults to today**
  in the user's zone (`options.today`, v1.39.0): with it empty, every "by Friday" stayed without a
  due date (BRAI-62 feedback). Clearing it keeps the strict full-date rule.
- **Assignees** match only people who can open the project (project members + workspace admins —
  the set `ProjectMember` accepts): one match is suggested, several are `ambiguous` (Create stays
  disabled until the user picks someone or "Unassigned"), none stays unassigned. No emails are sent
  to the browser.
- **Docs:** editors (who see the draft in the editor) extract from `draft_content`, everyone else from
  the live `content`, like `PageController::show`. Whiteboards and folders are refused.
- **E2E fakes the AI in the browser.** There is no provider in e2e or on dev, and no stub route on
  the server: `meeting-notes.spec.ts` patches `ai_configured` on the options response and answers
  `…/extract` with `page.route`; Create is real. `page.route` doesn't see requests of a page that a
  service worker controls (`public/sw.js` has a fetch handler), so specs that intercept app requests
  need `test.use({ serviceWorkers: 'block' })`.

### Customisable sidebar: defaults stay invisible, writes are serialised (BRAI-106)
- **Null means default.** `users.sidebar_preferences` is null until someone changes something, and
  `SidebarPreferences::apply` stores null again when everything is back to default. Every entry and
  group is visible by default, so e2e tests and docs that click `link 'Billing' | 'Timesheet' |
  'Workload' | 'Inbox'` keep working. Hiding is opt-in, and Home + Inbox can't be hidden.
- **Lost updates.** Two saves of the same user (two tabs, or parallel e2e workers signed in as the
  owner) used to read-modify-write the JSON and drop each other's change. `apply` now re-reads the
  column under `lockForUpdate()` inside a transaction, and the frontend store queues its PATCHes.
- **Pins are filtered twice:** on save (`visiblePins`: right project, exists, page visible to the
  user) and on render (resolved against the permission-filtered sidebar payload). A pin to content
  the user lost access to stays stored but never shows.
- **e2e isolation:** per-user settings (`hidden_nav`) are global for that user. Journeys that change
  them run as the member and reset in `finally`; per-project settings and pins use a fresh project
  (`createBlankProject`), so other specs keep the seeded project's default sidebar.
- **Accessible names on the project page:** the header quick links are named "Project health /
  workload / releases" (not "Health"), otherwise `link 'Workload', exact` would match twice. Pinned
  and Recently updated rows use no h3, so `helpdesk.spec.ts`'s card locator (link with an h3) stays
  unique. Every sidebar row now has a `Pin <name>` button, so a non-exact
  `getByRole('button', { name: 'Share' })` also matches "Pin Shared doc…": use `exact: true` for
  generic button names (content.spec's Share button was the one case).
- **New group keys default to visible (BRAI-286).** `health`, `workload` and `releases` were added
  to `GROUPS` after people had saved preferences; `normalizeProject` (and `projectPreferences` in
  the frontend) fill a missing key with `true`, so old values keep working without a migration.
  Add any future group the same way: append the key, never rename one. In e2e, check the sidebar
  with the Customize sheet **closed**: the open modal sheet hides the sidebar from the
  accessibility tree, so `getByRole` there finds nothing and a `toHaveCount(0)` passes vacuously.
- **Store hydration is silent.** `useSidebarPreferences()` assigns the new server value during render
  (no listener notification) to avoid "update a component while rendering another"; while a write is
  in flight the optimistic state wins over the incoming prop.
- **Pins never hide groups; only "Show only pinned" does (BRAI-285).** The first version hid every
  project group as soon as one item was pinned, so switching "Show only pinned" off did nothing until
  all pins were removed. `ProjectContent`: the Pinned group shows with pins or `pinned_only`; `shows()`
  checks `pinned_only` + the group switch only.
- **Pin reorder (BRAI-284) saves the whole `pins` array** (no extra endpoint). `reorderPins` keeps
  stored pins the user can't see after the visible ones, but the server drops them on any pin save
  (`visiblePins`). The sidebar drag uses the page tree's native HTML5 pattern (`DraggableItem`, grip
  enables `draggable` on mousedown; the repo has no dnd library) and saves once on drop. In e2e,
  Playwright's `dragTo` does not start that drag: use `mouse.down` on the grip, `mouse.move(…, { steps })`,
  `mouse.up` (passes in Chromium and Firefox). Page rows start with the page's emoji icon, so match
  their text with a regex (`new RegExp(\`${name}$\`)`), not the exact name.

### Moving pages: drop zones, confirmation, positions (BRAI-431, GitHub #130)
- **Why the old drag couldn't move into a folder:** `DraggableSidebarGroup` reordered one type group
  (splice on `dragenter`) and saved it through `pages.reorder`, so the parent never changed; that endpoint
  also took any `parent_id` without a cycle check. Now every parent change goes through `PageMover`, and
  `pages.reorder` refuses a changed parent.
- **New pages all had position 0.** `Page::creating` appended only when `position === 0`, but an unset
  position is `null` in memory, so every page kept the column default 0 and the sidebar order of siblings
  was whatever Postgres returned. Fixed (null or 0 → last); the sidebar tree also sorts by `id` last, and
  `PageMover` renumbers a parent's children 0..n on every move.
- **Slug is unique per parent** (`unique(project_id, parent_id, slug)`): a move into a folder with the
  same slug used to be a 500. `PageMover` picks `slug-2`, `slug-3`… (pages route by uuid, so links stay).
- **Drop zones are per row header, not per subtree:** `PageTreeRow` wraps only the header line of a row, so
  `dragover` on a child never bubbles into its parent folder's zone. Docs / whiteboards / folders are listed
  apart in the sidebar, so before / after only works next to a row of the same kind; "inside" works on any
  folder (the item's own parent, itself and its descendants never). Root group headers mean "top level".
- **Confirmation only when the parent changes;** the tree isn't changed while the dialog is open, so Cancel
  has nothing to undo. Saves are optimistic and the override resets when fresh props arrive.
- **WebKit can end a drag without a `drop` event** on a valid target (Playwright WebKit, and the pins drag
  saves on `dragend` for the same reason): `endDrag` commits the last target unless `dropEffect` is
  `none` (cancelled). Playwright WebKit can also swallow the next Radix menu open after an emulated drag;
  the e2e reloads before opening a menu.
- **e2e drag needs a hit-testable target:** with the default 720 px viewport the project's folder rows sat
  under the sidebar footer, so `dragover` went to the footer. `page-move.spec.ts` uses a 1100 px tall
  viewport. Options in the Move dialog start with the folder's emoji: match names without `^`; a disabled
  option (`aria-disabled`) needs `click({ force: true })`.

### Sidebar row menu: permissions and staying put (GitHub #155, 2026-11-15)
- **`can_delete` is computed, not a policy call per page.** `markEditablePages` reads the user's project
  roles once and marks every node of the (already `visibleTo`) tree with `PagePolicy::delete`'s rule: admins,
  or the author while they may still edit. `SidebarPageMenuTest` compares it with `$user->can('delete', …)` for
  every role — change the policy and that test tells you to change the flag. The server still authorizes.
- **Rename through `pages.update`** used to set `name` only: a published page with an open draft kept the
  old title in `draft_name`, and publishing the draft brought it back. It now follows MCP `update_page`
  (draft title follows, published page records a "Renamed" version); "review required" pages keep the new
  title in the draft (the response's `name` is then the old one, which the menu reports).
- **Delete keeps you where you are:** `pages.destroy` answers JSON when asked (axios), so deleting another
  item doesn't jump to its parent. Deleting the open page or one of its ancestors uses the normal redirect.
- **Right-click replaces the browser's link menu** on the row (the row is mostly an `<a>`), hence "Open in
  new tab" and "Copy link" in ours. It's off on touch screens (`pointer: coarse`), like the board's issue menu.
- The ⋯ now shows for viewers too (Open / Copy link), so e2e must scope "More actions for …" to a row or use
  `exact: true` for the page header's "More actions".

### Bookmark header details (GitHub #152, 2026-11-15)
- **`canEdit` on `Bookmarks/Show` is `isEditableBy`** (owner or editor collaborator); `BookmarkPolicy::update` /
  `manageCollaborators` also allow workspace admins, who therefore see a private bookmark read-only although
  the server would accept their changes. Pre-existing, left as is (follow-up in `tasks/feat-bookmark-header-details.md`).
- **Phone width checks in e2e:** the app scrolls inside `AppLayout`'s `<main>`, so `documentElement.scrollWidth`
  alone never shows a horizontal overflow — compare `scrollWidth` / `clientWidth` of the `main` elements too
  (`bookmark-header.spec.ts`). A page's own `<header>` inside `<main>` is not a `banner` landmark: locate it with
  `page.locator('header')`.

### Saved board views store the URL params
A saved view is the board's own query string, not a second filter language: adding a board filter
means adding its param to `BoardViewConfig::PARAM_KEYS` + `normalize()` (allowlist) and, if it
references ids, to `sanitize()` — and to `boardFilterParams()` / `currentViewParams` in
Boards/Show. `assignee=me` stays literal so it resolves for each viewer. A shared view never grants
board access (every policy check starts with BoardPolicy::view).

- **No redirect to the default view.** `BoardController::show` applies it in place
  (`appliedViewParams`) and the page writes the params + `bv` into the URL before its URL-backed
  state reads them. A redirect would drop `#item-N`: Inertia only keeps the hash when the response
  URL equals the request URL. A bare `history.replaceState` isn't enough on a full page load either:
  Inertia's first-page init runs after the page renders and puts `page.url` back, so the page also
  calls `router.replace({ url })` (client-side visit, no request) once on mount.
- **While `bv>0` the URL is the whole truth:** a missing `hide` / `view` means "none" / kanban, and
  nothing is read from or written to the remembered (localStorage) columns and tab — opening a
  teammate's view must not change your own board.
- **POST / PATCH / DELETE keep component state in Inertia 2** (`router.get` doesn't). Actions that
  land on a different URL (save as new, duplicate, delete) pass `preserveState: false`, or the board
  keeps the old filters under the new URL.
- Compare views on normalized params: the server stores `quick` in its fixed order, so the client
  serializes it in the same order (`QUICK_FILTERS`), not click order.

### Board column widths are personal: localStorage, not saved views (v1.51.0)
- Timeline "Items" width and List column widths live in localStorage
  (`board-<id>-u<userId>-timeline-widths`, `board-<id>-u<userId>-list-col-widths`, only resized
  columns are stored), written on release / key / reset, never per pointer move. They apply in
  every saved view: saved views are URL params compared on normalized values, so pixel widths
  there would mark a view "modified" after every drag.
- Not the PlanChart pattern on purpose: a plan's `settings.gridWidth` is shared document state
  (everyone sees it, goes through `usePlanEditor`); board widths are one person's preference.
- List: `table-layout: fixed`. Title has `default: null` (auto, fills the spare space, 200px
  floor); once it's dragged it becomes fixed and an empty trailing filler column takes the spare
  space — otherwise a fixed table spreads the excess over every column and the handle no longer
  follows the pointer. Table `min-width` = sum of the columns → sideways scroll, never squeezing.
- Phones get no handles (`useIsMobile`); the Timeline column is then min(288, 60% of the window).
- **Trap:** `overflow-x-auto` makes `overflow-y` auto too. The board tab strip
  (`BoardHeader`) had tabs with `-mb-px`, i.e. 1px of vertical overflow → a tiny ▲▼ scrollbar
  next to the tabs. Keep `overflow-y-hidden` on horizontally scrolling strips.

### Bulk edit in the board list view goes through the model, once per issue (BRAI-108)
`PATCH|DELETE boards/{board}/items/bulk` (`BoardBulkItemController` → `Support/Boards/BulkItemEdit`)
changes up to 200 issues of **this** board (one query loads them; a missing, deleted or foreign
id fails `item_ids`, no per-id `exists` rule). Queries grow by a small constant per issue
(asserted in `BulkItemEditTest`): eager-load and resolve shared lookups once, never per issue.
- **One `save()` per issue**, all fields at once, so `ItemObserver` writes one history entry per
  issue (`moved` / `assigned` / `updated`) and any observer hook (notifications, webhooks) fires
  once per issue, never once per field. Labels are a pivot: one `labels_changed` entry per issue; a
  sprint move is a second save (`moveToSprint`), so it adds its own entry.
- **Authorization:** `ItemPolicy::update` depends only on the project, so one check covers all issues;
  `delete` is checked per issue (creators may delete their own) unless the user may delete any issue.
  One forbidden issue = 403 for the whole request, nothing changes. The page gets `canDeleteAnyItem` (policy probe with an unsaved
  item) so the bar disables Delete instead of hitting that 403 (Inertia would show an error modal).
- **Status** follows `Item::moveToColumn` (`completed_at` set on entering a done column, cleared on
  leaving) but an issue that is already done keeps its date. Moved cards go to the bottom of the
  column. Subtasks aren't completed with their parent (no prompt in bulk).
- **Sprint** uses `moveToSprint()` (subtree travels along); selected subtasks are skipped and
  counted in the flash ("follow their parent's sprint"). Kanban boards refuse `sprint_id`.
- **Notifications:** "assigned you" comes from `ItemObserver` → `Support/Notifications/Assignments`
  (after commit, never for yourself), like every other path; the bulk code sends none itself.
  `ItemStatusChangedNotification` goes to watchers (≠ actor) after the commit, the same rule as
  `BoardController::moveItem` (`BulkItemEdit::notifyStatusChange()`).
- `bulk` routes are registered **before** `items/{item}`; otherwise `bulk` would bind as an item id.

### Right-click menu on issues (GitHub #143, v1.51.0)
`ItemContextMenu` sends the bulk bar's requests (`useBulkItemEdit`), so permissions and history are
the bulk edit's above. Decisions and traps:
- **One menu per view**, not per row: the trigger is the `<tbody>` / board, and a capture-phase
  `contextmenu` handler finds `[data-context-item]` under the pointer. Anything else — headers,
  `a[href]`, text inputs, portaled popovers/dialogs (React events bubble through portals, so the
  DOM `closest()` decides) — calls `stopPropagation()` there, which keeps Radix' bubble handler
  from `preventDefault()`-ing: the browser's own menu shows.
- **Targets like a file manager:** a selected row → the whole selection; an unselected row → only
  that row, the selection is untouched. Targets are ids, resolved from props on every render (a
  label toggle keeps the menu open and shows the reloaded state).
- **Touch / coarse pointers: disabled.** Radix opens on a 700 ms long-press anywhere on the trigger
  (here: the whole board) and would fight the cards' native drag; phones keep their own menu.
- Kanban status moves go through the bulk endpoint: no "complete open subtasks?" prompt (as in bulk).
- The Backlog page (`BacklogRow`) has no menu: it lacks users / priorities / types / labels props.

### Done column retention: defaults, completed_at, client-side hiding (BRAI-346, 2026-10-30)
Jira's "hide completed issues older than…" for Kanban boards: `boards.settings.done_retention_days`.
- **Defaults are deliberate.** A board without the key reads as **Off** — every board from before the
  feature, so nobody's Done column empties on deploy. `Board::creating` gives new boards **14** (Jira's
  2 weeks) unless the caller brings a value: Jira / Trello imports pass 0 (an imported board shows its history),
  archive restores pass the exported value (old archives → 0), templates pass theirs (absent → 14).
  Scrum boards ignore it (`doneRetentionDays()` = 0): they show the running sprint.
- **`completed_at` is the clock, and `Item::saving` keeps it honest.** Entering a done column sets it (a
  date the caller set is kept, e.g. Jira's resolved date), leaving one clears it, done → done keeps it (a
  reorder inside Done used to reset it to now). Creating with a date is trusted; moves between open columns
  leave it alone — many tests (and older flows) use `completed_at` on To Do cards as a plain "done" marker,
  and Insights / Health count "`completed_at` set **or** in a done column". Flagging a column done stamps its
  undated cards with now; unflagging clears its cards. The backfill migration dated done cards without one
  from `updated_at`. Test fixtures that need "done column, no date" must clear it after creating.
- **Hidden on the client, like every board filter.** The server still sends all cards (list / timeline /
  calendar views, `#item-N` deep links and the issue dialog need them); Kanban + swimlanes drop done cards
  older than the cutoff (`lib/doneRetention.ts`; no date = never hidden). Column counts and WIP limits count
  what the board shows; the footer names the rest. Filters apply first. "Show" is per board and tab
  (sessionStorage), not a saved-view param. Payload size for huge Done columns is unchanged — server-side
  trimming would need the list view to load separately.
- **Live:** no new events. Cards refetched through `boards.cards` carry `completed_at`; a settings save
  publishes `board.updated` (model event), so open boards pick up the new window.
- **Jira CSV gotcha found on the way:** an ISO date (`2026-10-20 09:00`) in a Jira CSV fails the whole
  import — `JiraExport::date()` calls `createFromFormat` per format and the first mismatch throws
  (`InvalidFormatException`) before `'Y-m-d H:i'` is tried. Jira's own format (`20/Oct/26 9:05 AM`) works.
  Not fixed here.

### My Week: notes and Someday live in `my_day_entries`, and only the web sees them (v1.53.0)
- A plan line is a `my_day_entries` row: linked work (`board` / `list` + `work_id`) or a free-form
  `note` (`work_id` null). `plan_date` null = "Someday". No second table, so ordering and moving
  between days is one `arrange()` for every kind.
- **Everything outside the web ignores notes and Someday on purpose:** `MyDayPlan::forDate()`,
  `carryOverCandidates()` and `resolve()` (without `withNotes`) only return entries with work, and all
  date queries (`plan_date = …`, `between`) skip NULL dates. So the App API / mobile (`me/my-day`,
  Today, `ChangeFeed`, `SyncRecords`), offline sync, the calendar feed and MCP payloads are unchanged.
  Adding notes there later means new API fields + offline mutation types, not loosening those queries.
- `MyDayEntry::TYPES` stays `['board','list']` (validators of the App API / offline appliers use it);
  `MyDayEntry::NOTE` is separate.
- Web "Bring over" **moves** unfinished notes of the last 30 days to today (tasks are still copied), so
  the same note isn't offered again tomorrow. The apps' carry-over (`carryOver()` without `withNotes`)
  leaves notes alone.
- The unique index `(user, work_type, work_id, plan_date)` does not stop duplicate Someday rows (NULLs are
  distinct), so the partial unique index `my_day_entries_someday_unique` (`… where plan_date is null and
  work_id is not null`) does; `firstOrCreate` (→ `createOrFirst`) then returns the existing row on a race.
  **Drop that index before any later `->change()` on this table:** on SQLite Laravel rebuilds indexes from
  what it reads back and loses the `WHERE`, turning it into a full unique key.
- Moves (`arrange()`) and carry-over lock the user row first (`lockPlan()`), so two moves of the same task
  onto one day can't both miss each other. Each list holds at most `LIST_LIMIT` (200) lines — the most one
  reorder call sends; store, move and carry-over all respect it.

### Board workflow rules: one guard, a model backstop, strict on purpose (v1.52.0, 2026-11-06)
Rules per target column (who / allowed from / conditions), enforced by `Support\Boards\WorkflowGuard`.
- **Two layers.** Explicit `ensure()` where a whole action must be refused up front with a clear message (drag & drop + the
  "complete subtasks" cascade, bulk edit, move to another board, automations, recurring issues); and a **backstop in
  `Item::saving`** for every create and every `column_id` change, as `Auth::user()`. A new write path is covered without
  touching it — but a write that runs while *someone unrelated* is signed in (a guest booking a slot while logged in) must run
  in `WorkflowGuard::bypass()`. Query-builder column writes skip the backstop: check them explicitly (`moveItemToBoard`'s subtree).
- **Who edits rules: project admins + workspace admins (`ProjectPolicy::update`), not board editors** — the editors a rule
  restricts must not be able to lift it (review finding). Editors see the rules read-only. Deleting a column that has a rule
  or is in another rule's "allowed from" is a rule change too: `WorkflowRules::columnDeletionBlocker()` (web + MCP
  `delete_board_column`). Every create / update / delete is an `ActivityLog` entry on the **Board** (`workflow_rule_*`,
  sentence before / after, column in metadata), listed under "Rule changes" on the settings tab.
- **Without a signed-in user only the who-part is skipped** (GitHub merge transitions, webhooks, console): "allowed from"
  and conditions still apply. `MergeTransitions::move` checks `violation($item, $column, null)` and records result `blocked`
  + `message` on the PR link (`meta.merge_transition`), shown in the issue's Development panel.
- **An emptied who-rule is locked: NOBODY may move cards in** (user decision 2026-11-07, like a Jira transition condition
  nobody meets — no admin fallback, no bypass). `restrict_who` is stored when people / roles were chosen; when the listed
  people are deleted or leave the project and no role is listed, `WorkflowGuard::who()` reports `locked` and
  `actorAllowed()` is false for everyone. Message (422, drag hint, header tooltip): "Nobody can move cards to Done right now
  (the rule lists nobody)."; summary "Nobody can move cards here right now (the rule lists nobody)."; settings warns "Nobody
  can move cards to Done: the people this rule allowed are gone. Edit the rule." Project and workspace admins (also
  workspace admins outside the project) can still edit the rule — that's how it gets fixed; clearing the who-list on purpose
  (`restrict_who: false`) opens it to anyone who can edit cards. Without a signed-in user (GitHub merges) the who-part,
  locked or not, isn't checked. People who left are dropped from summaries / messages and offered as `former_user_ids` in
  the editor. Rules that restrict nothing after a column delete are pruned (`pruneEmpty()`).
- **Recurring templates run as whoever saved them last.** `RecurringIssueController::update` sets `created_by` to the editor
  (like resume), and store / update check the rule for that person on a probe issue (422 on `column_id`), so nobody routes
  issues through someone else's rights.
- **Subtask checks are batched:** callers that check many issues (bulk, cascade, move to board) precompute
  `WorkflowGuard::openSubtasks($ids)` (one query per level) when `needsSubtasks()`; moving a subtree into a done column counts
  the subtree as completing.
- **Not checked:** `ImportScope::active()`
  (Jira / Trello / Notion / archive imports reproduce existing data), `bypass()` (booking cards for the host). Template
  instantiation creates a new project, which has no rules yet. Rules don't travel with templates / exports (follow-up).
- **Creating = entering from nowhere.** Who-rule and conditions apply; a column with an allowed-from list can't be created
  into (duplicate and "move to another board" count as creating). Strict on purpose: otherwise "create directly in Done" is
  the loophole. A reorder inside the column isn't entering it.
- **No bypass for anyone** (workspace owner / admins included) — the requester wanted it strict; admins can list themselves (and must, to move cards into a locked column).
- **One refused issue = nothing changes.** Cascade and bulk check every issue first and run in a transaction; issues completed
  by the same action count as done for "all subtasks done" (`$completingIds`). An `ensure()`d model instance is remembered
  (`WeakMap`) so the backstop doesn't check it twice — and doesn't re-evaluate "subtasks done" before the subtasks moved.
- **Errors are `WorkflowRuleViolation`** (a `ValidationWithExtras`): web → `errors.column_id` (the board / dialog toast it),
  JSON 422, App API adds `workflow_rule {reason…}`, MCP `guard()` returns the text. Wrappers that rebuild a
  `ValidationException` (App API `IssueController::fieldErrors`) must rethrow it untouched. Automations log
  "Blocked by the board's workflow rules: …" as the action's error; recurring templates pause with it.
- **Caching:** the guard is a scoped singleton (rules per board, roles per user+project) and is forgotten on every
  `RouteMatched` — tests run many requests in one container, and a cached rule set from one request made another request's
  query count differ (`ItemFieldsTest` query-count test). `WorkflowRules::save()` calls `forget()`.
- **Cleanup by foreign keys:** members and allowed-from columns are pivots (cascade on user / column delete); no
  `whereJsonContains`. An allowed-from list emptied by deletes means "from anywhere" again (the delete flash says rules changed).
  Someone removed from the project stays listed (shown "no longer in the project") but can't move cards anyway (ItemPolicy).
- **Client hints** (`lib/workflowRules.ts`, `columns[].workflow` with `actor_allowed`) mirror the server's messages; the board
  refuses a blocked drop itself (toast), but drops still fire (`dropEffect` stays `move`, or no drop event and no message).

### Explicit route binders run before implicit ones
In `Route::bind('page' | 'bookmark', …)` the `{workspace}` / `{project}` parameters are still raw
slugs — an `instanceof Project` check there is always false. `AppServiceProvider::routeProject()` /
`routeWorkspace()` resolve them from the slugs so a page / bookmark only binds inside the URL's own
project / workspace (before 2026-10-23 any page uuid bound under any project URL → cross-tenant reads).

### Workspace editors need project access to write
Policies give workspace *editors* edit rights only in projects they can open
(`hasProjectAccess`) — workspace *admins* everywhere. A workspace editor outside a project must
not create items, tasks, plans, releases or tickets there (CLI and extension included).
User ids from requests (assignees, watchers) use `App\Rules\ProjectMember`, never just
`exists:users,id` (that lets anyone look up any account). Notification links are built server-side with `route()` and
the UI opens app paths only (`safeAppHref` in `NotificationMessage.tsx`, `public/sw.js`); the
old client-called `notify-mention` endpoint is gone (mentions are sent when content is saved).
`Workspace::$hidden = ['settings']` (AI endpoint + encrypted key) — read AI config server-side.

### Uploads keep only allowlisted extensions
`Uploads::extension()` keeps a client extension only if it is in `Uploads::SAFE` (documents,
archives, media); everything else is stored as `.bin`. It used to be a denylist, and `.xhtm`
(served as application/xhtml+xml → script on our origin) slipped through. Exports of page HTML
(PDF / HTML / Markdown) always go through `safeHtml()` — stored page HTML is not trusted.
Visitor text in ticket mails goes through `NewLeadNotification::plain()` (Markdown renders links).
Uploads anyone can make without an account (public ticket form / portal replies) also refuse
programs and scripts outright: `App\Rules\NotExecutableUpload` → `Uploads::isExecutable()` (every
extension in the name + the content-detected MIME type); the browser forms pre-check with
`resources/js/lib/blockedUploads.ts` (same list — change both together). Logged-in uploads keep
the allowlist renaming only.

### A replaced upload needs a new file name (GitHub #154)
Project and bookmark icons used to be stored as `…/{id}/icon.<ext>` on every upload. Replacing one gave the same
path / URL: the settings form wasn't dirty (nothing to save) and browsers / CDNs kept the cached old image. Each
upload is now `icon-<random>.<ext>` (`Uploads::iconName()` / `iconFileName()`); `Uploads::isOwnIconPath()` accepts
that and the pre-v1.53.0 `icon.<ext>`, so an old icon is still deleted when replaced. A project settings form that
sends back another own icon path than the current one (opened before a newer upload) keeps the current icon. Any
new "replace the file" upload: give it a fresh name and `WorkspaceFiles::forget()` the old one, never overwrite in
place.

### Accounts, invitations and connected apps
- An email is "proven" only by `email_verified_at` (raw column — `hasVerifiedEmail()` is always
  true when the instance doesn't require verification), a provider-verified social email, or the
  invitation link. Sign-up no longer joins invited workspaces; the `Verified` listener in
  `AppServiceProvider` (or `/invite/{token}`) does — guests opening an invite are sent back to it
  after sign-up / login (`url.intended`). `acceptPendingForUser` skips existing memberships. A social login that matches a never-verified
  account resets it (`SignOutEverywhere`) before linking; Google needs `email_verified`.
- **Sign in with Microsoft (v1.42.0, BRAI-148) — which email is trusted.** The email only links or creates
  an account, so it is security-critical ("nOAuth": an Entra tenant admin can put ANY address in a user's
  `mail`). Trusted only from the **id_token `email` claim** of a personal account (`tid` = consumer tenant
  `9188040d-…`) or of a work / school account with **`xms_edov` = true** (optional claim, must be switched
  on in the app registration), never for a B2B guest (`acct` = 1). Never Graph `mail`, `userPrincipalName`
  or `preferred_username`. Without a trusted email an account already linked by `microsoft_id` still
  signs in; linking / sign-up is refused ("We couldn't confirm the email address…"). The key is
  `users.microsoft_id = "{tid}:{oid}"` (not `sub`, not the Graph id, never the email). Emails are
  lower-cased and matched with `lower(email)`. Suspended users are refused before `Auth::login`. The
  id_token signature isn't verified (token endpoint over TLS + secret + PKCE, OIDC Core 3.1.3.7); its
  claims are (`aud`, `iss`, `exp`, `nonce`, GUID `tid` / `oid`, tenant pin). Entra setup:
  [`tasks/feat-microsoft-login.md`](./tasks/feat-microsoft-login.md).
- **Sign in with Apple (BRAI-449) — the form_post callback has no session.** Apple must use
  `response_mode=form_post` when asking for name / email: a **cross-site POST**. The SameSite=Lax session
  cookie isn't sent with it, and a session started there would *replace* the browser's cookie (losing state,
  nonce and `url.intended` — the native apps' `/app/authorize` return). So `POST /login/apple/callback` drops
  the whole `web` group (`withoutMiddleware('web')`: no session, no CSRF; also in the CSRF `except` list),
  stashes `{code, state, error, name}` in the cache under a random one-time key and 303s to
  `GET /login/apple/finish?key=…` (same-site again), which checks the state and signs in. Don't "fix" this
  with `SESSION_SAME_SITE=none`. The id_token **is** signature-checked (Apple JWKS, cached 1 h, refetched for
  an unknown `kid` at most once a minute) plus iss / aud / exp / nonce. Email trusted only with
  `email_verified`; private relay addresses (`@privaterelay.appleid.com`) count as verified. The name comes
  only in the FIRST callback's `user` field (never in the id_token); without it a new account is named after
  the email's local part, or "Apple user" for a relay address. `users.apple_id` = `sub`. Relay addresses only
  receive mail from senders registered at Apple (docs-site `integrations/apple.md` step 5).
- **Sign in with Apple — revoke on account deletion (App Store 5.1.1(v)).** Apple's revoke endpoint needs a
  token, and the id_token's `sub` isn't one, so the **refresh token** of the code exchange is kept
  (`users.apple_refresh_token`, `encrypted` cast, `$hidden`, overwritten on every Apple sign-in; a missing one
  keeps the stored token). `UserDeletion::delete` (Profile and Admin deletion) reads it before deleting and,
  after the row is gone, dispatches `RevokeAppleToken` with the token **in the payload** — the job can't load
  a deleted user, hence `ShouldBeEncrypted`. On a sync queue in a web request it is dispatched
  `->afterResponse()` (as `MobilePushChannel`), so DELETE /profile never waits for Apple. Accounts that signed in with Apple before this change have no
  token: nothing is revoked (users can remove the app under Apple ID → Sign in with Apple). A token encrypted
  with an old `APP_KEY` (DecryptException) is skipped, never blocks deletion. If the mobile app ever does
  *native* Sign in with Apple, its tokens belong to the bundle id: store them and revoke with that `client_id`.
- `App\Http\Middleware\GuardOAuthFlows` runs globally (for `/oauth/register`, which has no group)
  AND in the web group — the `/oauth/authorize` verification check needs the session, and global
  middleware runs before StartSession (`$request->user()` is null there). `POST /oauth/register` is throttled and https
  redirect hosts must be in `mcp.allowed_redirect_hosts` (+ `MCP_REDIRECT_HOSTS`) or loopback —
  the package's own `redirect_domains` stays `*` because it can't do wildcard hosts (extension
  ids). Unverified users can't reach `/oauth/authorize`. The consent page shows the redirect host.
- Password change / reset → `SignOutEverywhere` (sessions, remember token, all OAuth + CLI tokens).
  Users revoke apps under Profile → Connected apps.
- Web push endpoints must be a known push service (`PushSubscriptionController::PUSH_HOSTS`).
- **Expo push receipts need a real queue.** A ticket `ok` only means Expo accepted the message;
  `DeviceNotRegistered` for an uninstalled app usually shows up only in the *receipt*, ready ~15 min later.
  `SendMobilePush` therefore dispatches `CheckMobilePushReceipts` with a 900 s delay — only when it runs on a
  real queue: the sync driver ignores delays, so the check would run at once and find nothing (sync installs
  rely on tickets alone). The receipt job carries device ids + a SHA-256 of the token sent, never the token,
  and clears the token only while the hash still matches (the app may have registered a new one meanwhile).
- `FrameProtection` (web): pages without their own CSP get `frame-ancestors 'self'`; embeds keep
  `frame-ancestors *`.

### Auth links and login limits (security hardening, 2026-10-23)
- Email verification links are `signed:relative` temporary signed URLs (built in
  `VerifyEmailNotification`, host from `APP_URL`, signature over path + query only, so proxies /
  another host don't break them). The route never signs anyone in — don't add `Auth::login()` back.
- Reset links come from `APP_URL` (`ResetPassword::createUrlUsing` in `AppServiceProvider`), never
  from the request host.
- `App\Support\AccountLoginThrottle`: 20 failed password logins per account / 15 min, any IP —
  web login and `/api/cli/login`; a password reset clears it. Trade-off: anyone who knows an email
  can keep its password login locked (reset / social login still work). Real fix for IP spoofing is
  a correct `TRUSTED_PROXIES` (never `*` when the app port is reachable directly).

### App API sign-in: own tokens, refresh reuse, serialize refreshes (v1.49.0, BRAI-428 / BRAI-355)
- **Own opaque tokens, not Passport** (decided with the user 2026-11-01): Passport TTLs are global
  (MCP / CLI keep 30 days) and it has no refresh-reuse detection or device binding. One table,
  `app_devices`, holds each install and its one current pair (sha256 only); codes live in the cache
  (`AppAuthCodes`, atomic `Cache::add` marker = single use). Isolation is structural: `bra_…` is not a
  JWT (Passport rejects it), a Passport JWT is not in `app_devices` (`auth:app` rejects it).
- **Refresh reuse:** every refresh replaces the pair and keeps the old refresh hash in
  `previous_refresh_hash`. Seeing that hash again = a copy was stolen (or the client misbehaved) →
  `AppTokens::revoke($device, 'refresh_reuse')`, `AppRefreshReuseNotification` (account mail) and
  401 `invalid_grant`. The lookup runs under `lockForUpdate`, so of two parallel refreshes with the
  same token the second sees the rotated row and counts as reuse. **Clients must serialize
  refreshes** (one in flight, the others wait for its result) or they sign themselves out.
- **Consent page is Inertia, not Blade:** a password login is an Inertia XHR that follows
  `url.intended`; a Blade page would land in Inertia's error modal. The decision answers with
  `Inertia::location()` (409 + `X-Inertia-Location`), so the browser itself navigates to
  `brainitive://…` — a 302 to a custom scheme inside an XHR goes nowhere. Password, Google, GitHub,
  Microsoft and Apple logins all return through `redirect()->intended()` (tests in `AppSignInTest`).
- **Revocation:** `SignOutEverywhere::run($user, $keepSessionId, $appReason)` ends browser sessions, the
  remember token, Passport tokens **and** every app device (`AppTokens::revokeAllFor`, since BRAI-377 — before,
  the social-login takeover paths left the squatter's apps signed in). Reasons: `suspended`, `deleted`,
  `password_changed`, `account_takeover`, default `signed_out_everywhere`. **Refresh reuse does not run it**
  (decided 2026-11-02): it revokes only that device — which also ends the web session its webview opened
  (`EndRevokedAppDeviceSessions`) — plus the email, so a client that refreshes twice in parallel doesn't sign the
  user out everywhere.
- **Webview session:** `/app/session/{code}` logs into `web` with remember-me (cookies survive app
  restarts) and only follows a relative `?to=` (`/…`, not `//` or `/\`). Confirm page + device binding: see
  "App API security review" below.
- **Tests:** after an `auth:app` request the test client keeps the guard's user and the default
  guard is `app` — call `Auth::forgetGuards()` before re-using a revoked token, and
  `assertGuest('web')` / `assertAuthenticatedAs($u, 'web')`.

### App API security review (v1.49.0, BRAI-377)
- **TV scope = route-name allow-list.** `config/app-api.php` → `clients.*.abilities` (`Str::is` patterns on the
  route name without `app.v1.`), checked by `EnsureAppClientAbility` on the `auth:app` group → 403
  `client_not_allowed`. It is in the middleware priority list **before `SubstituteBindings`**, so a refused call
  never says through a 404 whether a record exists. A guard that already knew the user (one app instance, several
  test requests) has no device on the request: the middleware then looks the bearer up itself, else it would
  refuse desktop calls in tests. `AppClientAbilitiesTest` pins the TV's exact list — a new route is closed to it
  until added. The device code's origin (IP, created_at) lives in the cache payload: no migration.
- **`/app/session/{code}`: why the desktop webview may skip the confirm page.** The attack is login CSRF / a silent
  account swap: someone sends the victim a link to *their own* web-session code. A web page can't set the user
  agent of the victim's browser (it's not a header `fetch` / a link may set), so a planted link in a normal browser
  never carries ` BrainitiveDesktop/` or ` BrainitiveMobile/` (the mobile webview's marker, same rule) and gets the
  confirm page; and a signed-in user is never swapped without a
  click, even in the webview. The code is consumed on the **GET** and the pending sign-in bound to that session
  (5 min): a copy of the URL is dead from the first open, and the POST carries no code, only the session's CSRF
  token. Link unfurlers spend the code — fine, it's never meant to be shared.
- **A webview session ends with its device.** `/app/session` stores `app_device_id`; `EndRevokedAppDeviceSessions`
  (web group) asks `AppWebSessions::deviceActiveFor` — one indexed query cached 60 s **per device**, and
  `AppTokens::revoke` forgets that cache (now and after commit), so the next request already sees it. Logout
  there cycles the remember token: the user's remember-me cookies in other browsers stop working too (their
  sessions stay). Sessions without the key (normal logins) are never checked.
- **Collab (live doc editing) sockets close on revoke too.** `CollabToken` carries `dev` for App API callers
  (`PageCollab::session(…, $device)`); `internal/collab/access` takes optional `devices: [{id, user_id}]` and answers
  `revoked_devices` (`AppTokens::revokedAmong`, shared with the live endpoint). The collab server asks on connect
  (refuses with 4410 / reason `device-revoked`, not 4401) and in its minute re-check, and closes the **whole socket**
  (`connection.webSocket.close(4410)`, not just the document's CLOSE message, which arrives as code 1000). The live
  push `POST /internal/live/devices/revoked` reaches it through `attachLive({onDevicesRevoked})` in
  `realtime/src/index.js`. Old realtime ↔ new Laravel stay compatible (`devices` optional); restart the realtime
  service after the deploy.

### Codex security review of v1.49.0 (2026-11-02, `fix/app-api-codex-review`)
Decisions and traps from the review; the finding list is in `docs/ai/tasks/release-v1.49.0.md` → Codex security review.
- **Never remember an app webview.** A remember-me cookie rebuilds an authenticated session from scratch — without
  `app_device_id` — once the session expires or is lost, so `EndRevokedAppDeviceSessions` never sees the device and a
  revoked device is back in. `/app/session` signs in **without** remember-me and expires an older recaller; a
  native-app webview (UA ` BrainitiveDesktop/` / ` BrainitiveMobile/`) that was signed in *via the recaller* (no
  device binding) is logged out of that browser with `logoutCurrentDevice()` — **not** `logout()`, which cycles
  `users.remember_token` and signs every normal browser of the user out of remember-me too (Laravel keeps one token
  per user). The app then lands on `/login` and mints a fresh session with its token (desktop: `flows::on_web_session_lost`).
  The revoked-device path still uses `logout()` (cycles the token) to kill recallers webviews got before the fix.
- **Pending approvals live in the cache, so they carry a generation.** Consent-page codes and approved TV codes can't be
  listed per user; each carries `users.app_auth_generation` from the approval, `SignOutEverywhere` bumps it, and
  `AppDeviceSignIn::create` compares it under the user row lock it already takes (no gap between check and insert).
- **A replay must re-check visibility.** `CreatesOnce` and the template-project replay answer the model as it is
  *now*; the caller must still see it (policy `view`, else the call site's `$visible`) — otherwise 404, never its data.
  A model without a `view` policy and without `$visible` throws a LogicException on replay (caught by the tests).
- **Editor uploads are metered and reserved.** `editor_uploads` rows (workspace, size) are counted by
  `WorkspaceUsageMeter`; `LimitGate::reserveFiles` checks and adds the bytes under a row lock of `workspace_usages`, so
  repeated / concurrent uploads stop at the limit before the nightly measure (which recomputes the real total). The
  web `/upload/*` needs a workspace (field, else the `/workspaces/{slug}` referrer; none → 422, not theirs → 404).
  Editor files are never attachments, so nothing counts twice. Attachments / bookmark files still use the stale check
  (`FileRoom::ensure` / `file.room`): a follow-up, not a leak.
- **The content limit covers pages and issues only** (`Issues::create` holds the issue check, so sync and every caller
  get it). Task lists, tasks, snippets, bookmark items and comments are metered but not blocked on any surface (web,
  App API, MCP, CLI, extension) — a product decision, not an MCP bypass.
- **Project membership needs the workspace membership.** There is no project-only role. `User::projectRole` /
  `hasProjectAccess` / `adminProjectIds` ignore project rows of workspaces the user left, `Workspace::removeUser` drops
  both in one transaction, `php artisan memberships:prune-orphans [--force]` cleans rows from before.
- **Refresh reuse: any earlier token.** Every used refresh hash is kept (`app_device_refresh_uses`, pruned after the
  refresh TTL and on revoke). A token-format counter (`brr_<device>.<n>.<secret>`) was rejected: without the old
  token's hash, anyone could forge `brr_<id>.0.x` and sign out any device by id.
- **A calendar's `is_active` is an off switch** ("turn single calendars on or off"; the app also switches a connection
  off when its Google access expired, so Google isn't called). Lists *and* explicit ids (MCP tools, App API
  create / show / update / delete) require it.
- **Provider ids are one path segment.** `rawurlencode` keeps `.` and `..`, so ids that are dot segments or hold `/`,
  `\` or controls are refused before building a URL (`GoogleTasksService::segment`).
- **Series vs occurrence.** Lists hand out occurrence ids only; a CalDAV id without `~<occurrence>` or a Google id
  without `_<time>` names the whole series. `CalendarProvider::deleteEvent(…, $wholeSeries)` refuses a series unless
  asked (MCP `scope: series`); meetings / bookings pass `true` for their own single events (skips Google's extra GET).
- **MCP:** no request logging before `auth:api` (the `[MCP-DEBUG]` logger is gone); `/mcp` is `throttle:120,1,mcp`
  per user after auth (connectors share egress IPs). Scope-less Passport tokens still reach MCP on purpose: the CLI /
  Copilot token `brainitive-cli` has no scopes (see the review section for the enforcement plan).
- **Google failures log reason codes only** (`GoogleCalendarService::errorSummary`), never the response body.

### Codex config review of v1.49.0: CI, Docker, headers (2026-11-02, `fix/v1.49-config`)
Item list + what needs the owner: `docs/ai/tasks/release-v1.49.0.md` → Codex config review.
- **Nothing is published untested.** `release.yml` (push to `main`) runs `already-tested.yml` (`proven-by: pre-release.yml
  tests.yml`, same git tree) and else the full `tests.yml` before the release, extension zips, CLI binaries and image.
  `docker-publish.yml` gates hand-pushed `v*` tags / manual runs itself; `release.yml` calls it with `tested: true`. A
  called workflow's jobs may only ask for permissions the caller's job grants, even when they're skipped: `release.yml`'s
  `docker` job grants `actions: read` for that reason. Jobs after a skipped `tests` need an explicit
  `if: !cancelled() && needs.X.result == 'success'` (default `success()` treats a skipped ancestor as failure).
- **Every action is SHA-pinned** (`@<sha> # vX.Y.Z`); `release.yml` and `cla.yml` default to `permissions: {}` and grant
  per job. `cla.yml` runs on `pull_request_target`: never add a checkout or any step that runs PR code there.
- **SSH host key:** `appleboy/ssh-action` checks the host key only when `fingerprint` (`DEPLOY_FINGERPRINT`) is set; it
  has no known_hosts input. A step before every SSH deploy warns when it is missing, and fails when the repo variable
  `DEPLOY_REQUIRE_HOST_KEY=true` (fail closed only once the secret exists, so a missing secret can't turn a deploy red).
- **Security headers (`SecurityHeaders`, web group, `config/security.php`).** HSTS (`max-age=31536000; includeSubDomains`,
  no preload) on HTTPS responses, default on only with `APP_ENV=production` (dev = `staging` → none). The script CSP is
  **report-only** (`CSP_MODE=report-only|off`, no enforce mode yet): `script-src 'nonce-…' 'strict-dynamic'` +
  CSP2 fallbacks, `object-src 'none'`, `base-uri 'self'`, `report-uri` only with `CSP_REPORT_URI`. The nonce is
  `Vite::useCspNonce()` from the middleware; every inline / external `<script>` in a Blade view needs
  `nonce="{{ Vite::cspNonce() }}"` and `@routes(nonce: Vite::cspNonce())`, or the console reports it (it'll block once
  enforced). Violations are console messages, not `pageerror`s, so the e2e fixtures don't fail on them.
  **Trap:** with a nonce, Laravel's `AddLinkHeadersForPreloadedAssets` puts `nonce="…"` on every preloaded chunk (~140 on a
  board page → +7 KB `Link` header; Playwright's request client failed with "Header overflow"). The web group uses our
  `App\Http\Middleware\AddLinkHeadersForPreloadedAssets` (same, minus the nonce); the page's `<link>` tags keep it.
- **Debug only for `APP_ENV=local` by default** (`config/app.php`); `.env.example` no longer sets `APP_DEBUG`, so
  `phpunit.xml` sets `APP_DEBUG=true` (as CI had it). `ProductionConfigWarnings` logs `[config] …` warnings in
  production (hourly per problem, via the cache): debug on, a non-local `http://` `APP_URL` (boot), and mail actually
  sent through a `log`-transport mailer (`MessageSending`: an admin-console SMTP replaces `MAIL_MAILER=log` at runtime,
  so a boot check would be wrong).
- **Docker:** `compose.yaml` publishes on `BIND_ADDRESS` (default `127.0.0.1`); Brainitive's own HTTPS needs
  `BIND_ADDRESS=0.0.0.0`. `TRUSTED_PROXIES` is empty in `.env.docker.example` (was all of RFC1918): a host proxy reaches
  the container from the Docker network gateway, which is what to trust. Base images in the `Dockerfile` are pinned
  `tag@sha256:<index digest>` (refresh with `docker buildx imagetools inspect`); images also get `sha-<short>` always.
- **Docs site:** VitePress 1.6.4 (newest 1.x) runs on vite 6 through `overrides` in `docs-site/package.json`; check
  `npm run build` there after any VitePress bump and drop the override once VitePress ships a patched vite.

### Lead form logic lives twice
Which steps / questions a visitor sees is evaluated in the browser (`lib/leadForms.ts`) *and*
on submit (`LeadFormDefinition::visibleFields`) — hidden questions are never validated and
their answers are dropped. Keep the operators identical (a condition on a hidden question
counts as unanswered). Lead answers are keyed by field id; `leads.meta.labels` keeps the
question labels at submit time so answers to deleted questions stay readable.
`/f/*` is CSRF-exempt (stateless submit + events); deleting a form clears `public_slug`
and renames `slug`, because both unique indexes include soft-deleted rows.

### Production deploys never run seeders
`deploy.yml` runs `migrate --force` only; `docker/entrypoint.sh` seeds item types and
priorities, the git-deployed server didn't. Reference rows the app needs (types, priorities)
must arrive through a migration that calls the idempotent seeder (see
`2026_10_23_150000_ensure_default_item_priorities.php`, BRAI-85) — otherwise pickers are
empty in production while tests and Docker look fine.

### Docker: the container can't write /app/public — make web-root files at build time (GitHub #153)
The image runs as `USER www-data`, but `/app` (incl. `public/`) belongs to root; only `storage`, `bootstrap/cache`,
`/data`, `/config` and `/collab` are chowned. `public/storage` → `storage/app/public` is therefore created in the
`Dockerfile`'s root `RUN` block (`ln -sfn`); the entrypoint's old `storage:link >/dev/null 2>&1 || true` failed
silently and every upload (icons, logos, images) answered 404. The entrypoint now runs `storage:link` only when the
link is missing and prints a `WARNING` when it can't. Anything else that must exist in the web root or outside the
chowned folders: create it at build time too, never at runtime. `tests/Unit/DockerStorageLinkTest.php` guards it.

### Docker self-hosting runs PostgreSQL — the migrations don't run on MySQL / MariaDB
`compose.yaml` shipped MariaDB 11.4 until 2026-10-25, but no fresh install ever got past
`2026_02_23_140000_move_bookmarks_to_workspace` (MariaDB error 1553: the unique index it drops
backs a foreign key) — and MySQL DDL isn't transactional, so every container restart then failed
on "Duplicate column". Tests, CI and production all run PostgreSQL, so Docker does too
(`postgres:16-alpine`, like CI) on a new `pgdata` volume — the old `db` volume may hold MariaDB
files, and Postgres refuses a non-empty data directory ("initdb: directory exists but is not empty"). Don't reintroduce MySQL in compose without running all
migrations against it.

### SQLite-incompatible migrations
- `2026_02_03_145210_add_member_role_to_workspace_user_table` uses
  `ALTER TABLE … DROP CONSTRAINT`, which SQLite doesn't support. Breaks `php artisan
  migrate` on a fresh DB **and** all `RefreshDatabase` feature tests (which use `:memory:`).
  **Workaround:** recreate the `workspace_user` table with `'member'` in the CHECK
  constraint, then fake the migration.
- `2026_02_23_153119_extend_bookmarks_icon_for_url` uses MySQL `MODIFY` syntax with no
  SQLite branch. SQLite ignores varchar length, so this can be safely faked locally.

### Web push silently never delivers without VAPID keys
`config/webpush.php` reads `VAPID_SUBJECT` / `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY` from the
env. If they're unset (the default `.env` ships them blank), the Inertia `push.vapidPublicKey`
prop is empty so **no browser can ever subscribe**, and the server can't sign payloads — so
*all* browser notifications silently fail with no error. Generate keys once with
`php artisan webpush:vapid` (writes the two keys to `.env`) and set `VAPID_SUBJECT` (a
`mailto:` or URL) manually — the command does **not** write the subject. Then `php artisan
config:clear`. The in-app bell (database channel) is unaffected by VAPID.

### Email verification blocks login in dev
Registration requires email verification. With the default `MAIL_MAILER=log`, the
verification email is written to `storage/logs/`. To bypass during development:
```bash
php artisan tinker --execute="\App\Models\User::where('email','...')->update(['email_verified_at'=>now()]);"
```

---

### Helpdesk SLA: derived dates, business-time maths, recompute points (v1.40.0, BRAI-125)
- **Never write the `sla_*` ticket columns by hand.** `TicketSla::apply()` derives all of them from the
  ticket, its helpdesk's policy and "now"; the `Ticket` `saving` hook runs it on create and when priority,
  column, `completed_at` or `first_responded_at` change. Bulk writes through the query builder skip it — call
  `TicketSla::recompute()` for those. Policy saves recompute the **open** tickets only; resolved tickets keep
  their historical result.
- **First response = first public reply with a `user_id`** (`TicketReply` `created` hook), so every agent
  path counts: the reply box, the resolve dialog's closing message, emailed replies (ticket 3). Internal
  notes and contact replies don't. Resolving a ticket before its first-response due time also meets it.
- **Business time is built from local wall-clock windows per date** (`BusinessCalendar`), then turned into
  instants: a DST day's window is an hour shorter / longer, opening times never shift. `to < from` = an
  overnight shift that belongs to the day it opens. A "day" target = one business day (`to − from`), 24 h
  when 24/7.
- **Pauses only stop the resolution clock** (pause columns, e.g. "Waiting on customer"). Paused business
  minutes are added to the resolution target when the ticket leaves the column; a ticket paused past its due
  time counts as breached from the moment the pause began.
- **`warn_at` doubles as "when the checker looks"** (= due when warnings are off), so the checker's query is
  two indexed comparisons. Notifications are once per (ticket, warning|breached, target, person) via
  `sent_item_reminders` keys `ticket_sla:<id>:<kind>:<target>`; reassigning sends the new assignee their own.
- **The badge also computes "breached" in the browser** (`lib/sla.ts`), because dev.brainitive.app runs no
  scheduler. Keep `lib/sla.ts` and `TicketSla` in sync. e2e triggers the checker through
  `helpdesks.sla.e2e-check`, which only exists with `APP_ENV=e2e`, so that journey is skipped on dev.

### Trello import: what maps to what (v1.41.0, BRAI-65)
- **Always a new Kanban board.** `Board::created` adds To Do / In Progress / Done; the importer deletes
  them in the same transaction and creates one column per **open** list, in list order. Archived lists
  never become columns; their cards count as archived. Done column: the last open list named "done" /
  "complete(d)" / "finished" (also "erledigt", "fertig"), else the last open list; the user can change it.
- **Archived cards** (card closed, or on an archived list) are skipped by default, else they go to the done
  column. Cards in the done column get `completed_at`.
- **Order and keys:** cards sorted by list position, then card `pos`; keys come from `getNextItemKey()` in that
  order. `position` per column and `backlog_position` are derived from that order, so a resumed run writes
  the same values.
- **People:** auto-suggested only by email (Trello rarely exports emails); otherwise the user maps each
  member in the preview. The first mapped member becomes the assignee, the others are named in the
  description ("Also on this card in Trello: …"). Option values pass `ProjectMember`; `run()` filters them
  against the current project members again.
- **Descriptions:** `PageContentConverter::markdownToHtml()` (bare URLs become links first) → `SafeHtml`.
  Checklists are appended **after** sanitizing, as Lexical check lists built from escaped text
  (`<li role="checkbox" aria-checked>`): `SafeHtml` strips `aria-checked`, and the issue view toggles by it.
  Attachment links (http/https only) are added only when the user asks; files are never downloaded.
- **Subtasks mode:** each checklist item → a subtask (type `subtask`, done items in the done column,
  "Checklist: item" titles when a card has several checklists); cards with more than 50 items keep a
  check list instead.
- **Labels:** only labels the imported cards use. Matched to project labels by name (case-insensitive) or
  slug, otherwise created with Trello's colour as hex; unnamed Trello labels are named after their colour.
- **Not imported (counted in the report):** comments (Trello's JSON export only holds the newest 1 000
  actions anyway), custom field values, attachments, power-ups.
- **Memory:** uploads are capped at 25 MB (exports are usually a few MB). Decoding needs ~16× the file size
  in PHP arrays, and the preview runs inside the web request, so `TrelloExport` raises `memory_limit` to at
  most 512 MB (never lowers it). Raise both together if bigger boards ever need importing.

### Jira import: what maps to what (v1.41.0, BRAI-139)
- **Columns are read by position.** Jira repeats a column name once per value (`Labels`, `Sprint`,
  `Comment`, `Watchers`, `Attachment`, …), so `CsvReader` rows are plain lists and `JiraExport` looks names
  up case-insensitively. Backslash is not a CSV escape (`\\` is a wiki line break). An odd number of `"`
  in the file = a cut-off cell → the preview fails. Uploads are capped at 25 MB; the file is streamed
  with `fgetcsv` (preview runs in the web request).
- **Statuses → columns:** one column per status in status-category order (the `Status Category` column,
  else the resolution, else the name); every done-category status → one "Done" column. The user renames /
  merges columns by typing the same name and picks the done column; it always exists and comes last.
- **Hierarchy:** `Parent id` / `Parent` (sub-tasks, Cloud parents) or `Epic Link` (a key) → `parent_id`.
  Issues are created parents first (sorted by depth); cycles are cut, deeper than `Item::MAX_DEPTH`
  moves one level up, parents missing from the file → top level, each with a warning.
- **Sprints** (optional; makes the board Scrum) come over as **planned** sprints (the CSV has no sprint
  state). An issue's sprint is the last one Jira lists. Because an issue and its sub-issues share one
  sprint in Brainitive, a top-level issue takes its own sprint, else the sprint most of its sub-issues
  were in (warning when they differed). The result link opens the backlog for Scrum boards (the board
  page shows only the active sprint).
- **People:** assignee / reporter cells are display names (Cloud) or user names (Server, sometimes
  emails): matched by email, else by a unique member name; the rest stays unassigned and the reporter
  name stays in the "Jira: KEY · Reported by X on date" line. Comment authors are account ids; they
  are resolved through the `Assignee Id` / `Reporter Id` / `Creator Id` columns, else "a Jira user".
- **Comments** are created directly (Comment + `commented` history entry), not via `ItemComments::add`,
  which would send mention / comment notifications (ImportScope only silences Assignments and DomainEvents).
- **Report counts** come from the run's `import_mappings` at the end of `run()`, minus what an earlier
  attempt already reported, so a crash + resume neither loses nor doubles counts.
- **Not imported (counted):** custom fields (other than Epic Link/Name, Story Points, Start date, Rank, …),
  attachments, watchers, work log entries, components, versions. Images and `[^attachments]` in the
  markup become text; external images become links (nothing is fetched).

### Notion import: tree, links and files (v1.41.0, BRAI-66)
- **Tree:** a Notion page with subpages becomes a **folder** (same name) holding the page first, then the
  subpages; a database (CSV) becomes a table page (+ folder when its rows have pages). Folders without
  a page of their own (teamspace folders) stay folders; Notion's `Export-<uuid>` wrapper folder is
  dropped. Children are ordered as the parent page links them (database rows: CSV order), then by title.
- **Drafts:** every page is created `status = draft` by the importing user and never published, so only
  the author and admins see them. **Folder names are visible to the whole project** (folders always are).
- **Two passes:** pass 1 creates the tree (`notion_folder` / `notion_page`, source id = Notion id, or a
  hash of the path when the name has none); pass 2 writes each page's content once (`notion_content`
  mapping, in the same transaction as the update + report save) with links via `ImportMappings::map`.
  Links to skipped (empty) pages keep their words only; links to files / pages missing from the export
  become text and are reported (preview + report).
- **Paths are compared in NFC** (macOS zip tools write NFD names, Notion links are NFC).
- **Files:** only from inside the archive, stored like editor uploads: FileController's validation rules,
  `Uploads::imageExtension` / `extension`, the public disk, `Storage::url`. Names are UUIDv5 of
  (run uuid, path), and `imports/<run>/notion-stored.json` lists what was stored, so a retry neither
  duplicates nor double-counts. SVG, video etc. aren't accepted by the editor and are reported.
- **Markdown:** `Imports\Shared\MarkdownHtml` (league/commonmark GFM, single newline → `<br>` for Notion),
  not `PageContentConverter::markdownToHtml` (no nested lists, raw HTML escaped; tables since v1.51.0). HTML longer than
  500 000 characters is refused (`ImportFailed`, page named) because `SafeHtml` would truncate it.
  Tables stop at 1 000 rows / 400 000 characters with a note; the original CSV is linked. CSVs are read
  with the Jira import's streaming `CsvReader` (a damaged CSV fails the preview, naming the database).
- **Limits (fail in the preview):** 2 000 pages / databases / folders, 256 KB Markdown per page, 5 MB per
  CSV, SafeZip 5 000 files / 512 MB. Upload rule 200 MB, but `docker/php.ini` caps uploads at 50 MB
  (`post_max_size` 55M): raise both for bigger exports. Memory stays bounded: page bodies are read from
  disk when needed, never all held at once.

### Project export + restore: what travels and why (v1.41.0, BRAI-81)
- **An archive is content, not a backup of the instance.** Included: boards, columns, swimlanes,
  sprints, releases (without public token / published page), issues (subtasks, labels, types,
  priorities, custom fields incl. archived ones, comments, attachments, links inside the project), docs,
  folders and whiteboards (live content; drafts only if the exporter can see them; no unpublished changes
  of published docs, no version history), task lists, plans (rows linked to issues by ref, no share
  token), helpdesk structure (columns, form fields, form texts from `HelpdeskForm::SETTING_KEYS` only).
  Never: members / roles, tickets / contacts, leads, time entries, history / watchers, integrations,
  webhooks, automations, share links / tokens, board views, recurring issues, snippets / bookmarks.
  `ProjectArchive::NEVER` lists them and the manifest repeats them with counts.
- **People are metadata.** `people.json` has name + email of everyone the content points at. Restore maps
  them to workspace members (the preview's choice, else the same email) and adds mapped people to the
  new project as editors. It never invites or creates anyone. Comments are written by the restoring user
  with "Originally by Jane Doe on 3 Mar 2024".
- **Verify before writing:** `ProjectArchiveReader` unpacks through `SafeZip`, then refuses a wrong
  format, a newer version, a missing / changed (sha256) file, an unlisted file and unsafe manifest paths.
  The preview decodes one module at a time (web request, memory ≤ 512 MB); a module is capped at 48 MB,
  and the export refuses a project that would exceed it (`ArchiveTooLarge`).
- **Resume:** every record is `ImportMappings::once` with its archive ref; embedded media get
  deterministic names (`uploads/images/<run uuid>-<ref>.png`), so a retry reuses them. Report counts
  come from the mappings at the end, not from the progress counters (those are short after a crash).
- **Download security:** temporary signed *relative* URL (proxies), plus the exporter's session, plus an
  unexpired row with a file. An expired notification link redirects to the settings with a message.
  Files go after 24 h (`exports:cleanup`; dev has no scheduler, so a new export also cleans up).

### Guest identities: not members, and never under `/portal` (v1.42.0)
Contract: [`tasks/release-v1.42.0.md`](./tasks/release-v1.42.0.md) → "Foundation".
- **A `PortalIdentity` is an email, not a member.** It gets no workspace / project access and no policy
  passes for it. A verified Brainitive user is always their own identity (linked by email), so team
  members can use portals without a second sign-in.
- **`portal.identity` only proves "this email is theirs".** Every portal checks its own access on top
  (portal enabled, post visible, active client membership, …). Signing in is open to any email.
- **Prefixes:** guest sign-in is `/guest/*`; portal pages live under `PortalAuth::RETURN_PREFIXES`
  (`/feedback/`, `/client/`) or the sign-in link can't return to them. **Never `/portal/*`** — that is
  the stateless, CSRF-exempt helpdesk ticket portal.
- Opening a sign-in link shows a confirm page; only the POST spends the token (mail scanners open links).
- Mails to guests are plain mail-only `Notification`s outside `NotificationCatalog` (guests have no
  preferences), like `TicketContact` mail.

### Feedback portal: public shape, votes, merges (v1.42.0, BRAI-60)
- **The public side only sees `FeedbackPresenter` output** — never the linked card, author emails,
  moderation data or internal ids. Text is plain (`FeedbackText`); no HTML is stored.
- Disabled / unknown portal → 404. Pending posts are visible only to their author.
- **Votes count once:** unique (post, identity) + `insertOrIgnore` + `votes_count` changed in the same
  transaction under a post row lock — so votes and a merge of the same post serialize, no deadlock.
- **Merge** unions votes and followers without double counting; the old URL 301s to the target only if
  it was public. Create card / link card are idempotent; link card = same project only.
- A status change mails each follower once per post + status (`feedback_status_mails`); the unfollow
  link is a signed URL that works without signing in.

### Client portal: frozen deliverables, 404 vs 403 (v1.42.0, BRAI-73)
- **Deliverables are frozen at publish** (`client_deliverables.content`): a published page version run
  through `DeliverableHtml` (internal links / mentions → plain text, stickies and whiteboard embeds
  dropped, `SafeHtml`), or a plan snapshot without hidden columns and `itemId`. Never drafts, never live
  content — later edits reach the client only by publishing again.
- **Approvals never carry over:** publishing the same page / plan again supersedes the current
  deliverable (its decision stays as history; the new one awaits review). Decisions on superseded /
  withdrawn deliverables are refused under a row lock (no race with a new publish).
- **404 vs 403:** unknown / disabled portal, another portal's ids, a withdrawn deliverable and a
  signed-in but **never invited** identity → 404 (signing in is open to anyone, so "not invited" must not
  confirm the portal exists to strangers). Revoked / expired membership → 403 (`ClientPortal/Denied`).
- Team comments reach the client only via "Reply to client" (`visibility = client`); internal notes stay
  internal.

### Document review: snapshots, anchors and the publish gate (v1.42.0, BRAI-80)
Plan: [`tasks/feat-document-review.md`](./tasks/feat-document-review.md).
- **Reviewers see the snapshot through the review** (`PageReviewPolicy`), not the draft — they get no
  `PagePolicy::view` on an unpublished page.
- **Stale is computed, never stored:** `review.content_hash !== $page->draftHash()`. The hash covers
  name + icon + content but **excludes `excalidrawEmbeds`** (embedded scenes change without the text
  changing; snapshots don't copy them either).
- Status is recomputed lazily on every read / decision / publish check, so a reviewer who lost project
  access drops out without hooks; a deleted user keeps `user_name` on the history.
- **Quote anchors live twice and must stay in sync:** `App\Support\PageReviews\QuoteAnchor` (PHP) and
  `components/page-review/anchors.ts`. 0 matches → outdated; several → the one whose prefix and suffix
  match, else outdated — never attach a thread to the wrong text. Saved page HTML never changes.
- **`ReviewGate` publishing rule:** with `pages.review_required`, publish / publish changes run in a
  transaction that locks the page row, re-reads it, applies the pending editor changes, and refuse unless
  an approved, open review has the current draft hash. Requests / decisions / cancels lock the same row.
  Side doors are closed too: MCP `update-page` (saves into the draft), restoring a version, `PageController::update` name / icon
  (go to the draft), `saveExcalidraw` on non-whiteboards. Any new path that changes a published
  review-required page must go through the gate.

### GitHub App vs manual webhooks (v1.42.0, BRAI-61)
Plan + production setup: [`tasks/feat-github-app.md`](./tasks/feat-github-app.md).
- **Two modes.** Manual webhooks (`/api/webhooks/github/{uuid}`, per-project secret, `mode = webhook`)
  vs the GitHub App (`/api/webhooks/github-app`, app secret, routed by installation + repository id;
  `github_repositories.repo_id` unique = one project per repository). Each instance (prod, dev, every
  self-hosted one) needs its own app — the URLs differ.
- **Installation access check:** the setup state lives in the session (project + user); ownership is
  proven by OAuth during install + `GET /user/installations`. GitHub lists an installation for anyone who
  can read ONE of its repositories, so a project may only follow repositories the connecting person can
  read (`GET /user/installations/{id}/repositories` → `github_connections.allowed_repository_ids`).
- The GitHub App is separate from GitHub social login (`services.github`) — never widen login scopes.
- **A POST to the GitHub API without data must send `{}`, never Laravel's default `[]`.** The manifest
  conversion answered 422 "For 'links/0/schema', [] is not a null or object" (brainitive.app,
  2026-10-27): `PendingRequest::post($url)` JSON-encodes its empty `$data` array. `GithubApi::emptyBody()`
  sends `{}` (conversion + installation tokens). The manifest uses `callback_urls` alone (no `setup_url`)
  to bring people back to `/github/app/setup`. A refused conversion is logged and shown with GitHub's
  reason (`GithubApi::refusalReason`); `FakeGithub` / `Http::fake` don't enforce GitHub's rules, so assert
  the exact request (`Http::assertSent`) when GitHub is strict about it.
  Installation tokens are cached encrypted (`github-app:installation-token:*`), never shown.
- **Merge transitions don't notify watchers.** The move is a model save (history via `ItemObserver`
  marked `ActivityLog::via('github')`, outgoing webhooks, automations), but `item_status_changed` to
  watchers is sent by `BoardController::move`, which the integration doesn't call. Each merged PR moves
  the card at most once (`meta.merge_transition`), never out of a done column.

### Calendar providers: normalized events, read-only calendars (v1.42.0, BRAI-140)
Recipe: [`tasks/feat-calendar-providers.md`](./tasks/feat-calendar-providers.md) → "How to add a provider".
- **`NormalizedEvent` all-day `end_date` is INCLUSIVE.** iCal `DTEND;VALUE=DATE` and Graph all-day
  `end` are exclusive → pass end − 1 day. MCP `list_calendar_events` also returns the inclusive last day.
- **Read-only providers / calendars:** writes go through `CalendarProviders::writable()`; a read-only
  connection throws `CalendarReadOnly` (422 / "This calendar is read-only." in MCP). Per-calendar
  read-only = `credentials.read_only` from the picker. The UI never lets read-only events be dragged.
- A failing provider throws `CalendarSyncFailed` (never returns `[]`); the page stays 200 and shows
  `sync_error`. Only Google deactivates a connection on a failed token refresh — others must not.
- Save rotated tokens / `credentials` with `forceFill()->save()` (a query-builder update bypasses the
  `encrypted` cast). User-supplied URLs (CalDAV, ICS) go through `SafeRemoteUrl` (below), never a bare
  `Http::get`.
- **Outlook (BRAI-140):** tokens refresh 60 s before expiry and once on a 401; a refused refresh keeps the
  connection ("Outlook access expired. Reconnect Outlook." on every load until reconnect — the picker
  `store` copies new tokens onto all rows of the account). 429 / 503 → friendly `CalendarSyncFailed` (one
  short retry when Retry-After ≤ 2 s). Graph ids may contain `/` → `b64.` + base64url in our routes.
  Recurring series: each calendarView instance has its own id, so an edit changes one occurrence. Logs
  carry connection id + status + Graph error code only.
- **Named throttles on calendar routes:** two routes with an unnamed `throttle:10,1` share a counter (and
  `RouteThrottleTest` fails) — give each its own key (`throttle:10,1,calendar.connections.manual.store`).

### Calendar links + CalDAV: SSRF guard, caps, recurrences (v1.42.0, BRAI-141)
Details + limits: [`tasks/feat-calendar-caldav.md`](./tasks/feat-calendar-caldav.md).
- **Every request to a user-entered calendar URL goes through `App\Support\Calendar\SafeRemoteUrl`**
  (public IPs only, pinned resolve via `OutboundUrl`; webcal → https; ports 80 / 443 + `CALENDAR_ALLOWED_PORTS`
  (default 8443, 5001, 5232); manual redirects, max 3, each hop re-checked; credentials only to the same
  origin; 5 s connect / 20 s total; 5 MB cap via a `CappedStream` sink — Guzzle's `progress` callback can't
  abort a chunked body). Transport errors become a generic `CalendarSyncFailed`: their messages carry URLs,
  and ICS URLs are secrets — never shown, never logged.
- **No private / loopback targets outside e2e.** `CALENDAR_LINKS_ALLOW_PRIVATE` works only with
  `APP_ENV=e2e` (fixture server `e2e/helpers/calendar-server.ts`); never pass `$allowPrivate = true` anywhere
  else. Self-hosted CalDAV must be reachable from the internet over https.
- **CalDAV app password:** sent only over https and only to the "site" of the entered server
  (`CaldavClient::site()` — a heuristic, not the Public Suffix List; iCloud's `pNN-caldav.icloud.com` is
  fine); an answer from another origin is refused and its hrefs never followed; multistatus XML with a
  DOCTYPE is refused; event ids are confined to the collection also after percent-decoding. 401 → "Check
  your username and app password." (`sync_error`, connection stays active).
- **No sabre/vobject** (dependency approval): our `Ics/` reader skips BYHOUR / BYMINUTE / BYSECOND,
  BYWEEKNO / BYYEARDAY, sub-daily FREQ, RANGE=THISANDFUTURE and VTIMEZONE rules (unknown zones → standard
  offset). Hard caps: 2000 occurrences per expansion, 50 000 periods per call shared by all series, 20 000
  VEVENTs, 200 000 lines / 30 000 components per file.
- **Recurring CalDAV events are expanded locally** (servers differ in `<C:expand>`, and edits need the
  master). One occurrence is edited through a RECURRENCE-ID override and deleted with an EXDATE; moving a
  whole series is refused (writing DTSTART in UTC would lose its zone). Timed writes are UTC. Floating
  times are keyed by wall clock (no `Z`), so ids match in every viewer zone.
- **ICS:** each link is its own connection (`sha1(url)`, URL only in encrypted `credentials`, UI shows the
  host only; change = remove + add). Cached 15 min with ETag / If-Modified-Since, but a link still failing
  after 15 min raises `CalendarSyncFailed` — the cache never hides it. Several one-off VEVENTs with one UID
  are all shown (DTSTART as occurrence key).

### Online meetings: conferencing is optional on the contract (v1.42.0, BRAI-147)
- `conferenceProviders()` + `createEvent(conference, attendees)`; normalized events carry `conference_url`
  (https only) / `conference_provider` only when there is a call — `NormalizedEvent::KEYS` is unchanged,
  so read them with `?? null`.
- **Google** ignores `conferenceData` without `?conferenceDataVersion=1`; Meet creation can come back
  `pending` (read once more). Deletes send `sendUpdates=all` (guests get the cancellation, as with Outlook).
- **Teams only for work / school accounts:** Graph offers it only when the calendar's
  `allowedOnlineMeetingProviders` has `teamsForBusiness`; personal Outlook.com accounts usually don't →
  "Teams isn't available for this account." `Calendars.ReadWrite` is enough (no `OnlineMeetings.*`).
- Meeting rows aren't soft-deleted; cancel goes through the organiser's own calendar only, others can only
  unlink. Attendee addresses are shown only to the organiser (the notes doc lists member names + "+N
  guests"); members are sent by id and turned into addresses server-side. An issue moved to another
  project keeps its meetings (`meetings.project_id` = where it was scheduled). The notes doc is created
  once (row lock); an unpublished one gives others a 403, never a second doc.
- **One host for the issue's Schedule-meeting dialog (v1.42.1):** `schedulingMeeting` lives in the shared
  `useItemDetail` state, so the "Meeting" quick action and the sidebar open the same dialog. `ItemDetailSidebar`
  is rendered twice on boards / full issue pages (always-mounted sidebar + phone slide-out copy); only the
  always-mounted one hosts the dialog — the sheet copy gets `inSheet` (`scheduleOpen={!inSheet && …}`).
  Without it the dialog opens twice. Same rule for any dialog whose open state moves into `useItemDetail`.

### Calendar feed: stateless, deterministic, throttled per feed (v1.42.0, BRAI-142)
- `/calendar/feed/{token}.ics` is in `web.php` but excludes the session / cookie / CSRF / Inertia
  middleware with `withoutMiddleware` (no `Set-Cookie`; calendar apps send none). Use the same pattern
  for any public route that must not touch the session.
- **Throttle:** per IP is loose (`throttle:600,1`) because Google / Outlook fetch every subscriber from a
  few shared IPs; the real cap is per feed (`CalendarFeedController::FETCHES_PER_MINUTE` = 30, keyed on
  the feed id), which also limits a leaked token.
- **Bodies must stay deterministic** (`DTSTAMP` = `updated_at`, never `now()`), or the ETag changes on
  every fetch and apps re-download everything. `Last-Modified` = `content_changed_at`, so removals and
  lost access count as changes. Google ignores the ICS `URL` property — the link is the last line of
  `DESCRIPTION`.

### Smart links: plain anchors, derived from published content only (v1.42.0, BRAI-143)
- **Saved as a normal `<a>`** with `data-smart-link="<ref>"` + `data-smart-link-view`, so share pages,
  the client portal, MCP, exports and search see a plain link; only the Lexical editor with the
  `smartLinks` prop turns it into a chip / card (comments, tickets, public pages render a link). `SafeHtml`
  allows exactly these two `data-*` attributes on `a`, nothing else.
- **Refs are ids, not URLs:** `item:<id>`, `page:<uuid>`, `ticket:<id>`, `plan:<id>`; a pasted plan URL gives
  `plan:<project-slug>/<plan-slug>`, the endpoint answers with the canonical `plan:<id>` and the editor
  rewrites it.
- **Visibility mirrors ContentReferences:** what exists but the viewer can't open answers `restricted`,
  everything else `not_found` — never a title. Cross-project links render but make no reference.
- **Backlinks derive from published content only.** `Page::saved` syncs a doc's smart links from `content`
  (the published version, or the doc itself before its first publish) — autosaved `draft_content` doesn't
  count until published. Issues sync from `description` in `Item::saved`. Same project only; removing the
  link prunes the derived row.
- The quick-create dialog (`GlobalCreateModal`, `RichLexicalEditor.tsx`) is a separate small editor: a
  pasted URL stays a plain link there.
- **Side "+" block menu (fixed with BRAI-143):** the handle portal unmounted when the pointer left the
  handle for the popover (`onMouseLeave` cleared `hoveredKey`). Keep the handle + popover mounted while the
  menu is open (`RichLexicalEditorFull.tsx`).
- **Docs open full width by default (v1.42.0):** `Pages/Pages/Show.tsx` reads localStorage
  `page-full-width-<uuid>`; only an explicit `'false'` ("Exit full width") narrows it (e2e
  `document-width.spec.ts`).

### Page icons are images too (v1.41.2)
An uploaded page icon is stored as a long `data:` URL. Always render page icons through
`components/page/PageIcon.tsx` (`PageIcon` / `isImageIcon`), never as `{page.icon}` text — the workspace
home and project page printed the base64 across the layout (e2e `page-icons.spec.ts`).

### Search index: hooks touch keys, flush re-reads (v1.43.0, BRAI-55)
- **Hooks only touch `(type, id)`;** `SearchIndexer::flush()` reads the record again and writes what is true
  then (a document, or a removal when it is gone / trashed / hidden). Flushes happen after the response, after a
  queued job, after commit in commands / seeders / tests, and **before every search** (a request finds its own
  writes). Errors are reported, never thrown.
- **Writes that bypass models must touch the indexer.** Query-builder bulk updates / raw SQL skip the observer:
  call `app(SearchIndexer::class)->touch($type, $ids)` (or `touchItems` / `touchTickets` / `touchBoard` /
  `touchHelpdesk` / `touchWhere`) in the same code path; for one-off data fixes run
  `php artisan search:reindex --type=…`. Item type names are not indexed.
- **Bump `SearchReindex::VERSION` whenever a source writes something new** (new field, new type, changed
  rule) — `search:ensure` (every 5 min + Docker entrypoint) sees the unbuilt version and rebuilds; nobody
  runs anything by hand on deploy.
- **Visibility lives in SQL** (`TableSearchEngine::visibleEntries`) and must mirror the view policies (like
  ContentReferences): counts and pages use the same builder, there is no post-filtering. Drafts are visible
  only to the author and project admins; never index `draft_content` (docs index the published version).
- **Extensions are optional.** `pg_trgm` + `unaccent` are created by the migration only when the DB user may
  (savepoint — a privilege error never aborts it); without them search works without typo tolerance /
  accent folding, and `search_unaccent()` returns the input unchanged. A superuser can create them later,
  then `php artisan search:reindex --setup`. SQLite installs use `BasicSearchEngine` (LIKE).
- **Queries never reach tsquery syntax raw:** `QueryParser` keeps letters / digits only, drops modifier
  letters (`\p{Lm}\p{Sk}`) that `unaccent` would turn into `'` / `:`; a database error on a query becomes an
  empty result (reported), never a 500. Highlights use private-use markers U+E000 / U+E001, stripped from
  indexed text, escaped server-side and filtered again by `onlyMarks()`.
- **Capture tokens search titles only** (`ext.search`: `ts_filter(tsv, '{a}')`, no comments) — CONVENTIONS →
  API tokens.
- `DB::table()->whereKey()` is a dynamic where on a `key` column, not the primary key (found writing the
  search tests).

### Offline mode: per-field conflicts, idempotency, session-free shell (v1.43.0, BRAI-82)
- **sw.js never `respondWith`s documents or live routes.** `public/sw.js` handles only same-origin GET
  navigations, full Inertia visits (not partial reloads / polls / prefetches) and `/build/assets/*`; documents,
  realtime / co-editing, JSON and every write get no `respondWith`, i.e. behave as without a worker. A feature
  that needs caching adds its own explicit branch there. Because a fetch handler exists, Playwright
  `page.route` misses requests of controlled pages — use `test.use({ serviceWorkers: 'block' })`.
- **The shell is session-free:** `offline.shell` runs `withoutMiddleware` (`EncryptCookies`, `StartSession`,
  `ShareErrorsFromSession`, `ValidateCsrfToken`) + `Inertia::flushShared()`, so the cached HTML holds no
  account, workspaces or counters (not even a remember-me sign-in). Never cache a page rendered with the
  session or shared props.
- **Conflicts are per field, three-way** (`FieldMerge`): a field the device changed is written only if the
  server value still equals the device's base (or already equals mine); otherwise `{base, mine, theirs}` →
  409, with the non-conflicting fields of the same mutation applied (`applied`). Untouched fields are never
  written; `updated_at` is informational. "Keep mine" is a new mutation based on *theirs*, so a third edit
  meanwhile is a new conflict, never an overwrite. Reorder has no conflict check. Conflicts are never
  resolved on the server.
- **Idempotent per (user, uuid)** in `offline_mutations`: the row is inserted first inside the transaction
  (a concurrent retry waits on the unique index, then replays the stored answer); same uuid + different
  payload → 422. Only 200 / 409 are stored; 410 / 424 / 403 / 422 wrote nothing. Offline creates are
  referenced by uuid (`target.ref`), resolved only against the same user's rows: not there yet → 424 (retry),
  failed → 410. Deleted *or no longer visible* → 410 either way (no probing). Side effects (watchers,
  notifications) run in `DB::afterCommit`, so a replay tells nobody twice.
- **Appliers load the whole parent chain** (`board.project.workspace`, `taskList.project.workspace`) and answer
  410 when a link is missing or trashed — policies type-hint non-null `Project` / `Workspace`.
- **`validated()` regroups wildcard keys** (`items.*.id` / `items.*.ref` came back out of order): `ksort`
  before relying on the index.
- **Data is cleared on sign-out or another account:** an explicit sign-out (Inertia `before` on
  `POST /logout`, confirm when changes are waiting), turning the setting off, deleting the account, or
  another account signing in on the device deletes `brainitive-offline-<userId>` and the shell cache. An
  *expired* session is not a sign-out (the same person signs in and it syncs). Every read / write checks the
  device owner (`brainitive-offline:user`) and a `storage` listener drops other tabs' state; a sync with a
  `user_id` ≠ the session user gets 401 `wrong_account` and is never applied.
- **Outbox writes count when committed** (IndexedDB `transaction.oncomplete`); actions queue the change
  before touching the local copy. Coalescing never folds into a change already sent (`enqueue` and the
  engine's `takeNext` share one Web Lock across tabs).
- Limits: only what was opened online (My Day, 20 lists, 50 issues); issue description read-only offline;
  Safari evicts IndexedDB after ~7 days unused; Firefox < 126 can't list databases (the `localStorage`
  account list covers clearing).

### Live channels: no content in payloads, publishing never fails a request (v1.44.0, BRAI-151/152)
- **Payloads tell clients what to refetch, never what changed.** A message reaches every socket on the
  channel — including one whose access was revoked < 60 s ago (the server re-checks once a minute). So
  `Live::publish()` refuses any key outside `Live::KEY` (ids, counts, revisions, `*_at`, status / type keys,
  `fields`); clients refetch through the normal policy-checked endpoints. A new key is a conscious change of
  `Live::KEY` + a test. Presence carries id / name / avatar only; signals carry `{}` or a field name.
- **Publishing is after commit, once per request, and never throws.** A rolled-back change publishes nothing;
  messages go out in one POST after the response. After a failed POST publishing **pauses 15 s** (cache
  flag) — so in e2e the live server must be up before anything publishes: `e2e/global-setup.ts` starts it
  **before seeding** (seeding publishes cards / notifications; a refused publish paused live for the first
  journeys). In this sandbox the e2e app's very first publish sometimes still fails (cURL 7): live specs run
  alone may then time out — run them together with other specs.
- **`LIVE_PUBLISH_URL` is the realtime server's own address** (prod `http://127.0.0.1:6201`, dev `:6202`,
  Docker `http://realtime:1234`), never the public URL: the publish endpoint refuses proxied requests
  (`X-Forwarded-*` / `Forwarded` / `X-Real-IP`) and non-loopback peers (`LIVE_PUBLISH_FROM=private` for
  Docker). Without it presence + typing still work and the bell polls every 30 s. Restart the realtime
  service after a deploy that changes `realtime/`.
- **Writes that bypass model events must touch `BoardLive`** (query-builder updates, pivot syncs, mass
  deletes): `BoardLive::itemIds()` / `columnsReordered()` / `itemsLeft()`, or open boards miss the change.
  Inside `ImportScope` nothing is published per record — one `board.refreshed` per board at the end.
- **Echo suppression = `X-Live-Client` + actor.** A tab ignores an event only when `client_id` **and**
  `actor_id` match its own (another member reusing a tab id can't hide changes).
- **Events during a disconnect are lost** (no replay): every subscriber refetches in `onResync`.
- **Tests:** `phpunit.xml` forces `LIVE_ENABLED=false` (a developer's `COLLAB_URL` never publishes from other
  tests). Publishing tests use `Http::fake` + `defer()->invoke()`; avoid `withoutDefer()` for `BoardLive` (it
  defeats the per-request coalescing being tested).
- **e2e realtime ports** (each spec that stops / restarts its server owns a port; the app learns it per
  request from `X-E2E-Collab-Port`, honoured only with `APP_ENV=e2e`): `COLLAB.port` (E2E_PORT + 100)
  live-docs, `LIVE.port` (E2E_PORT + 101) the global live-channel server (opt in with `X-E2E-Live: 1`),
  `COLLAB.port + 3` live whiteboards, `COLLAB.port + 4` live issue descriptions, `COLLAB.port + 5`
  live-recovery (BRAI-345). New live specs pick the next free offset.

### "Live editing unavailable — editing alone" and it didn't recover (v1.48.0, BRAI-345)
**Root causes found in code (fixed):**
- The first connect gave up after **2 socket disconnects or 5 s** and then **destroyed the provider** —
  never retried. A realtime restart (every deploy), a slow access check / document load, a laptop
  waking up was enough. Now: 10 s / 3 attempts / 2 refusals, then a background probe with backoff
  (5 → 60 s, at once on `online` / tab visible) and an automatic switch back when safe.
- Issue descriptions: "Try again" after a failed `items.collab.session` request called `retryProbe`,
  which reset state but **never re-ran the probe effect** (deps unchanged) → stuck on the read-only
  "connecting" view. Now a `probeGeneration` dep.
- "Try again" switched to live even when the single-user save had failed (documents: `flushSave()`
  never rejects) or without saving at all (descriptions) → text written alone could be lost. Now the
  switch waits for a successful save.
- A refused socket reconnected **every second forever** (the provider's backoff restarts once a socket
  had opened) and fetched a session each time → `throttle:60,1` on `*.collab.session` → 429 → more
  failures. Now the token function backs off (1 → 8 s; below the server's 10 s auth deadline).
- Nothing said why: every refusal was a bare 4401 "Unauthorized" with no log line.
- The page-load token was reused for a later first attempt even when expired.

**Diagnosing now:** the notice names the cause; the browser console has `[live editing] …` lines; the
realtime log has `[realtime] refused <document> for user <id>: <reason> — <detail>` (reason
`app-unreachable` / `app-error-<status>` include the internal API URL it called) and `loading … failed`.
The server's new reasons need the realtime service restarted after the deploy.

**Strong infra suspect: the realtime server can't reach the app.** It calls `COLLAB_APP_URL` (default
the public `APP_URL`) for every connect (`/api/internal/collab/access`), document load / store and
live-channel re-check. A firewall or missing hairpin NAT that stops the server from reaching its own
public IP breaks all of them although the browser's WebSocket upgrade works → every connection is
refused (`app-unreachable`), banner "The live editing server can't reach Brainitive". Fix without
touching the firewall: loopback under the public name — in the realtime unit
`Environment=COLLAB_APP_URL=https://127.0.0.1` + `Environment=COLLAB_APP_HOST=www.brainitive.app`
(dev: `dev.brainitive.app`), then `systemctl daemon-reload && systemctl restart <unit>`. `COLLAB_APP_HOST`
becomes the Host header **and the TLS SNI name** (`realtime/src/appFetch.js`, node:https — Node's fetch
drops a Host header), so nginx picks the right `server {}` and the certificate verifies; needs nginx on
127.0.0.1:443 (`listen 443 ssl;` = all addresses). Dev also has **basic auth**: `/api/internal/collab/`
must have `auth_basic off;` (the bearer key is the auth), or every call is a 401 (`app-error-401`).

**Server checks (run on the server; prod port 6201, dev 6202 — never the other apps' ports):**
```bash
ss -ltnp | grep -E ':620[12]\b'                                   # node listens on 127.0.0.1:6201 / 6202
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:6201/   # 200 = realtime process up
systemctl status brainitive-realtime --no-pager                    # dev: systemctl list-units 'brainitive-realtime*'
systemctl show brainitive-realtime -p Environment                  # COLLAB_PORT, COLLAB_APP_URL, COLLAB_APP_HOST
journalctl -u brainitive-realtime -n 200 --no-pager | grep -E 'refused|failed|unreachable'
# WebSocket upgrade through nginx (101 = fine; 502 = process down / wrong port; 200/404 HTML = the
# /collab location is missing and Laravel answered; 401 on dev = basic auth on /collab)
curl -sS -o /dev/null -w '%{http_code}\n' --http1.1 --max-time 5 -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
  -H 'Sec-WebSocket-Version: 13' -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' https://www.brainitive.app/collab
# Can the server reach the app at the public URL? {"message":"Unauthenticated."} (401 from Laravel) = yes;
# 000 / timeout = firewall / hairpin → use the loopback setting above; nginx HTML 401 on dev = basic auth
curl -sS --max-time 10 -w ' %{http_code} %{time_total}s\n' -X POST -H 'Accept: application/json' https://www.brainitive.app/api/internal/collab/access
# The same over loopback (what COLLAB_APP_URL=https://127.0.0.1 + COLLAB_APP_HOST would do)
curl -sS --max-time 10 -w ' %{http_code}\n' --resolve www.brainitive.app:443:127.0.0.1 -X POST -H 'Accept: application/json' https://www.brainitive.app/api/internal/collab/access
# Same secret on both sides (compares hashes, prints no secret)
sudo sed -n 's/^COLLAB_SECRET=//p' /etc/brainitive/realtime.env | sha256sum; sed -n 's/^COLLAB_SECRET=//p' <app>/.env | sha256sum
grep -E '^(APP_URL|COLLAB_URL|LIVE_URL|LIVE_PUBLISH_URL)=' <app>/.env   # COLLAB_URL=wss://<this host>/collab; LIVE_PUBLISH_URL=http://127.0.0.1:6201 (dev 6202)
sudo nginx -T 2>/dev/null | grep -n -A8 'location = /collab'        # proxy_pass 127.0.0.1:6201/6202, Upgrade + Connection headers
curl -sS -o /dev/null -w '%{http_code}\n' -X POST http://127.0.0.1:6201/internal/live/publish   # 401/403 = reachable (LIVE_PUBLISH_URL)
```

### Live whiteboards + live issue descriptions: epochs, saves, side effects (v1.44.0, BRAI-153/151)
- **Any content write outside a live save starts a new epoch.** Whiteboards: `Page::saved` with `content`
  changed without `collabWrite` (single-user / fallback save, version restore, MCP, duplicate) → epoch + 1,
  live browsers get "This whiteboard was replaced … Load latest". Descriptions: `Item::updated` with the
  description changed without `$item->collabWrite` (single-user save, MCP, checkbox toggle in view mode,
  automations) → epoch + 1, live editors reopen on the new text. A fallback save always wins.
- **Live description saves are normal item updates** (`$item->update` + `ItemMentions::notify` with the
  previous text): history, webhooks, automations, smart links, search all run — so `item.updated` webhooks /
  rules fire once per live save (every few seconds while people type). Only the history collapses
  description-only saves of one person within 10 min. `itemDetails` returns `title` + `description` so
  viewers follow via refetch (~2–4 s), not keystroke by keystroke.
- **Whiteboard checkpoints live:** only the 30-min interval + explicit Save / Save & exit (the "someone else
  saved last" rule would create a version per save with two people drawing). Deleted elements stay as
  tombstones until the next epoch. Live images come from `/storage/…` on this site only — with the public
  disk on S3 they appear after a reload.
- Offline Y copies (`brainitive-whiteboards-u…`, `item-<id>`) are per user and cleared on sign-out
  (`clearAllOfflineData` → `forgetLiveWhiteboardCopies`).

### Notification inbox: live merges check the view they were made for (v1.44.0, BRAI-151)
`useNotificationFeed` (`components/notifications/useNotifications.ts`) keys every reload / merge by its
view (`filter|archived`): an answer for another view is dropped, the archive never merges live arrivals, and
a merge while a load is running retries 500 ms later instead of reloading. Before the fix a merge started in
the inbox could land after switching to "Show archived" and replace the archive with inbox rows. Live merges
also wait for read / archive actions in flight (a page older than the action is asked again).

### Web push: expired devices are flagged, delivered ≠ shown (v1.44.0, BRAI-154)
- **404 / 410 from the push service flags the row** (`push_subscriptions.expired_at`) instead of deleting it
  (the package's `ReportHandler` deleted silently; ours is `PushReportHandler`): it stays in the device list
  with the reason, gets no more pushes (`User::routeNotificationForWebPush()`), and is pruned after 30 days.
  Re-registering the same endpoint clears the flag; "Register this device" subscribes fresh.
- **A test that says *delivered* only means the push service accepted it.** If nothing shows, the OS /
  browser hides it (Windows: Chrome not running / "Continue running background apps" off, Focus; macOS:
  System Settings → Notifications; iPhone: Home Screen app only, iOS 16.4+).
- **One client:** `WebPushClient::make()` for real pushes and the test — never build a `WebPush` elsewhere.
  `ChannelManager` keeps the `WebPushChannel` (and its client) once built: tests that change
  `webpush.client_options` between notifications must queue all mock answers up front; queue workers need
  a restart after VAPID changes.
- **e2e:** the local server has a test-only VAPID pair (`e2e/env.ts`) and `WEBPUSH_FAKE` (`FakePushService`,
  `APP_ENV=e2e` only; endpoint `e2e-expired` → 410, `e2e-rejected` → 403). Headless Chromium reports
  notification permission `denied`, so specs stub `Notification` / `PushManager` (`push-devices.spec.ts`).

### Branded email: secured encoding, inlined CSS, logos (v1.44.0, BRAI-155)
- **`Markdown::withSecuredEncoding()` is on** (`BrandedMail::register()`): every `{{ }}` echo in mail templates
  escapes `[ ] < > \`, so user text can't form Markdown links / images / HTML. Never put a Markdown link in a
  line — use `->action()` or `->footerLink()`. Quoted user text goes through `->quote()` (`mail::quote`:
  escaped, `nl2br`, never parsed — a code fence could otherwise close the panel).
- **HTML blocks in mail Markdown end at a blank line:** keep raw HTML (billing message) on lines without
  blank lines (nl2br).
- **CssToInlineStyles drops `@media` rules from the theme:** dark-mode / phone rules live in the layout's
  `<style>` with `!important`, not in `themes/brainitive.css`.
- **`InstanceMailConfig::apply()` rebuilds the mailer:** with the array mailer in tests, messages sent before
  it ran are gone.
- **"Laravel" never reaches a mail:** templates say "Brainitive"; `config('app.name')` only shows as footer
  context when it isn't a default, and `PublicOperator::platformName()` falls back to "Brainitive". Set
  `MAIL_FROM_NAME=Brainitive` in production (env / admin settings).
- **Email logos** (`public/images/email/logo.png`, `logo-dark.png`) must be RGBA PNGs: the first 256-colour
  versions had no tRNS chunk and transparent pixels rendered black. Keep explicit width / height (220 px).

### Notification email digest: window, claim, what never batches (BRAI-429, 2026-11-01)
- **Fixed window per user + workspace:** the first activity email opens it (`due_at = now + interval`, whole
  seconds) and queues one delayed `SendNotificationDigest`; later emails join while `due_at` is in the
  future, anything after opens the next window (even if the old job hasn't run yet). Never extended.
- **Claiming:** `UPDATE … SET claim_token WHERE claim_token IS NULL AND due_at <= now` with a token made in
  the job's constructor — a retry finds what it claimed before, another job can't take it. A cache lock per
  user + workspace serialises senders. Rows are deleted after the mail; a crash in between can resend
  (at-least-once). `failed()` releases the claim, so the lines go out with the next digest; rows older
  than 7 days are pruned. A job that runs early (nothing due) releases itself until the window ends.
- **Sync queue = off:** a "delayed" sync job runs at once, before the window ends, so `MailDigest::enabled()`
  is false there (e2e, dev.brainitive.app, `QUEUE_CONNECTION=sync` self-hosters, plain PHPUnit). Tests that
  exercise it set `queue.default=database` + `Queue::fake()` and call the job's `handle()` after `travel()`.
- **Only `MailDigest::TYPES` batch, and only for classes implementing `DigestibleMail`.** Account / guest /
  billing / helpdesk / SLA / leads / bookings / reviews / reminders / workspace notices stay immediate. A
  notification that can't build a line (no subject / workspace, e.g. a `MentionNotification` without
  `subject`) is mailed at once by the channel — never dropped.
- **Send-time checks:** user exists, not suspended, still in the workspace, email still on for the type's
  category, the subject still exists **in that workspace** and `view` passes (`MailDigest::SUBJECTS` is the
  allow-list of classes loaded from `subject_type`). The bell is never deduped or delayed.

### Legal & privacy: one config, customer pages, no third-party loads (v1.44.0, BRAI-156)
- **Cloud vs self-hosted:** `config/legal.php` is read only through `LegalInfo`. Cloud = `LEGAL_CLOUD` or an
  APP_URL host in `LegalInfo::CLOUD_HOSTS`; the operator's own facts are `CLOUD_DEFAULTS` — never config
  defaults, so a self-hosted install can't show them. Self-hosted: `/legal/dpa`, `/legal/subprocessors`,
  `/refund` 404; `/imprint` 404 until an operator field or `LEGAL_IMPRINT_URL` is set. e2e runs as Cloud
  (`LEGAL_CLOUD=true` in `e2e/env.ts`).
- **Customers' public pages carry `operator`** (`PublicOperator::for($workspace)`, https URLs only, re-checked
  on read). The workspace name is a fallback **only** with `nameFallback: true` (support page / widget / lead
  forms, which always showed the organisation); token links (share links, plans, changelogs, portals, ticket
  links) stay generic so they never reveal internal workspace names. Visitor mails append
  `PublicOperator::mailLine()` (plain, Markdown-safe). A new public page for a workspace's visitors passes
  `operator` and adds its path prefix to `Analytics::EXCLUDED_PREFIXES` (Umami never runs there).
- **Lead consent is proof, not a field:** the server renders the consent text, enforces "required" (422
  `consent`) and stores exactly that text + `consent_at`; `consent: true` without a checkbox stores nothing.
  The lead-form visit id is memory-only (no sessionStorage, § 25 TDDDG) — a reload counts as a new visit.
- **No third-party requests from our pages:** fonts are self-hosted (`resources/fonts/`, @fontsource);
  Excalidraw fonts need `window.EXCALIDRAW_ASSET_PATH` (`app.blade.php` + `excalidraw-editor.blade.php`) —
  without it Excalidraw silently loads them from esm.sh. Embeds render in `ExternalEmbedGate`.
  `LegalPagesTest` greps the sources for known CDN hosts.
- **Self-service account deletion uses `UserDeletion`:** `$user->delete()`'s FK cascades wiped other people's
  projects / boards / items. `ProfileController::destroy` refuses while the user owns a workspace with other
  members, then hands their content in other workspaces to those owners.

## Architectural decisions

### Developer API: personal API keys (v1.52.0)
- **Keys share the `app` guard and `/api/v1`, not Passport:** `brai_` bearers resolve in `ApiKeys::userFromRequest`
  (from `AppTokens::userFromRequest`). `brai_` never collides with device tokens (`bra_` / `brr_`: the 4th character
  differs). Only the sha256 is stored, looked up on a unique index.
- **One declaration per route (`ApiKeyRoutes::MAP`), deny by default.** Route names, not paths, like the TV's
  `clients.*.abilities`. `AuthorizeApiKey` runs before route-model binding, so an out-of-scope id is a 403 without a
  model lookup, and **a place the user can't open is the controller's 404** — the 403 message only ever names
  projects / boards / workspaces the user can see.
- **A deny-only `Gate::before` (`ApiKeyGate`) is deliberate**, not the forbidden "admin bypass" pattern: it returns
  `false` or `null`, never `true`, and only for the key's own user. It is what stops ids in bodies (link target, move to
  sprint, capture destination, meeting subject, timer issue) from leaving the scope or the granted areas.
- **The user's access helpers are key-aware** (`hasWorkspaceAccess`, `hasProjectAccess`, `accessibleProjectIds`,
  `adminProjectIds`, through `ApiKeyAccess::forUser`) so every list built on them is filtered in SQL. Things that read
  `$user->workspaces()` or a project's relations directly need an explicit filter (see ARCHITECTURE). The board level
  isn't in those helpers: lists of issues across boards use `ApiKeyAccess::limitIssues()`.
- **Tests:** the request guard caches the user between requests in a test, and `Authenticate` switches the default
  guard to `app` — use `ForgetsGuardsBetweenRequests` and `shouldUse('web')` before a web call in the same test.
  `ApiKeyAccess::current()` reads the *current* request's attributes, so it's naturally per request.
- **Excluded on purpose:** realtime and live co-editing tokens (an open socket would outlive a revoked key), offline
  sync (its change feed and appliers span every area; re-scoping it was not worth the risk), notifications (titles from
  every workspace), the calendar feed link (a credential), and anything account / session / device / key management.
- **No stored snapshots for keys, ledgers unscoped** (Codex round 6): a key never gets a write-time copy of
  another record (capture `target_location`, work log `item_key` / `item_title`) — only the live record through its
  scope and area, else nothing. Counter / ledger updates triggered by an authorized write (TimeEntry → `items.time_spent`,
  the booking-cancel note on its card) bypass the key's scope (`withoutGlobalScope('api-key')` / `unscoped()`).
- **Area is part of the model scope** (response audit): `ScopedToApiKey` models load only when the key READS their
  area, so any relation of another area is null in a key's answer; stored copies of other-area data (a work log's
  issue title, a capture's target title, a deliverable's doc HTML) are gated with `ApiKeyAccess::reads()`. Derived
  links / reference pruning and sync-queue jobs run in `ApiKeyAccess::unscoped()` — otherwise a key's request would
  prune links it can't see. A new response field from another area: gate it, and `ApiKeySingleAreaSweepTest` checks it.
- **One rule for workspace-level content** (Codex review: bookings): models with the `ScopedToApiKey` trait are
  filtered by `ApiKeyAccess::scopeModel()` during a key's request — issues and work logs by board / project /
  workspace, and WORKSPACE-level models (snippet collections + snippets, bookmark groups + links, booking pages +
  bookings) only for keys over whole workspaces. A new workspace-level model gets the trait and a line in
  `scopeModel` (a trait without a line there matches nothing). `ApiKeyWorkspaceLevelTest` sweeps them with project- and
  board-scoped keys.
- **The new key's secret is never an Inertia prop** (Codex review): create / regenerate answer JSON to an axios
  request (`no-store`); the page keeps it in component state only, so it never lands in history state or the session.
- **Board scope is a global scope, not per-endpoint checks** (Codex re-review: timer, issue by key): during a key's
  request `Item` and `TimeEntry` carry an `api-key` global scope (`ApiKeyAccess::scopeItems` / `scopeTimeEntries`), so
  every Eloquent load of an issue or work log — by id, key, relation, list, aggregate — only sees the key's boards /
  projects / workspaces. `AuthorizeApiKey` calls `ApiKeyAccess::end()` after the controller, so deferred automations
  run unscoped. Raw `DB::table('items')` bypasses it (only `ApiKeyLocator` and the timer check use it, on purpose).
  The timer is checked before show / stop / discard (`TimerController::timerInKeyScope`). `ApiKeyBoardScopeSweepTest`
  walks every issue route with an issue on another board.
- **Responses that mix areas are the trap** (Codex review): Today / the agenda (calendar + bookings + issues + to-dos),
  smart links and related content (issues, docs, tickets, plans by the user's project membership), insights / health.
  Each part needs its own area check (`ApiKeyAccess::readable`, `ApiKeyGate::allows($key, 'view', [$model])`), and a
  source the key can't read is not even queried. A new aggregate endpoint: declare all its areas (`areas` in
  `ApiKeyRoutes`) or filter per part.
- **The create / revoke-all race** (Codex review): keys store `credential_generation` = `users.app_auth_generation`
  (the counter SignOutEverywhere bumps, shared with app sign-ins). Create / regenerate read it when the request starts,
  then lock the user row and refuse with 409 if it moved; auth treats a key with an older generation as revoked.
- **Password change, reset, suspension revoke every key** (`SignOutEverywhere`): a key created with a stolen session
  must not survive the victim's password change. Creation and regeneration email the user.

### Cloud plan limits: traps (v1.46.0, BRAI-160)
- **Package binding wins through `singletonIf`:** package providers register before `bootstrap/providers.php`, so
  `EntitlementsServiceProvider` must never use `singleton()` for `Entitlements`. With brainitive/cloud installed,
  `EntitlementsFoundationTest::test_self_hosted_is_unlimited…` fails by design (`CLOUD_ENTITLEMENTS=false` turns
  the package binding off).
- **Callers check the member limit, not `Workspace::addUser`:** creating your own workspace (owner = first member)
  stays exempt. Accepting an invitation checks with `adding = 0` (the open invitation already counts). Sign-up
  acceptance (`acceptPendingForUser`) skips a full workspace instead of failing registration.
- **Content size is `pg_column_size` (compressed / TOAST) over a fixed table list** — add a new user-content table
  to `WorkspaceUsageMeter::CONTENT` **and** call `ensureContentRoom` in its shared create path (see "Plan limits
  cover everything the meter counts"). 0 on SQLite. Files: see the same entry.
- **Pruning never deletes:** before `enforced()`, during grace, the newest version, the `current_version`, or a
  `client_deliverables.page_version_id`. A new feature that points at a version must be added to `VersionPruner`.
  `Page::versions()` / `Plan::versions()` are ordered `version desc` — use `reorder()` in queries.
- **fetch() doesn't hit the axios 402 interceptor:** call `openIfLimitReached(await res.json())` (editor image
  upload, icon uploads do). New upload routes outside `workspaces/{workspace}` need the `file.room` middleware.
- **MCP tools must catch `LimitReached`** and return `Response::error(message)` — an exception there is a 500.
- **e2e:** limits apply only to slugs starting with `plan-limit-`; never set `ENTITLEMENTS_FREE_WORKSPACES_PER_OWNER`
  in e2e (the shared owner creates hundreds of workspaces). Several upload endpoints answer 302 even to JSON — assert
  on the session in PHPUnit.

### Plan limits cover everything the meter counts (v1.49.0, Codex web review B / C / D)
**Policy (the owner's decision, 2026-11-02):** what `WorkspaceUsageMeter` counts is what `LimitGate` checks, on
every surface (web, App API + sync, MCP, CLI, browser extension) — checked in the shared service / model, never only
in one controller.
- **Content (`ensureContentRoom`, at or over the limit → refused):** creating anything in `WorkspaceUsageMeter::CONTENT`
  — pages, issues, comments, task lists, tasks, snippets, bookmark items, tickets and agent replies, leads, plans,
  releases, meetings, health reports, client deliverables, doc reviews and review comments. A new metered table
  needs its create path checked too (`ContentLimitEverywhereTest`).
- **Edits:** one that makes content bigger is refused at the limit, one that keeps or shrinks the size always passes
  (people can clean up). `LimitGate::ensureContentGrowth`; models with the `GuardsContentGrowth` trait (Item,
  TaskListItem, Snippet, Ticket, Comment, BookmarkItem) check it in `updating`; pages in `Page::saveDraft` /
  `publishChanges`. Live co-editing saves (`saveDraft(…, live: true)`) are not refused — the text stays in the shared
  document; publishing it is checked.
- **Public forms** (helpdesk widget tickets and replies, lead forms incl. the inbound API, feedback portals): 422
  `{message: "This form can't accept submissions right now.", errors: {form: […]}, limit_reached: true}` — never the
  plan, usage or a 500. `PublicContentRoom` tells the workspace admins once per workspace and day (in-app
  `plan_limit_reached`, category workspace; no extra emails beyond the user's own channel settings). Inbound
  helpdesk **mail** is still accepted (a refused mail would be lost).
- **Surfaces:** web → `limit_reached` flash / 402 JSON; App API → 402 `limit_reached`; sync (App API and web
  `/offline/sync`) → that change 402 `limit_reached`, nothing stored, retried later; MCP → a tool error with the
  message (`guard()` / explicit catch); CLI and extension → the 402 JSON message.
- **Files (`reserveFiles`):** every user-controlled stored file reserves its bytes atomically before it is kept and
  releases them when deleted or superseded. Files without a size column go through `WorkspaceFiles::store` and are
  recorded in `editor_uploads` (`kind`: logos, headers, bookmark icons / files, project and item-type icons,
  lead-form images, whiteboard previews, `temp`); attachments and ticket attachments reserve in a model hook
  (`ReservesFileStorage`). Whiteboard previews are not deleted when superseded (versions show them). Temporary icons
  are pruned after a day (`files:prune-temp`, daily 02:40). Files from before v1.49.0: `files:backfill-usage`
  (dry run; `--force`). Profile photos are per user, not per workspace, and don't count.
- **Maximum lengths (`App\Support\Validation\ContentLimits`, one place for all surfaces):** bodies (issue
  descriptions, snippets, task notes) 1 000 000 characters; page bodies 10 MB (the live editor's existing limit);
  legacy whiteboard scenes 50 MB; comments 100 000; ticket descriptions 200 000, replies 50 000; helpdesk field
  options ≤ 200 × 255; reorder requests ≤ 2 000 ids; titles keep the web's limits. Task descriptions accept only the
  editor's formats (`EditorDocument`: `{type: lexical, html}` or a TipTap doc with known nodes, depth ≤ 50) — never
  arbitrary JSON.

### MCP needs `mcp:use` — the legacy CLI allowance ends (v1.49.0, Codex review 13)
`EnsureMcpScope` on `/mcp`: tokens with `mcp:use` or `*` pass; MCP connectors get `mcp:use` by default
(`Passport::defaultScopes`); new CLI / Copilot tokens (`/api/cli/login`, `mcp:token`) are issued with
`['cli', 'mcp:use']`. Every other scope-less token gets 403, except the CLI's **legacy** scope-less personal access
tokens (name `brainitive-cli`), logged at info once per token and day ("MCP used with a legacy scope-less CLI
token"). **Enforcement plan:** CLI tokens are personal access tokens (1-year lifetime, `personalAccessTokensExpireIn`),
not the 60-day OAuth refresh tokens. (1) Watch the log; after 60 days without that line, or (2) at the latest one
year after the v1.49.0 deploy, delete the legacy branch in `EnsureMcpScope` (and the McpScopeTest case). Users who
still hold one sign in again (`brainitive login`). Before `/mcp`'s auth, `GuardMcpEndpoint` limits unauthenticated
attempts per IP (60 / min of 401s, then 429; signed-in calls never count) and refuses bodies over 12 MB (413).

### Licence: Business Source License 1.1 instead of AGPL-3.0 (v1.46.0, 2026-10-30)
- **Why:** the AGPL let anyone resell Brainitive as a hosted service and let big companies self-host for
  free. BSL 1.1 (MariaDB's template, as Outline uses) with our Additional Use Grant: production use is free
  under €2M annual revenue (group counted together) and always for personal / non-profit / education;
  agencies may run it for a client (client's revenue counts); a competing **Hosted Service** needs a
  commercial licence. Each version becomes AGPL-3.0 four years after release (BSL requires a
  GPL-compatible Change Licence). Plan: [`tasks/chore-relicense-bsl.md`](./tasks/chore-relicense-bsl.md).
- **Only the template's Parameters block may change** — the BSL covenants forbid editing the Terms. The
  grant, Change Date and Change Licence live there.
- **v1.14.0–v1.45.3 stay AGPL-3.0 forever** (a licence can't be withdrawn from copies already released);
  the README, docs and LICENSE say so.
- **Relicensing was possible because every commit is the maintainer's** (plus bots / AI agents) and the
  CLA allows any licence. Re-check `git shortlog -sne` + signed CLAs before any future licence change.
- **We still say "open source"** (not an OSI term; Outline does the same under BSL) but never "OSI
  approved", and the exact terms are in README / docs / Terms. The grant and CLA still need a lawyer.

### Public docs: VitePress in the same repo, not in the app (2026-10-28)
docs.brainitive.app is a static VitePress site in `docs-site/` (own `package.json`, not part of the
app build). **Why:** static HTML ranks well (the app is a client-rendered Inertia SPA without SSR or
a sitemap), docs change in the same PR as the code they describe, and docs-only pushes skip the
app pipeline (`docs-only.yml`) while `docs.yml` publishes them on their own. A separate repo or a
docs SaaS was rejected (drift / lock-in); "public project docs" inside Brainitive may come later as
a customer feature. The app links it via `@/lib/docs` (account menu, help window, command palette,
homepage). Gotchas: `cleanUrls` needs nginx `try_files $uri $uri.html $uri/`; a `[x](./page)` to a
page that doesn't exist fails the build; never put Cloud server details (IPs, paths, other apps'
ports) or real client IDs in the docs.

### Inline validation over FormRequest classes
Controllers use inline `$request->validate([...])` rather than dedicated FormRequest
classes (only `ProfileUpdateRequest` exists). **Why:** keeps validation co-located with the
single action that uses it; the app has no shared/reused validation rule sets that would
justify the extra classes.

### `$fillable` everywhere, never `$guarded`
Every model declares an explicit `$fillable`. **Why:** explicit allow-lists are safer than
`$guarded = []` and make the writable surface of each model obvious at a glance.

### slug vs uuid route binding
Workspace/Project/Board bind by `slug` (human-friendly, shareable URLs); Page/Bookmark bind
by `uuid` (titles change often and aren't unique enough for stable URLs).

### MCP server & auth — Passport, not Sanctum
A remote MCP server (`app/Mcp/Servers/BrainitiveServer`, route `/mcp` in `routes/ai.php`)
exposes Brainitive to ChatGPT/Claude connectors over OAuth 2.1. Token auth migrated from
**Sanctum to Passport** — Sanctum is still in `composer.json` but Passport issues the bearer
tokens for both MCP and the CLI API (`routes/api.php`). Token TTLs are set in
`AppServiceProvider::boot()`. (See git history under `feat/mcp-server`.)

### Policies are explicitly registered (not auto-discovered)
`AppServiceProvider::boot()` calls `Gate::policy(Model::class, Policy::class)` for each
policy. A new policy that you forget to register there **silently does nothing**. Note
`SnippetPolicy` guards `SnippetCollection`.

### MCP tool visibility — pagination
`BrainitiveServer` sets `defaultPaginationLength`/`maxPaginationLength` to 200 on purpose:
some clients (ChatGPT connectors) ignore `nextCursor`, so a tool on page 2 would look
"missing." Keep these above the tool count when adding tools.

---

### Admin insights: aggregates per tab, never per project (BRAI-105, 2026-10-24)
- **Same counting as project health.** Issue = live issue/subtask on a live board; done = `completed_at` or
  a done column; overdue = open and due before the viewer's today. The SQL lives once in
  `Support/Insights/InsightsQueries` — change a definition there and in `HealthMetrics` together.
- **No `HealthMetrics` per project.** It runs ~5 queries per project; Insights → Projects groups the same
  numbers by `boards.project_id` in one query, and "health" is the latest saved report's status (a person's
  choice; the app never computes one). Every tab has a fixed query count, asserted in `InsightsTest`
  (overview 8, team 6, projects 4, helpdesk 7, usage 6). No cache.
- **Ranges are local days.** `from`/`to` are the viewer's dates; SQL compares `[startUtc, endUtc)`. Weekly
  buckets group by the local day (`at time zone` on Postgres; UTC date elsewhere) and **`group by 1`**:
  Postgres treats the select's and the group by's `?` as different expressions and refuses the query.
- **Definitions that may surprise:** completion rate = share of the issues *created* in the range that are
  done now (bounded 0–100 %); median cycle time = median `completed_at − created_at` of the issues *completed*
  in the range; storage counts files of soft-deleted issues/tickets (still on disk); the lead funnel only
  reaches back 90 days (`lead_form_events` are pruned).
- **e2e numbers are per project.** The shared e2e workspace grows with every parallel spec, so
  `insights.spec.ts` picks its own new project in the filter before asserting numbers.

## Known issues / watch-outs

_(Add as discovered — e.g. flaky tests, N+1 hotspots, third-party quirks.)_

- **Document page: never `scrollIntoView()` something inside the document's scroll area while it
  scrolls.** The contents list is sticky *inside* that area; `scrollIntoView()` on one of its
  entries starts a second smooth scroll on the same container and cancels the jump under way.
  Scroll the list's own box (`[data-toc-scroll]`) by `scrollTop`.
- **PDF export window: fonts must be inlined.** The window is filled with `document.write()`; a
  `@font-face` with a URL there stays "loading" for good in Chrome, so `document.fonts.ready` never
  resolves (the print step waited on it and never ran). `exportFontFaces()` inlines the loaded Inter
  subsets as data URLs, and the print script waits at most 2 s.
- **Pages are addressed by `uuid`, never by `id`.** `route('pages.show', […, page.uuid])`. A link
  built with the id (`/pages/80`) was a 500 on PostgreSQL ("invalid input syntax for type uuid"):
  the workspace home did that until v1.55.0. The `page` route binding now answers 404 for anything
  that is not a UUID, and every query that lists pages for links must select `uuid`
  (`tests/Feature/Pages/PageAddressTest.php`, e2e `workspace-home.spec.ts`).
- **`prose` does nothing here.** `@tailwindcss/typography` is not installed, so
  `className="prose prose-sm"` on saved HTML leaves it unstyled (Tailwind's reset even removes list
  bullets and table lines). To show rich text without an editor use `COMMENT_BODY`
  (`components/item/ItemDetail.tsx`) or `rich-html`.
- **GitHub blocks `pull_request_target` on public repositories (since 2026-12-02).** A workflow with
  that trigger ends in `startup_failure` ("likely failed because of a workflow file issue") unless a
  repository Actions policy allows it. Ours: Settings → Actions → Policies, "CLA check may run on
  pull_request_target", limited to `.github/workflows/cla.yml`. The rule lists the *allowed* events
  for the targeted workflow, so it names `issue_comment` too. A failed start cannot be re-run; the
  next pull request shows whether it works.
- **A header whose height depends on a status text moves everything below it.** The plan page's save
  status ("Unsaved changes" / "Saving…" / "Saved just now") had its text's width, the buttons beside
  it wrapped with it, and the Gantt chart jumped by a row during every save (v1.55.1,
  `plan-header.spec.ts`). Give a changing label a fixed slot.
- **e2e: the seeded owner is one account for all workers.** Anything a journey saves on the user
  (time zone, preferences) can be overwritten by a page another worker opens. Either repeat
  save-and-read-back until it holds (`toPass`), or use an account of the journey's own.
- **e2e on dev differs from CI in three ways that have bitten:** the instance name ("Brainitive
  Dev"), the realtime server is running (editors become editable only once connected: click the
  `[contenteditable="true"]` element and wait for focus before typing), and nginx may answer for a
  deleted file a little longer.
- **Nightly e2e (Firefox / WebKit) — what broke it from v1.54.0 to v1.55.0.** New journeys only run
  in Chromium before a merge, so a journey that cannot work in another engine turns the nightly red
  for good. Two did: `timezone-sync.spec.ts` starts the browser with `Asia/Calcutta`, which Firefox
  refuses ("Invalid timezone ID") — skipped there; and focus mode left on `mousemove` only when
  `movementX / movementY` were non-zero, which WebKit reports as 0 — it compares pointer positions
  now. When you add a journey that depends on browser behaviour, run it once with
  `--project=firefox` and `--project=webkit` (`npx playwright install firefox webkit`).
- **A redirect after PUT / DELETE keeps the method in the browser.** Our form endpoints answer
  `redirect()->back()` (302). Inertia turns that into a 303 for its own requests; a plain axios /
  fetch call follows the 302 with the *same* PUT or DELETE and lands on a 405 ("Could not rename…").
  PHPUnit does not show this (it does not follow redirects). For a non-Inertia call to such an
  endpoint use `fetch(url, { redirect: 'manual' })` and treat `response.type === 'opaqueredirect'`
  as success (`components/sidebar/ContentItemMenu.tsx` `send()`), or give the endpoint a JSON answer.
- **Sidebar: a bare `group-hover:` matches the whole sidebar.** shadcn's `Sidebar` root carries the
  unnamed `group` class, so `opacity-0 group-hover:opacity-100` on anything inside shows it as soon
  as the pointer is anywhere over the sidebar — every row's ⋯ / + at once. Rows use the named
  `group/row` (`components/sidebar/rows.tsx`) and `group-hover/row:`; the pin uses `group/pin`.
- **Sidebar e2e contracts:** in a `[data-page-row]` the **first button is the expand / collapse
  toggle** (`page-move.spec.ts` `expand()`), so row actions come after it; a pinned row's link text
  ends with the item's name (its icon is inside the link); group headers are buttons named exactly
  `Boards`, `Pages`, … (the chevron is `aria-hidden`).
- Lexical/Tiptap/Editor.js all store content as JSON in a `content` column. When adding a
  feature that reads page content, check which editor produced it before parsing.
- **Scrum boards hide everything outside the active sprint.** If a Scrum board "looks
  empty", there's no running sprint — issues live in the backlog. Kanban boards ignore
  `sprint_id` completely.
- **Completed sprints keep their own burndown** (`sprints.burndown`), because open issues
  move to the next sprint on completion and a live recomputation would change history.
- **`activity_logs` spans all workspaces.** Anything listing a user's activity must scope it
  (e.g. `memberProfile` limits it to items of the current workspace's projects).
- **Board payload is slim on purpose.** Cards don't carry `comments` / `attachments` any
  more — read `comments_count` / `attachments_count`, and fetch details from
  `boards.items.details`. The card badge used `comments_count` before it was ever loaded,
  so it never showed.
- **Eloquent relations serialize in snake_case.** `$page->load('lastEditor')` reaches React
  as `page.last_editor`, not `page.lastEditor` (the old page header read `lastEditor` and
  never showed a name). Same for `draftEditor` → `draft_editor`.
- **Published page = two states.** `content`/`name`/`icon` are what readers see;
  `draft_*` is the shared unpublished draft. `updated_at` moves on every autosave, so for
  "last changed" on a published page use the newest `page_versions.created_at`
  (`last_published_at` prop), not `updated_at`.
- **Whiteboard (Excalidraw) pages bypass the draft.** `saveExcalidraw` writes the live
  `content` directly (via `Page::saveWhiteboard`), guarded by `edit_revision`; only document
  pages have draft/publish separation. Whiteboard versions store the full scene incl.
  embedded image `files` (data URLs) — big boards make big `page_versions` rows.
- **Issue cards keep their element id when redrawn.** `replaceWithCards` in
  `excalidraw-build/src/main.jsx` swaps the card with `regenerateIds: false` and copies the
  arrow bindings, so connectors stay attached. A new card id would orphan the arrows.
- **Tests that send real notifications fail without GMP/BCMath** — `minishlink/web-push`
  raises an `ErrorException` warning. Use `Notification::fake()` in feature tests.
- **Repo-wide `pint --test` is red on untouched legacy files** (old migrations,
  notifications, BoardController…). Gate your change with `pint --dirty`; clean up legacy
  files in a dedicated chore branch.
- **Plan chart layout = one scroll container.** The grid is `position: sticky; left: 0` inside
  the same scroller as the timeline, so both scroll together. Anything drawn on the grid
  must be **opaque** (row tints are painted as `background-image` over `bg-background`),
  otherwise bars scrolled under the grid shine through.
- **Plan chart window listeners** are stable wrappers that call the latest handlers through a
  ref; adding/removing a per-render function leaks listeners after the gesture.
- **Playwright `page.mouse.click` ignores `modifiers`** — hold Shift with `keyboard.down` when
  testing multi-select in the harness.
- **`npm run build:widget` used to copy `public/` into `public/js/`** (no `publicDir: false`), which is why favicons, `.htaccess`, `hot` and logos are tracked under `public/js/`. Fixed in `vite.widget.config.js`; the old copies are left in place until someone checks the server doesn't rely on them.
- **Docker image: never print PHP errors into responses.** With `display_errors` on, a
  warning before the headers turns every 404/500 into a 200. `docker/php.ini` sets
  `display_errors = Off` and logs to stderr.
- **There is no automatic first admin.** Instance admins are made with
  `php artisan make:instance-admin <email>` (also in the self-hosting guide).
- **The app version is the newest `CHANGELOG` entry in `HelpModal.tsx` — for the backend too (BRAI-433).**
  `App\Support\AppVersion` parses it at runtime (the file is in the Docker image and every checkout), so the
  release workflow, the update check and project exports can't disagree. Don't add a `VERSION` file or an
  `APP_VERSION` env; `config('app.version')` is only a runtime override for tests. Keep `version: 'vX.Y.Z'` as the
  version key of the first entry (the release script needs it as well).
- **Update check (BRAI-433): pages never call GitHub.** Only the daily `brainitive:check-update` does; pages read
  `instance_settings.settings.update_check`. Off on Brainitive Cloud / dev by default (`LegalInfo::isCloud()`);
  `BRAINITIVE_UPDATE_CHECK` forces it. PHPUnit forces it off (phpunit.xml); e2e forces it on (e2e runs as Cloud) but
  the e2e server refuses to fetch — specs record a release with `brainitive:check-update --fake-latest=X.Y.Z`
  (APP_ENV=e2e only) and `--clear` afterwards. In tests, `Http::fake` stubs stack (the first match wins) — fake once
  with a closure when a test needs several answers.
- **Cloud is free during early access; the prices are planned, not live.** There is no
  billing and no plan-limit enforcement in the code, and the homepage, Terms and Refund
  policy all say so. Don't add copy that implies payment is taken until billing ships. Building billing needs a new dependency (e.g. Cashier) and must
  stay off for self-hosted instances.

- **~66 feature tests fail with `RouteNotFoundException`?** A stale local route cache
  (`bootstrap/cache/routes-v7.php`, git-ignored) hides routes added since it was built. Run
  `php artisan route:clear` before `php artisan test`. Same for "Class … not found" at boot:
  `vendor/` is behind `composer.lock` — run `composer install`.
- **npm `overrides` patch Excalidraw's pinned dependencies.** `@excalidraw/excalidraw`
  0.18 pins exact old `nanoid`, `sass` and (via mermaid/chevrotain) `lodash-es` versions
  with known advisories. Root `package.json` **and** `excalidraw-build/package.json` force
  patched versions (`nanoid` 3.x → ≥3.3.20, 4.x → 5.x — only the named `nanoid()` export is
  used). `katex` is forced to the root's direct `^0.18` (`"$katex"`; mermaid still asks for
  0.16) and `postcss-selector-parser` to 7.x under Tailwind 3 (built CSS is byte-identical).
  Drop the overrides once upstream ships patched pins. Changing `excalidraw-build` deps
  means rebuilding and committing `public/js/excalidraw-dist/`.
- **`braces` (GHSA-vfj7-8cjw-p6xm) has no fixed release.** Every version is flagged; it only
  comes in through Tailwind 3's build-time globbing (chokidar / micromatch / fast-glob) over
  our own `tailwind.config.js` patterns, so it isn't reachable from user input. It goes away
  with the Tailwind 4 migration (Tailwind 4 doesn't use it).
- **Tiptap is not in the shipped app.** `components/editor/PageEditor.tsx` (+
  `SlashCommands`, `TableOfContents`, `extensions/Callout`) is the only Tiptap consumer and
  nothing imports it — pages use Lexical. The `@tiptap/*` packages are removal candidates.
- **`excalidraw-build/node_modules` used to be committed** (`.gitignore` had `/node_modules`,
  root only). Now `node_modules/` is ignored everywhere; run `npm install` in
  `excalidraw-build/` before rebuilding the whiteboard bundle.
- **Instance admins don't see content (since v1.15.0).** The old `Gate::before()` bypass and
  every `isInstanceAdmin()` branch in content queries were removed on purpose. Admin tooling
  goes in `/admin` and shows metadata only.
- **Deleting a user cascades far.** `created_by` on projects, boards, items, task lists,
  task list items, helpdesks, snippet collections and snippets is `cascadeOnDelete`, and so
  is `workspaces.owner_id`. A plain `$user->delete()` wipes content in *other* people's
  workspaces. Use `App\Support\Admin\UserDeletion` (reassigns to the workspace owner, keeps
  other people's comment replies). The self-service delete in `ProfileController` still
  calls `$user->delete()` directly.
- **Workspaces / projects / boards / items are soft-deleted.** Count them through Eloquent
  (`Workspace::count()`, relations) — `DB::table(...)->count()` includes trashed rows.
- **Admin SMTP is applied lazily, never at boot.** `config:cache` boots the app, so applying
  it in `boot()` would write the SMTP password into `bootstrap/cache/config.php`.
  `InstanceMailConfig::apply()` runs on `mail.manager` resolve and before each queued job.
- **`InstanceSettings::current()` is memoised per request** and flushed in
  `AppServiceProvider::boot()`, on save and per queued job — call `flushCache()` in tests
  after changing settings out of band.
- **Don't name page props after shared Inertia props.** A page prop called `workspaces`
  replaces the shared sidebar `workspaces` array and crashes `AppLayout` (`t.map is not a
  function`). The admin workspace list is `managedWorkspaces` for that reason.
- **`require_email_verification` defaults to true.** It was seeded `false` but never
  enforced; a migration sets existing rows to `true` and the seeder now writes `true`, so
  verification keeps being required until an admin turns it off.
- **Browser-extension tokens are `capture`-scoped and kept off read APIs.** Every Passport
  token passes `auth:api`, so scopes are the only thing separating the extension from MCP.
  `RejectCaptureTokens` (on `/mcp` and `/api/cli`) rejects tokens that can `capture` but not
  `mcp:use`. Old MCP tokens without scopes still work there (an empty scope list can't
  `capture`). Add the middleware to any new endpoint that returns content.
- **The `bookmark` route parameter has an explicit slug binding** (`AppServiceProvider`), which
  overrides `{bookmark:id}`. The extension route uses `{bookmarkGroup:id}` for that reason.
- **`ProjectIssues::create()` loads a slim `board` relation** (no `project_id`).
  `ResourceLocator::locate()` then falls back to `url('/')`: set the full board first
  (`$item->setRelation('board', $board)`).
- **Extension OAuth redirect URIs are per browser and per install.** Chrome/Edge use
  `https://<extension-id>.chromiumapp.org/`, Firefox `https://<uuid>.extensions.allizom.org/`.
  The extension registers one Passport client per server and re-registers when the redirect
  changes, so `oauth_clients` gains a "Brainitive for Chrome/Edge/Firefox" row per install.
  This is expected.
- **Testing the extension in Chrome 137+:** branded Chrome ignores `--load-extension`. Load the
  unpacked build over the DevTools pipe (`--remote-debugging-pipe
  --enable-unsafe-extension-debugging`, CDP `Extensions.loadUnpacked`), then connect Playwright
  over `--remote-debugging-port`. Automation gets no `activeTab` grant, so add `<all_urls>` to
  a *test copy* of the manifest for screenshots. Don't add it to the shipped manifest.
- **Passport keys in tests:** `storage/*.key` is gitignored, so token-guard tests generate a
  throwaway key pair into `passport.private_key` / `public_key` (see `ExtensionApiTest`).
- **Uploads: never store the client's file name or extension.** The public disk is served
  from `/storage`. FrankenPHP (and a typical nginx `location ~ \.php$`) *executes*
  `*.php` there, and browsers render HTML/SVG on our origin. Use `App\Support\Uploads`:
  `name()` for attachments (harmless extensions kept, active ones become `.bin`),
  `imageName()` / `imageExtension()` for images (extension from the content). Keep the
  client name only as display text (`Uploads::displayName()`). `docker/Caddyfile` adds a
  404 for PHP under `/storage` plus a sandbox CSP for markup as a second layer;
  `php artisan uploads:audit` finds old risky files.
- **Rich HTML from other people is sanitized twice.** Ticket descriptions and replies go
  through `App\Support\SafeHtml` (symfony/html-sanitizer) in the model accessors (on write
  *and* read, so old rows are covered). Every React `dangerouslySetInnerHTML` uses
  `safeHtmlProp()` from `resources/js/lib/sanitize.ts` (DOMPurify). To get plain text from
  HTML, use `DOMParser`, never `div.innerHTML` (that fires `<img onerror>`).
- **Public ticket links use per-ticket tokens.** `Ticket::publicAccessToken()` is an HMAC of
  the ticket UUID with `APP_KEY`: it opens one ticket and never rotates. Contacts are
  global (matched by email across workspaces), so anything contact-wide is open to anyone
  who types that email into a public form. Rotating `APP_KEY` invalidates every ticket link.
- **Server-side requests to user URLs go through `App\Support\OutboundUrl::options()`**:
  http(s) only, public IPs only (`FILTER_FLAG_GLOBAL_RANGE`), no redirects (follow by hand and
  re-check each hop), and the connection is pinned to the checked IP (`CURLOPT_RESOLVE`).
- **Foreign ids in requests must be scoped to the parent.** `exists:board_columns,id` accepts
  any workspace's column; use `Rule::exists(...)->where('board_id', …)`. For ids that only
  get *displayed* (issue links), check the user can `view` the target.
- **`scopeBindings()` guesses the child relation from the parameter name.**
  `{item}/links/{link}` called `Item::links()`, which doesn't exist, so unlinking issues
  returned 500. Use `->withoutScopedBindings()` plus an ownership check in the controller, or
  add the relation. The CLI API group is scoped (`{taskList}/items/{item}`).
- **Default (global) item types are shared by every workspace.** Projects switch them off
  in `projects.settings.disabled_item_types` (`Project::disabledItemTypeIds()`, honoured by
  `ItemType::forProject`). Projects never edit the global row. A project's own types are switched
  off on their row (`is_active`); `forProject` leaves both out (since BRAI-430). Go through
  `ItemType::setEnabledFor()` instead of writing either by hand.
  - Switched-off types are only hidden from pickers and refused by validation. Cards that already
    have one keep it and show it (`item.item_type` is loaded per card, not looked up in the list).
    Edits accept it through `ItemType::selectableIdsFor($project, $item->item_type_id)`. The issue
    panel lists it disabled, as "(turned off)", and the type swimlanes give it its own lane.
  - A new issue without a type gets `ItemType::defaultIdFor($project)`, never
    `ItemType::where('is_default', true)`: the project may have switched Task off. With every type
    off it gets none (`item_type_id` is nullable). There is no "no enabled types → all types"
    fallback any more.
  - Default types switched off on the shared row (older versions did that instance-wide) show as
    "Off instance-wide" without a toggle: a project can't switch them back on.
- **`Collection::each()` stops at the first callback that returns `false`.** An arrow fn returns
  its expression, so `->each(fn ($t) => $t->is_active = …)` ended the loop at the first switched-off
  type. The project settings page then showed every later switched-off type as on, which made
  turning off a second type look broken (BRAI-430 / GitHub #133). Use `map()`, or a closure with
  a body, for side effects.
- **Feature tests don't catch a missing Inertia page.** `withoutVite()` skips the manifest,
  so `Inertia::render('Tickets/Show')` passed tests while production returned 500 (the file
  never existed). For a new render, assert `assertInertia(fn ($p) => $p->component(...))` and
  that the file exists. Ticket links (`tickets.show`) render `Helpdesks/Show` with
  `openTicketId`; there is no separate ticket page.
- **All tests run on PostgreSQL** (since BRAI-96), like production:
  - PHPUnit uses the database `brainitive_test`, forced in phpunit.xml, so tests never touch
    `devdb`. Create it once with `createdb -O <your .env DB user> brainitive_test`.
  - e2e uses `brainitive_e2e_<port>`.
  - There is no SQLite test run; SQLite stays only as the zero-config default for self-hosted
    installs.
  - Many parallel local e2e servers can exhaust loopback ports ("Can't assign requested
    address"). `DB_HOST=/tmp` (the Unix socket) avoids that for PHPUnit.

  Traps the Postgres runs caught:
  - **`where(col, 'like', …)` is case-sensitive on Postgres.** Use `whereLike` / `orWhereLike`
    (`ilike` on pgsql). Search must not depend on case.
  - **A caught unique violation aborts the surrounding Postgres transaction**, including the
    test's RefreshDatabase transaction. Use `createOrFirst` / `firstOrCreate` (savepoint) or
    wrap the insert in `DB::transaction`, rather than catching
    `UniqueConstraintViolationException` and querying on.
  - **Sequences don't restart between tests** (rollback keeps them), so never hard-code ids
    like `=== 4`. Keep the created model's id.
- **Notification payloads are rendered in one place.** `describeNotification()` in
  `components/NotificationMessage.tsx` turns a payload into a row. The bell and the page used to fall
  back to "{actor} moved {item_key}", so ticket notifications (`ticket_*`, with no `item_*` keys)
  showed as "moved". Since BRAI-102, unknown types render from the payload contract keys (`title`,
  `body`, `url`, `actor_*`, `project_name`, `subject_key`): give new types those keys instead of a
  frontend case. Old rows keep their old keys forever (they are only pruned after 180 days).
- **Notifications inbox invariants (BRAI-102).** An archived notification is always read (archive
  sets `read_at`; "mark unread" clears `archived_at` too), so the shared `unreadNotificationsCount`
  and `unreadNotifications()` never need an `archived_at` filter. Filtering by category reads
  `data->type` from the `text` column (`data::jsonb ->> 'type'` on Postgres, `json_extract` on
  SQLite — `NotificationController::whereDataType`). `NotificationCatalog::category()` throws on
  unknown types; listing code uses `TYPES[$type] ?? null` instead. Only the bell owns the tab-title
  badge (`useUnreadCount({ manageTitle: true })`): two owners rewrite each other's title forever
  through the MutationObserver and crash the tab.
- **Tailwind only scans `.tsx` files** (`tailwind.config.js` content). Class names that live in a
  `.ts` file (a style map, a constants file) are never generated — that's why
  `components/notifications/categories.tsx` is a `.tsx`.
- **One folder, lowercase: `resources/js/components/` (v1.40.1).** git used to track the old Breeze
  files under `Components/` and everything else under `components/`. A fresh clone on macOS (case-
  insensitive) merged both into one folder named `Components`, and a **Docker build from that Mac
  checkout** failed with hundreds of `Cannot find module '@/components/…'` (Linux is case-sensitive;
  CI never saw it because a Linux checkout keeps both). Now git tracks only `components/`, imports use
  `@/components/…`, the Dockerfile renames a `Components` folder before `npm run build`, and
  `ImportPathCaseTest` fails if two tracked folders differ only in case.
  - An existing Mac checkout keeps its on-disk name `Components` (git doesn't rename folders on a
    case-insensitive disk). That's harmless locally; to match git:
    `mv resources/js/Components resources/js/components_ && mv resources/js/components_ resources/js/components`.
  - Adding files: stage **one explicit lowercase path** and check `git ls-files`. A file in a new
    sub-folder can still land as `Components/…` on a Mac whose folder is named `Components`; fix with
    `git rm --cached <Components path>` + `git update-index --add --cacheinfo 100644,$(git hash-object -w <file>),resources/js/components/…`.
    Never combine `core.ignorecase=false` with `add -A` / `add .` (stages the whole on-disk folder as duplicates).
- **Notification coverage (BRAI-103, v1.39.0): who is told, and never twice.**
  - **Assignments fire from the observers, nowhere else.** `ItemObserver::created/updated` (on an
    `assigned_to` change) → `Support\Notifications\Assignments::item()` sends `ItemAssignedNotification`;
    `TaskListItemObserver` → `Assignments::task()` sends `task_assigned`. So the board UI, bulk edit,
    MCP create/update, meeting-note action items, plan import, whiteboard cards and duplicates all
    notify exactly once. `BoardController::storeItem/updateItem` no longer send it: don't add a
    controller-side send back. Leads: `LeadController::update` → `Assignments::lead()`.
  - **The actor is `auth()->user()`.** Without one (seeders, `E2eSeeder`, console) assignment
    notifications stay silent; assigning yourself is silent; assignees without project access are
    skipped. Sent with `DB::afterCommit`, so a rolled-back import tells nobody.
  - **Mentions are diffed.** `ItemMentions::notify($html, $item, $actor, $previousHtml)` only tells
    people new compared with the previous description (re-saving re-notified everyone before).
    Page mentions are sent **on save** by `Page::saveDraft()` → `PageMentions` (diff of the content
    before the save), no longer at insert time from the editor (the old `notify-mention` endpoint
    was removed in BRAI-102).
  - **Comments:** `ItemComments::add()` → `ItemCommentNotifications`: watchers + assignee + reporter,
    minus the author, minus everyone @mentioned in that comment (they get the mention instead).
  - **Due dates:** `app:send-item-reminders` sends `item_due` "due tomorrow" from 08:00 the day before
    and "overdue" once the due time (or the end of the due day) passed, both in the assignee's
    `localTimezone()`. Dedup key `item_due:{id}:{kind}:{due_date}` in `sent_item_reminders`, so a
    new due date is reminded again. Overdue only within 2 days, so old issues never flood anyone.
  - **Sprints:** recipients are the sprint's assignees, read **before** `Sprint::complete()` moves
    open issues out.
  - New types extend `CatalogNotification` and store the payload contract
    (`type, title, body, url, actor_name, actor_avatar, project_name, subject_key`); e2e asserts on
    `/api/notifications` (`e2e/helpers/notifications.ts`), not on the bell's wording.
- **Project data hangs off `project_id`; only `projects` stores `workspace_id`.** Moving a
  project is a single update (see `ProjectTransfer`). Keep it that way: a new project-level
  table must not copy `workspace_id`, or moves (and access checks) drift. Workspace-level
  things (bookmarks, snippets, invitations) are not project data and stay behind.
  Exception: `time_entries` carry `workspace_id` (billing is per workspace). On a move,
  `ProjectTransfer` moves the **unbilled** entries and maps their activity by name in the target
  (none → null); entries on a finalized report stay with the old workspace (v1.39.0, BRAI-107).
- **`projects` unique keys `(workspace_id, slug)` and `(workspace_id, key)` include
  soft-deleted rows.** Check with `withTrashed()` before reusing a slug or key in a workspace.
- **Error pages are Inertia (`Pages/Error.tsx`), wired in `bootstrap/app.php`
  (`withExceptions` → `respond`).** JSON requests keep JSON; 5xx keep Laravel's debug page
  while `APP_DEBUG=true`; 419 redirects (to login for guests, back for users).
  Two traps: unknown URLs never enter the `web` group (no session), hence
  `Route::fallback(fn () => abort(404))` at the end of `routes/web.php`. And route-model
  binding throws before `HandleInertiaRequests` shares props, so the responder shares them
  itself.
- **Import paths must match git's case, not the Mac's** (guarded by
  `tests/Unit/ImportPathCaseTest.php`, which reads `git ls-files`, so run the tests after
  `git add`). `resources/js/components/` and
  `Components/` are two folders on Linux (one on macOS). Check with
  `git ls-files | grep -i <name>` before importing, e.g. `@/Components/ApplicationLogo`, but
  `@/components/ui/button`.
- **Poll votes live in `poll_votes`, not in the document.** `PollNode` keeps only the
  question, options and a `pollId`. Votes are stored per `(scope_type, scope_id, poll_id,
  user)`, with scope `page` (uuid) or `item` (id), via `PollVoteController` (`polls.*`).
  Anyone who can `view` the doc or issue can vote. The editor host passes
  `pollScope` to `RichLexicalEditor`; without one (comments, tickets) the poll shows "voting
  works in docs and issue descriptions". Old polls without `pollId` derive it from their
  option uids. The old in-document `votes` arrays are ignored and cleared on the next edit.
- **Item soft deletes don't cascade.** The `parent_id` FK cascades only on hard deletes, so
  `destroyItem` soft-deletes `descendantIds()` explicitly. Before that, a deleted issue's
  subtasks stayed behind, although the confirm dialog said they'd be deleted.
- **Focus timers can't double-log.** `work_timers.user_id` is unique (two tabs can't start two
  timers), and stopping deletes the timer row and calls `Item::logWork()` in one transaction
  — a retried stop finds no timer and logs nothing. Stop / discard carry the `timer_id` the
  user reviewed, so a stale tab can't log onto (or delete) a timer started later elsewhere. Only board items have a work log
  (`items.time_spent`); list tasks can be on My Day but can't be timed.
- **The app runs in UTC; task dates and times are the user's wall clock.** `due_date` /
  `due_time` / `start_*` on items and list tasks have no zone. Anything that turns them into a
  moment (reminders, "today", the morning digest) must use the recipient's
  `User::localTimezone()` (browser zone, synced on page load) — the old start reminders
  read them as UTC and fired 1–2 h late in Europe. List-task dates serialize as `Y-m-d`
  (`date:Y-m-d` cast); the old ISO output left `<input type="date">` empty. Browsers still
  report old zone names (`Asia/Calcutta`, `Europe/Kiev`): validate with `timezone:all_with_bc`.
  "1 day before" is `subDay()` (same clock time), not `subMinutes(1440)`, which is an hour off
  on DST weekends. `due_time` comes back as `HH:MM:SS` on Postgres; send `HH:MM` back.
- **An empty JSON object comes back as `[]` from an `array` cast.** `(object) []` is stored
  as `{}`, but the cast decodes with `json_decode(…, true)`, so React gets `[]`. Client code
  that compares or spreads such values (`rules: {}` vs `rules: []`) must accept both.
- **Public helpdesk submissions are validated on the server** (`HelpdeskForm::publicRules()`, since BRAI-92): required name / message per settings, required custom fields, numbers, dates and choices from the field's options. Before, only the browser checked them. Multi-choice answers arrive as a JSON string and are decoded first (`HelpdeskForm::prepare`).
- **A hidden subject is filled by the server** as "<auto_subject or helpdesk name> — <name or email>"; forms like registrations don't show one.
- **SQLite kept the old enum CHECK on `helpdesk_fields.type`** until 2026_10_24_130000 (radio / date / checkboxes failed to save on SQLite installs); it's a plain string there now.
- **The embed form used to send the first radio's value and an unticked checkbox's value**; it now reads only `:checked` inputs.
- **Project templates copy structure, never people or history.** Captured: labels, project
  item types (Lucide icon names only), custom fields, boards + columns + swimlanes, and by
  choice issues (no assignee / reporter), published docs (live content, never drafts —
  docs under an unpublished parent move up), task lists (reset to "todo", no assignee) and
  plans (no "Who", no share token). Mentions become text, whiteboard issue cards lose their
  issue link, inline-diagram embeds are dropped, archived custom-field options aren't kept.
  Sprints, releases, helpdesks and integrations never travel. Day 0 = the earliest captured
  date (issue start / due, custom date fields, tasks, plan bars), or today when there is none.
- **Saving a template shares its content with every project creator of the workspace**, also
  people who aren't members of the source project (only published docs, issues, lists and
  plans that were included). That's why only workspace admins save templates, and the save
  dialog says so.
- **`projects.next_item_number` holds the last issue number used.** `getNextItemKey()` bumps it
  first, under a row lock. The default is 0 since BRAI-97, so the first issue is KEY-1; before
  that, blank projects started at KEY-2. `next_ticket_number` is the other way round: it holds
  the next number to use.
- **The `projects/{project:slug}` route group isn't scope-bound** (labels, item types,
  fields, templates): a project of another workspace binds by slug. Controllers there must
  check `$project->workspace_id === $workspace->id` when the workspace matters (templates do).
- **Custom field values are typed rows, not strings** (unlike helpdesk `ticket_field_values`).
  `item_field_values` has one column per type; "empty" means *no row*, so a budget of 0 or an
  unticked "Needs QA" stays distinct from "not filled in". Changing a field's type is refused
  while values exist (422) — the documented migration path is "add a new field, archive the
  old one"; there is no automatic conversion. Values of archived fields, of fields limited to
  other boards and of archived options are kept and come back on restore / when the issue moves
  back. Moving an issue to *another project* deletes its old project's values (logged in the
  history, `ItemFieldValues::dropForeign`). Values on soft-deleted issues still count as "in
  use", so the field can't be deleted while trashed issues might come back. Limits: 50 active
  fields per project, 100 options per field, text 1000 chars, numbers below 10^14
  (`decimal(20,6)`, but read back as a PHP float: ~15 significant digits survive).
- **New components land in `Components/` on disk.** macOS shows `resources/js/components` as
  `Components`, so `git add` of a *new* file there records the capital-C path, which breaks
  the lowercase import on Linux. After adding a component, check `git ls-files | grep -i <name>`
  and re-stage with `git update-index --add --cacheinfo` under `resources/js/components/…`.
- **Linked content (BRAI-71): derived references are written by model hooks, never by the UI.**
  Plan rows and whiteboard cards linked to an issue become `content_references` rows with
  `origin = derived` in `Plan::saved` / `Page::saved`, so every write path (editor, MCP
  `update_plan`, version restore, duplicate, templates) keeps them in step. Writing plan `data` or
  whiteboard `content` with the query builder would skip the hook — go through the model.
  Visibility is decided in batch in `ContentReferences` and mirrors the view policies inside a
  project the user can open (pages via `visibleTo`, the rest: not trashed, board / helpdesk not
  trashed). If a view policy gets a new rule, mirror it there, or backlinks leak titles. Soft
  deletes keep references (hidden, back on restore); hard deletes and cross-project issue moves
  prune them (`pruneMissing`). Whiteboard vs doc labels come from a `content like
  '{"type":"excalidraw"%'` check so lists don't load whole scenes.
- **Workload planning (BRAI-75) never changes an allocation by itself.** Allocations are
  explicit minutes per issue + person + week; estimate, assignee, status, deletion or membership
  changes only show up as "Needs review" flags (`WorkloadGrid::review`, open weeks only). Keep it
  that way: no observer on `Item` rewrites `workload_allocations`. Rules worth knowing:
  - "Capacity not set" (no row) and 0h (leave) are different states; 0h capacity with planned time
    is `over` with no percentage. Load is computed from integer minutes; only display rounds.
  - Logged time lowers the remaining estimate once; it is compared with *open* allocations (this
    week and later) only — never subtract `time_spent` from allocations as well.
  - An issue and its ancestors / descendants can't both have allocations from the current (or
    target) week on (`WorkloadPlanner::guardSubtree`, checked inside the transaction after locking
    the tree's root issue); older weeks are history, so a parent planned last month can be split
    into subtasks. In a person's open work a parent with estimated open subtasks is a container.
    Logged time counts on the issue it was logged on (`time_spent` doesn't roll up).
  - Done issues count up to their completion week (viewer's zone); trashed issues / boards are
    ignored (restore brings them back). Rows of an issue moved to another project are inert; the
    first plan for it in the new project deletes them (`allocate()`), and every read and lookup is
    scoped to `project_id`, so the old project's minutes never show or collide.
  - Override notes ("parental leave") and former members' names in the review reach planners only.
  - Weeks are Monday `date`s; build them with `WorkloadWeeks` (UTC calendar math), never by adding
    seconds to a timestamp — DST weekends would shift them. Week labels use the ISO year (`o`):
    2026-12-28 is W53 2026, 2024-12-30 is W1 2025.
  - Writes from the UI send `expected_minutes` (what the planner saw); a mismatch is a 422 on
    `minutes`, not a silent overwrite. `createOrFirst` keeps parallel inserts to one row.
  - The page is labelled "This project only": capacity is declared per project, so it is *not* a
    person's company-wide availability. Don't sum it across projects without a new design.
- **Time ledger (v1.38.0, BRAI-99): every piece of logged work is a `TimeEntry`, written only
  through `Item::logWork()` (issues) or `TimesheetController` (project time without an issue).**
  Rules worth knowing:
  - Never touch `items.time_spent` directly any more: the entry's model events add / move / take
    off the minutes. Saving with the query builder skips them (only the legacy backfill does that,
    on purpose). Totals from before the ledger stay, so `time_spent` ≥ Σ non-legacy entries.
  - `legacy` entries (backfilled from old `work_logged` logs) never change `time_spent`: their
    minutes and issue are read-only and they can't be deleted (mark them not billable instead);
    date, activity and note can change. The backfill is idempotent through `legacy_log_id` (unique)
    and skips logs that carry `metadata.time_entry_id` (written with a ledger entry) — so new logs
    are never backfilled twice.
  - The activity is **required once the workspace has an active activity** and optional before,
    so workspaces that don't bill aren't blocked. Archived activities can't be picked, but an
    entry keeps the one it has. `billable` follows the activity; only **workspace admins**
    (`manageBilling`) can override it — a member's `billable` input is ignored, and on update their
    entry keeps its flag unless the activity changes (v1.39.0, BRAI-107).
  - **Members never get a rate:** activity options for log forms come from `timesheet.activities`
    (`TimeLogActivities::option()`: name, colour, pricing type label, billable) — never a shared
    Inertia prop, never `rate_cents`. Tests assert it on the JSON and the page.
  - Locked entries (`billing_report_id`) answer 422 on `entry` for update / delete, also for admins.
  - The timer's stop validates the activity inside its transaction: a bad activity rolls back,
    so the timer keeps running and the user fixes the form.
  - `spent_on` is a calendar day in the user's zone; forms send the browser's date, the server
    allows up to one day ahead for zone slack.
  - E2E: `E2eSeeder` gives `e2e-workspace` two activities, so any e2e that logs work there must
    send `activity_id` (`e2e/helpers/workload.ts` `newIssue` fetches the default).
- **Billing reports (v1.38.0, BRAI-101): a draft is computed live, a final report is frozen.**
  - A draft's snapshot comes from `ReportBuilder` on every view; only finalize stores `snapshot` and
    the totals columns. Draft totals columns are a cache for the list, refreshed on view / update.
    Pages and documents show a final report's stored `snapshot` — never recompute it (rates change).
  - **Finalize locks what the admin reviewed, nothing else.** The page sends `entry_ids` (the
    preview's entries). `ReportFinalizer` locks the report row, the settings row and the candidate
    entries `FOR UPDATE` in id order (unbilled ones in scope **plus** the reviewed ids, whatever
    their state), then refuses with 422 and changes nothing when a reviewed entry was billed by
    another report meanwhile, or the set differs (time logged / edited / removed since the
    preview). A parallel finalize waits on the row locks and then sees the other report's id —
    a plain `whereNull('billing_report_id') FOR UPDATE` would silently drop those rows instead.
    The claim itself is `update … whereNull('billing_report_id')` with a count check.
  - A second finalize of a final report returns it unchanged (double click: one number).
  - **Fixed prices bill once per ticket through `billing_fixed_charges`** (unique item + activity).
    Concurrent finalizes charging the same ticket → unique violation → 422 "try again"; the retry
    sees the charge and bills 0 (`fixed_already_billed`). No ticket = once per report and project
    (NULL item ids never collide). Void deletes the report's charges, so a later report bills them.
  - **Invoice numbers** = `InvoiceNumber::format(prefix, next_number)` → "2026-014", taken under the
    settings row lock, unique per workspace, never reused (void keeps the number). A next number
    that is already used is a 422, not a silent skip. Plain time reports have `number = null`.
  - **Lines:** non-billable entries are only in `entries` (billed 0), never in lines / totals.
    Entries without an activity (also `legacy` ones) are "No activity", rate 0, and warned about;
    finalizing them locks them at 0 €, so the page offers "Leave them out". Left-out entries stay
    unbilled. Fixed-price entries stay one line per ticket in every grouping. `show_people` /
    `show_notes` off also hide names / notes in `entries` (the Excel detail sheet), not only lines.
  - Status: draft → finalized → sent (documents) → paid; void from finalized / sent / paid (paid
    needs `confirm`). Void keeps the snapshot for the record and unlocks the entries.
  - E2E: only `billing-reports.spec.ts` bills Muster GmbH's seeded entries; it starts by voiding /
    deleting leftovers of an earlier attempt (CI retries) and voids its report at the end. Don't
    log time on `website` last month in other specs, or its totals change.
- **Share links expose only a whitelist.** `ShareLinkController::show` builds the payload
  field by field (title, content / description, status, type, priority, dates) and never
  serializes the model, so new columns can't leak into public pages. Docs share the live
  `content`, never `draft_*`; whiteboards aren't shareable yet (they need the Excalidraw viewer).
- **Project health (BRAI-64): numbers are evidence, never a score.** There is no computed
  health status; a person picks On track / At risk / Off track when saving. Missing data is
  `null` + a reason ("Unknown"), never 0: no boards → every issue metric; open issues but none
  with a due date → overdue / due soon; no plans → milestones. *Completed* = `completed_at` set
  **or** in a done column (other modules use only `completed_at`; done-column issues without it
  count as completed but have no completion date for the period). Due dates are wall-clock days
  compared with *today in the chosen zone* (due today is not overdue); `completed_at` /
  `created_at` periods convert the local day bounds to UTC. Blocked = open issue + open blocker
  via `blocks` / `is_blocked_by` (a pair stored both ways counts once), and the blocker must be
  in a project the viewer can open. Plan rows with a valid `itemId` *are* the issue and never
  count twice. Nothing is cached — every number is for the current viewer.
- **Health reports store ids, not titles.** `metrics.lists` keeps `item:<id>` refs only, and
  every source is resolved for the reader (`ReportSources::resolve`); deleted, moved or
  inaccessible sources render as "Unavailable source" without title or link. The claim *text*
  is what the author reviewed and saved, so it can still mention a title — the AI snapshot only
  contains this project's issues (blockers elsewhere are anonymous) to keep that small. Save
  rejects any ref that isn't a live issue / plan of the project or a known metric (422).
- **The AI health narrative is optional and treats project content as data.** `HealthNarrator`
  sends the bounded snapshot inside `<project_data>` with a system prompt that forbids following
  instructions in it, asks for JSON claims, and drops claims whose source ids aren't in the
  snapshot. Without AI settings the page still works (`aiConfigured` false, narrative 422
  `ai_unavailable`); e2e has no provider, so only that state is tested there — PHPUnit fakes
  the provider with `Http::fake`.
- **Billing documents (v1.38.0, BRAI-101) render the snapshot, they never compute.** `BillingDocument`
  only formats cents / minutes / basis points from the snapshot v1 array (contract in
  `tasks/release-v1.38.0-billing.md`); fix a wrong amount in the report builder, never in the PDF /
  Excel code. Traps worth knowing:
  - **openspout turns any string starting with `=` into a formula** (`Cell::fromValue()` /
    `Row::fromValues()`). Ticket titles and notes are user text, so every text cell is an explicit
    `StringCell` (`BillingDocument::text()`). Any other xlsx export must do the same.
  - **dompdf runs locked down:** remote, PHP and JS off, only `data://` allowed, chroot to
    `resources/views/billing`. The logo goes in as a data URI read server-side, only for a path
    `BillingLogo::owns()` (the workspace's own `billing-logos/<id>/<uuid>.png`) — a snapshot is data,
    not a path to trust. DejaVu Sans (ships with dompdf) prints € and accents; its metrics cache is
    `storage/framework/cache/dompdf`. Page numbers are drawn on the canvas after `render()`.
  - **Billing logos are private.** `local` disk, re-encoded to PNG with GD (drops metadata and
    anything appended; max 2500 px per side before decoding, scaled into 1200 × 600). The settings
    page shows it through the admin-only `billing.settings.logo` route. A replaced logo is deleted
    unless a non-draft report's snapshot still prints it.
  - **Drafts need the reports ticket's builder.** `BuildsReportData` is bound (`BillingServiceProvider`)
    only when `App\Support\Billing\ReportBuilder` exists; until then a draft's PDF / Excel is 409.
    Sending is for finalized / sent / paid only and moves finalized → sent; the PDF is rendered in
    the queue worker from the frozen snapshot (a report voided while the mail waits in the queue
    still goes out, stamped VOID — accepted race).
  - **Sending is abuse-capped.** Anyone can register and own a workspace, so `billing.reports.send`
    uses the named limiter `throttle:billing-send` (`BillingServiceProvider`): 10 a minute per admin
    plus 50 a day per workspace. The mail comes from the app's address but is named
    "<admin> via Brainitive", with reply-to the admin; addresses are `email:rfc,strict`.
  - **Hidden names / notes stay hidden in Excel too.** `show_people` / `show_notes` drop the Person
    and Note columns of the "Entries" sheet, not just the PDF lines — the client receives the file.
    Draft / void documents carry a stamp (PDF heading, Excel "Status" row) and no payment request.
  - **Testing PDFs:** `BillingDocumentTest::pdfText()` inflates the content streams and decodes the
    UTF-16BE strings, so assertions can look for the printed text (dompdf compresses everything).

- **Billing time overview (BRAI-100): one joined query, reduced in PHP.** `TimeOverview::query()`
  joins entries with project, client, the *live* item (`items.deleted_at IS NULL` in the join, so
  a trashed issue falls back to the `item_key` / `item_title` snapshot like a deleted one),
  person, activity and report, and `summary()` walks it with `cursor()`. The page costs the
  same number of queries for 5 or 5 000 entries (`test_the_page_runs_a_fixed_number_of_queries`
  — measure after one warm-up request, the first one fills per-request caches). Don't add
  per-group lookups; add a column to the join. The **estimate** counts billable entries only;
  a fixed price is charged once per project + ticket (or "no ticket") + activity and credited
  to the group of the earliest entry, so groups always add up to the total. It doesn't know
  which fixed prices an earlier report already billed (BRAI-101 owns that), hence the label
  "estimate before rounding / VAT".
- **openspout turns any string starting with `=` into a formula.** `Cell::fromValue()` /
  `Row::fromValues()` build a `FormulaCell` for `"=…"`, so a time-entry note like
  `=HYPERLINK(…)` became a live formula in the client's Excel. Exports of user text build
  `StringCell` / `NumericCell` / `EmptyCell` explicitly (`TimeExport::text()`). Stream big
  exports: `Writer::openToFile('php://output')` inside `response()->streamDownload()`, rows
  from a `cursor()`; read back in tests with `$response->streamedContent()` + the XLSX `Reader`.
- **Controlled checkboxes that trigger an Inertia reload need local state.** A checkbox whose
  `checked` comes only from props flips after the round-trip, and Playwright's `check()` fails
  with "Clicking the checkbox did not change its state". The overview's project picker and
  "Show entries" keep an optimistic `useState` that re-syncs from props.
- **Billing and project moves / trash (BRAI-100).** `ProjectTransfer::move()` clears
  `projects.client_id` (clients belong to the old workspace). Time entries keep their
  `workspace_id`, so the old workspace still has that logged work; the overview joins project and
  client only inside the entry's workspace and only while not trashed, and otherwise shows
  "Deleted or moved project" with the snapshot ticket key / title — never the new workspace's
  names. Whether unbilled entries should move with the project is an open decision (activities
  are per workspace, so moving them would need the activity cleared or mapped).

### Booking pages: UTC timestamps, double booking, busy sources (v1.45.0, BRAI-158)
- **Eloquent writes a timestamp's wall clock without converting it.** A `Carbon` in Europe/Berlin saved into
  `bookings.starts_at` lands an hour off. `Booking` converts `starts_at` / `ends_at` to UTC in a mutator — do
  the same for any new column that takes zoned instants.
- **Double booking is stopped three times** (`BookingService::book`): a fresh busy read (calendars, outside the
  lock), a `lockForUpdate` on the host's user row + overlap / daily-max re-check, and the partial unique index
  `(user_id, starts_at) WHERE status = 'confirmed'`. Reschedule cancels the old row first so the same slot can be
  picked again.
- **A booking's own card would block its own time** through the "issues" busy source (it has a due time and is
  assigned to the host) — and keep blocking after a cancel. `BusyTimes::issues()` excludes items linked from
  `bookings.item_id`.
- **An unreadable busy calendar is ignored, not fatal** (product decision 2026-10-27): slots go on without it,
  the host is notified once a day per page + calendar, and bookings made meanwhile store
  `unchecked_connection_ids` for a "look for an overlap" hint.
- Recurring task-list tasks block only their first occurrence (the recurrence projection is private to
  `CalendarController`).

### The CLI is an MCP client; project setup over MCP (v1.47.0)
- **Why Go, why MCP.** The ask was a binary people install with one `curl | sh` and use without any
  runtime, on macOS, Linux and Windows. Go gives a cgo-free static binary per target from one
  `go build` matrix (~8 MB). Instead of growing the old `/api/cli` REST surface (8 endpoints, password
  login that can't work for Google / GitHub / Microsoft accounts), the CLI calls the MCP tools: the 71 (76 since BRAI-432)
  tools *are* the API, and `brainitive tool <name>` reaches a new tool the moment it is registered.
  Trade-off: rich tables need the tool's output shape, so the friendly commands are typed wrappers.
- **Tool names on the wire are the class names in kebab case** (`create-board-item-tool`), not the
  `create_board_item` the server instructions use — except `search` and `fetch`, which carry
  `#[Name]` for the ChatGPT deep-research contract. `mcp.ToolName()` in the CLI normalises both.
- **Laravel MCP over HTTP needs no session for `tools/call`**: a bare POST with a Bearer token works
  (that's how the PHPUnit tests post too). `initialize` hands out an `MCP-Session-Id`, which the proxy
  forwards; responses are JSON unless the server streams, so the client also parses the last SSE
  `data:` event.
- **Loopback OAuth is allowed by `GuardOAuthFlows`** (`127.0.0.1` / `localhost` / `::1`), so the CLI
  registers a client per login with `http://127.0.0.1:<port>/callback` (ports 52817–52819, then any).
  A Passport refresh token is single use; the CLI saves the rotated pair after every refresh.
- **`list-projects` 500ed for non-admins**: `->get(['id', 'name', …])` dropped `workspace_id`, so
  `hasProjectAccess()` got a null workspace. Found by running the binary against a real server; any
  `get([...columns])` feeding a policy must keep the foreign keys.
- **Bulk create resolves everything first, writes inside one `IdempotentRequest` transaction.** A bad
  label / column / option in card 37 fails the whole batch with the valid values and nothing is created;
  the same `request_id` returns the stored result, so a timeout retry never duplicates. Parents by
  `parent_external_key` are a second pass after the ids exist (same transaction).
- **Uniqueness checks must include soft-deleted rows.** `projects`, `boards` and `task_lists` keep
  their unique name / key / slug after a soft delete; a tool that checks with the default scope
  passes and then hits the index. Inside `IdempotentRequest` that used to surface as a
  `ModelNotFoundException` (the wrapper assumed every unique violation was its own retry race); it
  now rethrows when no `mcp_requests` row exists. Use `withTrashed()` for these checks.
- **Subtasks follow their parent's sprint** (`ProjectIssues::create` reads `sprint_id` from the
  parent), as the issue dialog does; `update_board` refuses `kanban` while a sprint is active.
- **`brainitive logout` revokes on the server** through the old `DELETE /api/cli/logout`, which now
  revokes the refresh token too. Each `brainitive login` registers a fresh OAuth client (loopback
  port in the redirect URI), so Connected apps lists one "Brainitive CLI" per login.
- **"Same name again returns the existing one"** for labels, types, priorities and fields (no
  `request_id`): an AI rerunning a setup step must not create duplicates, and names are what it has.
  `Epic` / `Bug` / `Story` / `Task` / `Subtask` already exist instance-wide, so `create_item_type`
  for those answers `created: false, scope: instance`.
- **Live check without a browser**: seed a throwaway DB (`php artisan passport:client --personal`,
  then `createToken('x', ['mcp:use', 'capture'])`), `php artisan serve --port 8099`, and run the binary
  with `BRAINITIVE_TOKEN` / `BRAINITIVE_SERVER`. `php artisan tinker <file>` drops into the REPL and
  hangs in a non-interactive shell — use `--execute="include '...';"`.

### MCP links: related content vs linked issues (BRAI-432, GitHub #132)
- **Two different things in the UI, two tool pairs.** "Related content" / "Referenced by" are
  `content_references` (issue, doc / whiteboard, ticket, plan — one project; issue → issue refused);
  "Linked issues" are `item_links` with a type. `link_related_content` for item ↔ item answers "use
  link_issues". Task-list tasks can't be linked (not in the UI either).
- **Visibility differs on purpose.** Related content the user can't see is left out entirely (as
  `ContentReferences::forEndpoint` does for the UI — a private draft never shows, not even as a count).
  A linked issue the user can't open (an old cross-project link; the picker only offers the project's
  issues, MCP only links inside the project) is listed as `restricted: true`, `id: 0`, no key / title /
  url. The web views do the same since BRAI-435: `LinkedIssueVisibility::mask()` runs on every
  place BoardController loads `outgoingLinks.targetItem` / `incomingLinks.sourceItem` (board, live
  card refetch, issue page). It needs the other issue's `board:…,project_id` loaded; a new place that
  loads links must call it too, or titles from other projects leak again.
- **"A blocks B" = "B is_blocked_by A".** `ItemLinks::find` matches the inverse row from the other issue,
  so `link_issues` is a no-op for it and the issue view now refuses it as "This link already exists."
  (before, both rows could be added). `unlink_issues` with a type removes either representation.
- **Doc uuids are a Postgres `uuid` column:** `where('uuid', 'BRAI-12')` is a query error, not "no rows".
  `InteractsWithContentLinks` checks `Str::isUuid()` before looking a page up by uuid.
- **Endpoints from `ContentReferences::resolve()` carry a slim board / helpdesk** (`id, slug, project_id`):
  `ResourceLocator::locate()` on them has no board name for the breadcrumb. Use
  `ContentLinkFormatter::locate()`, which reloads those relations.

### CLI Cloud OAuth origin
The Cloud CLI defaults to `https://www.brainitive.app`, matching the OAuth metadata. Keep strict same-origin checks for all servers; the non-www Cloud alias can be normalized explicitly, while existing signed-in configurations stay untouched until sign-in.

### CLI / extension credential handling (Codex CLI/extension review, v1.49.0)
- **A CLI session is bound to its origin** (`session.server` in config.json; sessions saved before v1.49.0 are bound
  to `cfg.server` on load). `sessionTokens` is created per target server and refuses to hand out the session's
  token for any other origin, so `--server` / `BRAINITIVE_SERVER` can't leak it. Anything new that talks to a server
  must build its client with `sessionTokens{server: <that origin>}`, not reuse another one. `logout` and the call
  right after `login` use `sessionOnly` (the session, never `BRAINITIVE_TOKEN`, on the session's own origin).
- **`config.CheckServer` is the http gate:** https, or http only for exactly `localhost` / `127.0.0.1` / `[::1]`
  (`NormalizeServer("localhost.evil.test")` is https now). The MCP and extension-API clients check it before asking
  for a token; `auth.Login` and `auth.Refresh` check it too. There's deliberately no `--insecure-http`.
- **CLI requests to a server never follow redirects** (`config.HTTPClient`). Go replays a 307/308 POST body and
  keeps `Authorization` for a same-host, different-port target, which got past `sameOrigin`. A redirect now
  surfaces as "the server redirected to …; use that address with --server". `brainitive update` keeps
  `http.DefaultClient` (GitHub download redirects, no credentials).
- **A refresh is saved before its token is used** (refresh tokens are single use). A failed save is an error, and the
  next call in the same process retries the save. There is still no cross-process lock: two CLI processes refreshing
  the same expired session at once can lose one rotation (re-login fixes it).
- **Config writes:** `os.CreateTemp` (O_EXCL, 0600) + chmod + fsync + rename. Never `os.WriteFile` to a fixed temp
  name: it keeps an existing file's mode and follows a symlink.
- **Extension: tokens never leave the background.** No `get-token` message. Pages call `api.*` from
  `lib/client.ts` (a proxy that sends `{type: 'api'}`), and the background runs `createApi(getAccessToken)`.
  Message arguments are JSON, so an upload crosses as plain fields plus a `data:image/…` URL, and the background
  builds the `FormData`. `createMessageHandler` refuses senders that aren't this extension's pages (a content
  script's `sender.url` is the web page). Pages read `account` (`{server}`), never `session`.
- **Extension session generation:** `sessionGeneration` in storage.local changes on every sign-in / sign-out, and
  session writes go through one in-memory queue (`exclusive()` in `lib/auth.ts`). A refresh only writes if its
  generation is still current. Any new code that writes the session must go through that queue and bump the
  generation when the account changes.
- **Extension sign-out calls `DELETE /api/ext/v1/logout`** (`ext.logout`, capture scope; same body as
  `CliController::logout`: revokes the access token and its refresh token). `/api/cli/logout` rejects capture
  tokens, so the extension can't use that one. An old server without the route answers 404: the extension then
  signs out locally and the sign-in screen says to revoke under Connected apps.
- **Extension tests:** `npm test` (vitest + `WxtVitest`, `wxt/testing/fake-browser`). Mock `identity.getRedirectURL`
  / `launchWebAuthFlow` per test (fake-browser doesn't implement them), and stub `navigator` on Node < 21.
- **Release provenance:** `release.yml` attests every CLI and extension file (`actions/attest-build-provenance`,
  job-level `id-token` / `attestations: write`). `TestReleaseWorkflowAttestsEveryArtifact` (cli/internal/cli)
  fails if an attest step or subject goes missing. Verify with `gh attestation verify <file> --repo armendzekjiri/brainitive`.

### Marketing homepage may be outside Inertia
On Brainitive Cloud nginx can serve `/` from the separate website. Links from Laravel pages to `/` must use a native `<a>` so the browser performs a full navigation; Inertia links can display the website HTML in an error modal. Self-hosted installations work with the same anchors.

### The OpenAPI spec depends on the database schema (BRAI-381, v1.49.0)
Scramble reads each model's column types from the database (`ModelInfo`), so `php artisan scramble:export`
against a dev database that misses a migration (warning MD001 "table … does not exist") writes a
different `docs/api/openapi.json` than CI does. Regenerate it with `composer openapi` instead
(`OPENAPI_WRITE=1 php artisan test --filter=OpenApiSpecTest`, `TEST_DB_SUFFIX=<name>` in a worktree):
the export then runs on the migrated test database, the same one the drift test checks against.
Never migrate devdb just to export the spec.
- **Scramble keeps inference state in statics** (the extension broker of the first app, reflection
  caches). A test that rendered the docs before (`ApiDocsAccessTest`) changed what a later export in the
  same PHPUnit process inferred (a cursor list's response description), so the drift check depended on
  test order. `OpenApiSpecTest::setUp()` resets `Context` and the reflector / resource caches; keep that
  when upgrading Scramble (phase 03, v1.49.0).
- **ETag endpoints need `@response` for their type** (feat/app-api-client-gaps): a method that returns
  `$this->withETag(...)` (`JsonResponse|Response`) loses its inferred body — Scramble writes `{type: object}`. Name it in
  the PHPDoc: `@response TimerStateResource`, `@response AnonymousResourceCollection<int, CaptureDestinationResource>`, and for
  cursor lists `@response WorkItemCollection<CursorPaginator<int, mixed>>` (the paginator generic brings `next_cursor` back).
  `/me/my-day`, `/me/today` and `/notifications/unread-count` still lack it.
- **A nested resource with a null model renders as `null`** (Laravel drops it): `TimerStateResource` passes the user as its
  resource and keeps the timer in a property, so "not running" still renders inside a `POST /sync` result.
- **Getting real types into the spec:** Scramble types a field from inference, not from `@var`. A
  value that comes out as `string` / `{}` (a `(object)` cast, `array_map`, an interface call, a pivot
  attribute) gets its type from a small private method with a declared return type (`?string`,
  `object`) or from `collect(...)->map(...)->all()`; a list of arrays becomes typed by wrapping the rows
  in a Resource (`PinResource::collection(...)`). Keep `->resolve()` out of `response()->json([...])` —
  pass the collection itself, or its items are `{}`.

### App API phase 03: what the apps can see (v1.49.0, BRAI-388 … BRAI-394)
- **Verified address for all workspace content.** The whole web app sits behind `verified`, so the App
  API's workspace / project / members / navigation / search / notifications / connected-apps routes
  are in a `verified` group (403). `/me`, devices and sign-in stay open so an unverified user can be
  shown "verify your email".
- **404 before validation.** A write whose Form Request would answer 422 ("name already taken",
  "already a member") checks visibility in `authorize()` first (`abort_unless(can('view'), 404)`, then
  the policy → 403), so outsiders can't probe the workspace (`StoreProjectRequest`,
  `StoreInvitationRequest`). Reads use `AppApi\Concerns\ResolvesVisible`.
- **No route `where()` on non-GET App API routes.** web.php ends in a GET `{fallbackPlaceholder}`
  route, so a POST / PUT / DELETE whose URI fails a route constraint answers **405**, not 404. Check
  malformed ids in the controller instead (`notifications/{id}` → `Str::isUuid`, `connected-apps/{id}`).
  Also guard uuid columns: Postgres refuses to compare a non-uuid (500) — `ConnectedApps::disconnect`.
- **Projects by id** (`/projects/{id}`): slugs are unique only per workspace and change on rename.
- **Recent destinations live on the client** (browser local storage on the web, the device in the
  apps); `RecentDestinations::resolve()` only turns `{type, id}` into titles / links the user may open.
- **Search by workspace:** `search_entries.workspace_id` is not rewritten when a project moves, so the
  workspace filter matches project content through `projects.workspace_id` and only snippets /
  bookmarks by their own `workspace_id` (`TableSearchEngine::visibleEntries`).
- **`GET /workspaces/{slug}/projects` (web) redirects to the workspace home** (fixed in v1.49.0 phase
  04a): it used to render a `Projects/Index` page that never existed. The workspace home lists the
  projects; there is no separate projects page.

### App API phase 04a: device code, My Work, calendar (v1.49.0, BRAI-438 / 396 / 418)
- **TV sign-in = RFC 8628 device code, not a WebView.** An embedded WebView can read the password, so
  the TV client (`tv`, platform `android_tv`) has no redirect and `/app/authorize` refuses it. Codes live
  in the cache (`AppDeviceCodes`): device code = 64 chars, only its sha256 is a key; user code = 8
  letters of `BCDFGHJKLMNPQRSTVWXZ` (`XXXX-XXXX`), single use. Approve / deny / poll run under
  `Cache::lock`, so two clicks or two polls never both win; a poll that can't get the lock counts as
  `slow_down`. The poll's interval check uses `now()` (not `microtime`), so `travel()` works in tests, and
  allows 1 s of jitter. The QR link (`verification_uri_complete`) only fills in the code: approval is
  always the POST from the Approve button. 10 wrong codes per user in 15 min → 429 page.
- **Inertia pages may answer 4xx.** `/app/device` renders the "wrong code" page with 422 and the
  lock-out with 429 on an Inertia XHR; the client swaps the page as for a 200 (e2e covers it).
- **Cursor pages over a UNION.** `/me/work` merges issues and tasks in SQL (`AssignedWork::combined`:
  `kind`, `id`, `sort_due` = `COALESCE(due_date, '9999-12-31')`, ordered by those three) and cursor-
  paginates the `fromSub`. The page's rows are then replaced by models — and the models must keep
  `kind` / `sort_due` as attributes, because `next_cursor` is built from the **last item of the
  collection**; without them the next request fails with "Illegal operator and value combination".
  A bound string literal in a Postgres UNION select has no type: write constants into the SQL.
- **Local days vs calendar dates.** `CalendarEvents` (shared with the web page) works on calendar dates
  in the app zone. `AgendaEvent::forDays` asks one day more on each side and then cuts by the user's
  local days, so an event at 23:30 in Auckland is neither lost nor doubled. Repeating list tasks are
  projected backwards too (as on the web calendar), so their ids carry the date (`task:<id>:<Y-m-d>`).
- **Scramble and nullable fields.** A field copied straight out of an array (`$event['location']`)
  comes out as `string` or `{}`: cast through a small `?string` helper, build nested objects inline,
  and wrap lists of arrays in a Resource (`CalendarErrorResource`).

### App API phase 04b: task lists, captures, snippets, bookmarks, time (v1.49.0, BRAI-397 … BRAI-400)
- **`request_id`, not `Idempotency-Key`.** The registry promised an `Idempotency-Key` header that was never built.
  Creates now take a `request_id` (uuid) in the body, stored per user + endpoint in `mcp_requests` (tool
  `app-api:<endpoint>`, pruned after 7 days, same `IdempotentRequest` as the MCP): replay → 200 + the record,
  other input → 409. Converting a capture needs none (`CaptureConversion` is idempotent by itself).
- **Scramble and status codes.** `->response()->setStatusCode($replayed ? 200 : 201)`, or `->response()` on a
  helper's return value, documents the body as `{type: string}`. Two plain return statements on
  `(new XResource(...))->response()` give typed 201 and 200 answers. A nested list of resources that need extra
  constructor data (`WorkLogResource($entry, $accessible)`) is typed by wrapping the built resources in the list's
  `CursorCollection` subclass (`new WorkLogCollection($resources)`).
- **Form Request names.** `Request::capture()` is static: a Form Request method named `capture()` is a fatal error
  (`CaptureRequest::ownedCapture()`). `{bookmark}` and `{page}` have explicit route bindings in
  `AppServiceProvider` (slug lookups): App API routes use `{group}` for bookmark groups.
- **Inputs are trimmed** (global `TrimStrings`), as on the web: a snippet's `content` loses leading / trailing
  blank lines and spaces through the API too.
- **CLI task lists follow project access.** `/api/cli/lists` used to list every list of the user's workspaces,
  also of projects they aren't in; it now uses `TaskLists::visibleTo()` (the projects the user can open).
- **Slugs incl. deleted rows.** Task lists and bookmark groups keep their slug when soft-deleted and the
  `(parent, slug)` index is unique, so new slugs are checked `withTrashed()` (`TaskLists::uniqueSlug`,
  `Bookmarks::uniqueSlug`); renaming a bookmark group now gets a unique slug too (it used to collide).
- **Bookmark visibility in the API = member + policy.** `BookmarkPolicy::view` allows any public group, even of
  another workspace (for the share page); the API also requires workspace membership, so other workspaces' public
  groups are only on their share link.
- **Time: never money, own entries only.** Work logs are the user's own (admins change others' on the web's time
  overview); billed entries answer 422 `entry` (the web's message). Tests that travel past 15 minutes need a fresh
  app access token (access tokens live 15 minutes).

### App API phase 06: boards, issues, comments, scrum, views (v1.49.0, BRAI-403 … BRAI-409)
- **The issue dialog's code is shared now.** `BoardController@storeItem|updateItem|updateItemLabels|destroyItem` call
  `Support\Boards\Issues`; attachments `ItemAttachments`. The rules got two small fixes on the way: `priority_id` must be a
  priority of the project (`ItemPriority::forProject`, it used to accept any row of `item_priorities`), and `story_points`,
  `original_estimate`, `release_id` are accepted on create too (the web form doesn't send them yet). Custom field errors come back
  as `values.<id>` from `ItemFieldValues::apply`: the API renames them to `fields.<id>`.
- **`JsonResource::with()` is an instance method** (extra top-level data): a static `with()` on a resource is a fatal error —
  `IssueResource::eagerLoad()`.
- **`withCount()` on a `fromSub()` query fails** ("Expression could not be converted to string"). Put the counts on the inner
  query and only `with()` on the outer one (`IssueController@dated`, which cursor-paginates over `COALESCE(start_date, due_date)`
  as a sub-select column — same trick as `AssignedWork`).
- **Board cards ≠ all issues.** The board page shows a Scrum board's running sprint only and hides old done cards on Kanban
  (client side, `lib/doneRetention.ts`); `BoardCards::query` reproduces both in SQL, and the board filters (`BoardFilters`) mirror
  `Show.tsx` / `lib/customFields.ts` — change them together.
- **Comment rights follow the web, not `ItemPolicy::comment`.** The web's `storeComment` authorizes `update`, so project viewers
  can't comment; the API does the same (`can.comment` = `can.update`). There is no comment edit / delete on the web, so none in
  the API (the card asked for "own comments").
- **Sprint moves validate inside the idempotent write.** `SprintLifecycle::moveIssues` throws `DomainException` for a completed
  sprint or ids that aren't top-level issues of the board; inside `IdempotentRequest::run` the transaction rolls back and no
  request row is stored, so a corrected retry with the same `request_id` still runs.

### App API phase 07: docs, whiteboards, plans, releases, files (v1.49.0, BRAI-411 … BRAI-416)
- **App doc edits follow the web editor** (and since `fix/mcp-update-page-safe` so does the MCP): the App API saves into the draft
  (`PageWrites::saveDraft`, published only by `POST …/publish`) and needs `revision` with `markdown`. Live editors bump
  `edit_revision` with every save, so an app holding an old revision gets 409 —
  intended: the app never overwrites live typing. The write resets the live epoch (`Page::saved` → `PageCollab::reset`): open browsers
  reload on the app's text, as after the web's single-user save. The web's autosave revision check now runs on the locked row too.
- **`{page}` is an explicitly bound route parameter** (slug / uuid lookup in `AppServiceProvider`): App API routes use `{uuid}` for
  pages, like `{group}` for bookmark groups.
- **Native live editing needs the save, not just the token.** A client that joins the Yjs document and edits must also send the
  live draft (`PUT /pages/{uuid}/collab/draft`, as the leading browser does) — otherwise its edits live only in the server's Y state
  and are lost at the next epoch reset. Hence BRAI-412 exposes bootstrap + save, not only the token.
- **Reviewers can't open the draft they review.** `PageReviewPolicy::view` = page editors or active reviewers; the API finds reviews
  through a page of a project the user can open, then that policy (`ResolvesPageReviews`). An approved review stays `approved` and
  open (`can.decide` still true) until publish or a draft change (`stale`).
- **Markdown keeps only the link of a smart link** (`data-smart-link` is dropped), so `GET /links/resolve` also takes Brainitive URLs
  (`SmartLinks::refFromUrl`: this host or relative paths only; `boards/<b>/items/<id>`, `boards/<b>#item-<id>`, `pages/<uuid>`,
  `helpdesks/<h>/tickets/<id>`, `plans/<slug>` → `plan:<project>/<slug>`).
- **Markdown tables (v1.51.0):** `PageContentConverter::markdownToHtml` reads GFM tables (header + `|---|:-:|` delimiter row with the
  same cell count, optional edge pipes, `\|`, ragged rows padded / cut, inline Markdown in cells) and writes what the Lexical editor
  imports as its own table: `<table><tbody><tr><th><p>…</p></th>…`, a column's alignment as `style="text-align: …"` on the cells'
  paragraphs (Lexical keeps alignment on the paragraph; SafeHtml drops `style`, which only costs the alignment). `htmlToMarkdown`
  turns any table back into GFM (first row = header, one line per cell, pipes escaped, colspan → empty cells), so MCP get → edit →
  update keeps tables. Kept the hand parser instead of switching to `Imports\Shared\MarkdownHtml` (CommonMark): CommonMark passes raw
  HTML through to SafeHtml (this converter escapes it), wraps list items / blockquotes differently and would change mentions, code
  language and task-list output the App API tests pin. Before v1.51.0 tables were stored as text — the old converter joined the lines
  into one `<p>| a | b | |---|---| | 1 | 2 |</p>`; `php artisan pages:repair-markdown-tables` (dry run; `--force` writes, `--items`
  adds issue descriptions) rebuilds them: only top-level paragraphs that form a table change, through `PageWrites::repairHtml`
  (content and draft each in place, `edit_revision` + 1, live document reset, no version / updated_at / notification). Paragraphs with
  mentions or smart links, and ragged joined rows, are reported as "left alone". Idempotent.
- **The Markdown converter now keeps images** (`![alt](src)` ⇄ `<img>`; http(s) / site paths only, `data:` / `javascript:` dropped).
  Before, a doc's or issue's images vanished on any Markdown write (MCP included).
- **Tree without content:** `GET /projects/{id}/pages` never loads `pages.content` (whiteboard scenes are large): `kind` comes from
  SQL (`content::jsonb ->> 'type'`, `jsonb_exists(…, 'elements')`), the icon as `substr(icon, 1, 64)` (image icons are long `data:`
  URLs; the list only says `has_image_icon`).
- **No whiteboard image export on the server** (nothing renders Excalidraw server-side): `preview_image_url` is the last "Save & exit"
  PNG and can be older than the scene. **No file registry:** uploads return their public URL (as attachments do); no signed URLs or
  thumbnails.
- **Native live whiteboards (v1.51.0) keep the web's field names** so a port of `lib/whiteboard/live.ts` only swaps URLs: `scene` /
  `vector` stay JSON strings (objects accepted too), the session answers `vector` (docs: `html_vector`), 409 keeps `reset` /
  `epoch` next to `code: conflict`. **PHP never parses a multipart PUT body** (`$_FILES` / `$_POST` are POST-only), so the
  browser's FormData sent as PUT arrives empty → 422: a save with the preview `image` is POST + `_method=PUT` (Laravel's method
  override), a JSON body can be a plain PUT.
- **App API uploads skipped the storage limit** before phase 07 (issue attachments, bookmark files: `file.room` is web middleware). Now
  `FileRoom::ensure` inside the idempotent write, so a replayed `request_id` is never refused.



### App API phase 08: calendar writes, booking, helpdesk, leads, portals, insights (v1.49.0, BRAI-418 … BRAI-424)
- **Calendar event ids hold the connection:** writes use the list's `event:<connection>:<event id>` (`/calendar/events/{id}`,
  URL-encoded); the connection must be the user's own (else 404). Provider event ids never contain `/` (the web routes rely on it
  too). Dates / times default to the user's `effective_timezone`, not the server's (the MCP / web pass the browser zone).
- **`CalendarProviderException` renders itself** (Laravel calls an exception's own `render()` before the app's renderers), so on
  `/api/v1` it now returns the App API shape itself (422 `validation_failed` + `errors.calendar`).
- **Meetings' `conference_provider` without `join_url`** = the provider hasn't returned the link yet (the web shows a warning).
  The conferencing lookup is cached per connection + `updated_at` (`MeetingCalendars`): tests with a frozen clock `Cache::flush()`.
- **Host reschedule doesn't exist on the web** (only the guest's manage link), so the API offers cancel only; lead notes don't
  exist on the web either (card asked for them): deferred until the web has them.
- **Ticket replies strip mentions** (`TicketReply::body` is sanitized, the thread is the customer's email): Markdown without
  `@[Name](user:<id>)`. The SLA state is computed twice — `lib/sla.ts` (web) and `SlaStatus` (API, also as SQL for `?sla=`):
  change both together.
- **Cursor-paginating arrays:** a paginator whose collection was replaced by row arrays reads the cursor keys from the arrays,
  so rows must keep the order columns (`BookingRows::rows` keeps `id` + `starts_at`).
- **Feedback portals are project-admin pages** (`ProjectPolicy::update`): other project members get 403, outsiders 404. Client
  portals are readable by every project member; clients' addresses only for project admins.
- **Billing stays web only:** team time in the apps is the Insights `team` tab (hours); the billing time overview (amounts) is not
  exposed.

### App API phase 09: offline sync for native clients (v1.49.0, BRAI-425)
- **One offline engine.** `POST /api/v1/sync` runs the web's `OfflineSync::handle` per change (same types, appliers, idempotency
  in `offline_mutations`, field-level conflicts); the card's "one mutation per call" became a batch of ≤ 50 with **per-change
  results** (`status` + `http_status`), because native outboxes are long after a flight. Each change has its own transaction;
  exceptions (validation, policy, the capture throttle) are caught per change and become `invalid` / `forbidden` /
  `rate_limited` — never a failed batch. `request_id` = the web's mutation `id`; the same uuid with other content → `invalid`
  with `errors.id`.
- **The feed is not `updated_since` on each list.** A list endpoint can't report deletions or rows that left the user's scope.
  `ChangeFeed` walks phases (upserts, then deletions) with a keyset per phase inside one opaque cursor; a run's `since` is the
  previous run's **start** minus 10 s (a change committed during the run is sent again next time, never missed). Clients
  apply by `updated_at` and tolerate duplicates.
- **Deletions:** issues, tasks, lists, boards are soft-deleted (`deleted_at` — also a trashed board / list means all its work is
  gone). Captures are hard-deleted and reassignment leaves no trace → `sync_tombstones` (additive migration), written in the
  same transaction as the delete / update (a rollback leaves none). A tombstone of work that is assigned to the user again is
  skipped (the upsert wins). Tombstones live 30 days, so a cursor whose `since` is older starts a full run.
- **Lost access is not a tombstone:** membership changes have many paths (workspace / project removal, role changes, trashed
  projects). The feed answers `project_ids` (= `accessibleProjectIds()` now) on every page; clients drop rows of other projects.
- **My Day is one record** (`type: my_day`), sent when a hash of (date, entries, order, work `updated_at` + done, carry-over
  count) changed — the hash travels in the cursor, so no server state per device.
- **The cursor is not signed**, on purpose: it is bound to the user id, every query is the token user's own or limited to the
  projects they can open, and the keyset values are validated (timestamp regex, ints) before use — a forged cursor can only
  skip or repeat the caller's own changes. A test feeds an injection string through it.
- **Docs are not in the feed** (BRAI-204): offline doc edits use `PATCH /pages/{uuid}` with `revision` (409) or live co-editing.
- **v2 (BRAI-441): task lists are a set with a diff, not part of the scope.** The cursor keeps the lists resolved at the start
  of the last run (`kept`); every run start resolves them again (ids asked for + `mine`, visible only) and diffs: new lists get
  a full pass inside the delta run (`orWhereIn(fresh)` in the list phases), dropped ones a `task_list` delete (phase
  `goneTaskLists` now walks that `gone` set — a trashed or hidden list simply drops out of `kept`). So changing `task_lists`
  never restarts the other scopes; scopes and the captures filter still do. The cursor stores the **phase name** (v1 stored
  the index — `SyncCursor::V1_PHASES` maps it; append phases, never reorder). `can` on lists can go stale without any row
  changing (roles), hence the abilities hash per project in the cursor → all kept lists re-sent when it changes.
- **`POST /sync` entities are looked up again**, not converted from the web engine's snapshot: `OfflineSync::replay` now passes
  the stored entity type + id, `SyncRecords::find` loads it with the feed's relations and visibility rules. The web's
  `/offline/sync` body is unchanged.

### App API phase 09: realtime for native clients (v1.49.0, BRAI-426)
- **There is no Reverb / `routes/channels.php` / Laravel broadcasting.** The card asked for `POST /api/v1/broadcasting/auth`
  (Pusher-style private channel auth); Brainitive's realtime is its own live channels (BRAI-151): one token listing the allowed
  channels, sent as the socket's first message, re-checked every minute by the realtime server. So the App API got
  `POST /realtime/token` (same `LiveToken::grant` as the web) + `GET /realtime` (connection info), and the realtime server needed
  no change (it has no Origin check; any WebSocket client can connect).
- **`LIVE_URL` may be a path** (`/collab?live=1`, behind nginx): browsers resolve it, native clients can't →
  `LiveConfig::absoluteUrl()` (APP_URL, https → wss). The web keeps `LiveConfig::url()`.
- **Echo suppression works for app writes unchanged:** `BoardLive` reads `X-Live-Client` from any request and the actor from
  `auth()->id()`, which `auth:app` sets as the default guard (`Authenticate::shouldUse`). Test: `RealtimeTest`.
- **Revoking a device closes its socket (fixed in `fix/live-revoked-devices`):** App API live tokens carry the device (`dev`;
  the web's have none), the hub keeps it per socket (fixed for the socket's life, like the user). `AppTokens::revoke` — the one
  path of sign-out, remote sign-out, refresh reuse, password change, suspension, device limit — calls `Live::deviceRevoked()`:
  after commit, deferred, a loopback `POST /internal/live/devices/revoked {devices}` (publish key + the publish endpoint's
  guards) closes the device's sockets with **4410 "Device signed out"** and refuses its still-valid tokens for an hour. The push
  is best effort (publish URL unset, paused or down → skipped): the minute re-check is the guarantee — it sends each user's
  connected devices (`users.*.devices`, also users without subscriptions) and `LiveInternalController` answers
  `revoked_devices` (revoked, deleted or another user's). Both fields optional: old realtime ↔ new Laravel stay compatible.
  Deploys that change `realtime/` need the realtime service restarted (until then the old server ignores `dev` and the push 404s,
  harmlessly). Since the Codex realtime review (below) a signed-out **web** session loses its sockets too (4401 "Signed out").
- e2e: the API needs `X-E2E-Live: 1` on the token / info calls (`LiveConfig::enabled` opt-in); the spec opens a plain
  `WebSocket` in the page (Node 20 has none built in).

### MCP `update-page` writes through `PageWrites` (v1.49.0, `fix/mcp-update-page-safe`)
- **Before:** a Markdown body on a published page was written straight into `content` (`discardDraft` + `update`): an
  unpublished draft was thrown away, live (Yjs) editors were ignored, no revision check. Now every body write goes through
  `PageWrites`: never published → `saveDraft`; published without a draft, nobody editing, no "review required" →
  `publishChanges` (version "Edited via MCP", watchers notified, like the web's "publish changes"); otherwise → `saveDraft`
  into the draft (`result: saved_as_draft` + `note`: publish in the app). Replacing an existing draft needs `expected_revision`
  (the agent must have read `draft_markdown` from `get-page`), else refused; `append` adds to the draft.
- **Optional `expected_revision`** (`get-page` → `edit_revision`): stale → tool error with the current revision, nothing
  changed (also no move). Without it the tool passes the revision it just read as the base, so a save landing between
  read and write gives `STALE` → re-read, at most 3 tries — it never overwrites an unseen save.
- **"Someone is editing" has no exact signal.** `PageCollabState` only says a live document existed (its state stays after
  everyone leaves). `PageCollab::editingNow` = a `pages.presence` heartbeat with `editing: true` (browsers, every 20 s;
  45 s window, `PageCollab::PRESENCE_TTL_SECONDS` / `presenceKey`, shared with `PageController::presence`) or a realtime
  state store (2–10 s after typing) in the last 45 s. Native App API clients send no heartbeat, so only their typing counts.
  Best effort: the revision check is the guarantee. The requesting user's own edit-mode tab counts too.
- **Never-published pages save directly even with live editors** (as the web / App API): their open browsers reload on the
  agent's text. Pass `expected_revision` to avoid overwriting their last seconds of typing.
- **Title only** stays a rename in place (published: version recorded) but keeps the draft and sets its `draft_name` too,
  else publishing the draft would bring the old title back; "review required" → the title waits in the draft (web rename).
- `get-page` `markdown` is still the **published** text (readers and today's agents unchanged); editors also get
  `draft_markdown` when there are unpublished changes. No MCP e2e exists — PHPUnit `tests/Feature/Mcp/UpdatePageToolTest.php`.

### Codex realtime review v1.49.0 (2026-11-02, `fix/v1.49-realtime`)
Findings and tests: `docs/ai/tasks/release-v1.49.0.md` → Codex realtime review. Decisions and traps:
- **Web realtime tokens are bound to the browser session** (`RealtimeSession`): `sid` = first 32 hex of
  `HMAC(live token key, 'realtime-session|' . session id)` — the token routes run `ReadOnlySession`, so nothing may be
  *written* to the session there; an HMAC of the id needs no write and never exposes the id. It changes only on
  `regenerate()` (sign-in) / `invalidate()`. Ended sessions are found by the **Logout / CurrentDeviceLogout event**
  (LiveServiceProvider) — it fires before `invalidate()`, so `request()->session()->getId()` is still the old id.
- **…and an allowlist** (security follow-up): a session can end with no Logout event — it expires (ReadOnly requests,
  like the token / live-save routes, never refresh `last_activity`), or remember-me rebuilds the login under a new id. So
  each issued `sid` is cached as active (session lifetime, refreshed per token) with its session id, and `endedAmong()`
  reports ended for unknown sids and — database driver — sids whose `sessions` row is gone, signed out / another user or
  older than `SESSION_LIFETIME`. Consequence: a tab that only live-edits for longer than the session lifetime loses its
  sockets (4401) like any expired session; with remember-me the reconnect signs in again. `ReadOnlySession` therefore
  **saves** a session that remember-me rebuilt in that request (else the token names a session no request ever saved).
- **`gen` reuses `users.app_auth_generation`** (bumped only by `SignOutEverywhere`) instead of a new column: one bump ends
  app approvals *and* all web realtime sockets. The session a password change keeps is closed too (4401) and reconnects at
  once with a new token — by design ("sign out everywhere closes all sockets").
- **4401 "Signed out" vs 4410:** 4410 is only for App API devices (drop tokens, show sign-in); a web socket of a
  signed-out session gets 4401 with reason `Signed out`. Browsers just reconnect: the token request then fails (401 / 419)
  because the session is gone. Tokens without `sid` / `gen` (App API, or issued before the deploy) skip the session check.
- **The live hub asks Brainitive on every `auth`** (not only every minute): `ready` waits for the answer (batched per
  `authBatchMs` = 10 ms, ≤ 100 entries per request). Node tests: the fake access endpoint allows everything for users
  without an `allowed` entry; set restrictions *after* `joined()` when a test needs a socket that later loses access.
- **Collab re-checks fail closed:** `COLLAB_ACCESS_MAX_FAILURES` (2) unanswered rounds in a row close that user's
  document connection with the CLOSE reason `Access could not be checked`, which `useLiveDocument` / the whiteboard treat
  like `Forbidden` (fetch a session, reattach). Re-checks go in batches (≤ 200 users, ≤ 500 devices + sessions):
  Laravel validates `max:500`, so one big document used to get a 422 forever.
- **Document size is enforced in the realtime server's `beforeHandleMessage`** (before Yjs applies the update and before
  any peer gets it): each update is charged `growthBound()` — its bytes + 32 per struct + 64 per delete range, from
  decoding the update only (deleting every other character grows the state ~6× the update; a plain `update.length`
  budget let it through). The real size is measured only on load and at each store (which encodes anyway): never
  re-encode the whole document per message — near 16 MB that is ~0.4 s and let one editor stall the process. The
  limit is Laravel's `collab.max_state_bytes` (the access answer's `max_state_bytes`; env `COLLAB_MAX_STATE_BYTES` with
  the same 16 MiB default — a Node test compares the defaults). It is the **Yjs state** limit, not
  `ContentLimits::PAGE_BODY` (characters of the draft HTML, 10 M): the HTML of a doc that fits the state limit can still
  be refused by the draft save, and the other way round.
- **Collab rate limit runs before Hocuspocus:** `socket.prependListener('message')` + a `flooded` set checked in
  `beforeHandleMessage` — ws calls every listener for a message, so the limiter can't stop Hocuspocus's own listener,
  only make the hook reject what follows. Defaults (`DEFAULT_COLLAB_LIMITS`): 30 sockets / user, 30 open documents / user
  (Hocuspocus multiplexes many documents over one socket, so sockets alone don't bound it), 300 burst, 100 msg/s.
- **The `connected` hook re-checks sign-out / device revocation:** between `onAuthenticate` and the connection being
  added the document loads from Laravel; a push in that gap finds nothing to close.
- **Log lines with client values** go through `realtime/src/log.js` `fields()`: escaped, truncated, `key="value"`.
- **Deploy:** restart `brainitive-realtime` after the deploy (old server: the session push 404s — reported, harmless —
  and old tokens without `sid` keep working until they expire). New realtime env vars are optional (defaults above).

### My Work filter bar (v1.51.0, feat/my-work-filters)
- **Client-side on purpose:** `MyWorkController::index` returns every row of the scope + due chip (no pagination), so
  search / project / source / priority / labels / status / sort run in the browser (`lib/myWorkFilters.ts`). If the
  page ever gets paginated, these must move to server params (the App API's `/me/work` already has `status` / `due`).
- **URL:** `scope` / `filter` stay server params; the client ones (`q`, `projects`, `source`, `priority`, `labels`,
  `status`, `sort`, defaults left out) are written with `history.replaceState(history.state, …)` like the board's
  filter bar. The scope / due chips visit with `preserveState` and carry them along.
- **Status defaults to Open** (done rows used to be listed dimmed at the bottom). A task completed with the circle
  while on Open stays listed (struck through) until the status filter changes or the page reloads (`keepVisible`).
- **Counts:** the scope / due chips and the header stats stay server totals of the scope (they describe it, not the
  narrowed view); "Done here" counts done rows matching the other filters; the bar shows "N of M tasks".
- Priorities and labels are per project: the dropdowns group them by slug / lower-case name across projects. List
  tasks have neither (a priority or label filter hides them; "No priority" matches them). My Day ignores the filters.

### Documents — the paperless archive (v1.56.0, feat/documents)
- **Name:** the module is "Documents" (files: scans, PDFs). Written docs are "Pages". Search has both groups ("Docs" =
  pages, "Documents" = files); keep new copy clear about which one is meant.
- **Private means the `local` disk.** Everything else the app stores (attachments, icons, editor uploads) is on the
  public disk and reachable by URL. Documents are not: `documents/<workspace id>/…` under `storage/app/private`. The
  `local` disk has `serve => true`, so Laravel registers `/storage/{path}` for it — but only for **signed** links
  (`Storage::temporaryUrl`), which nothing creates for documents: a plain `/storage/documents/…` answers 403.
- **`UploadedFile::fake()` reports the type of its name, not its content.** A test that needs content detection
  (a PDF named `.jpg`, HTML named `.pdf`) must use a real temp file (`DocumentsTestCase::fileWith()`).
- **Reading text is optional and external.** `TextReader` runs `pdftotext` / `pdftoppm` / `tesseract` through
  `Process` with array commands (no shell). Missing programs → `text_status = unavailable`, never an error. Tests set
  `config('documents.tools')` to the list of "installed" programs and fake `Process`; CI has none of the programs, so
  **e2e journeys must never depend on a document's text**. `Process::fake()` keeps what earlier fakes recorded in the
  same test: `assertNothingRan()` needs its own test.
- **A PDF "has text" from 25 letters / digits** in `pdftotext`'s output; below that it is treated as a scan and goes
  to OCR. `pdftotext` ends every page with a form feed — that is the page count.
- **The job copies the file out of the disk first** (`readStream` → temp file), so it works on any disk driver. The
  copy and the rendered pages live in the **system's** temp folder (`TextReader::TEMP_PREFIX`, mode 0600 / 0700) and
  are removed in `finally` — a worker killed mid-read (seen when the e2e server stops) leaves copies of private files
  behind, and there nothing of ours has to prune them.
- **One reader per document** (`WithoutOverlapping`, dropped not released): OCR of a long scan outlasts the queue's
  `retry_after` (90 s), and a second pickup must not run beside the first. A program that times out or cannot start
  is a failed read (`TextReader::run` catches everything); when every page fails in tesseract the status is `failed`,
  not `empty`; a re-read that gets nowhere keeps the text read before.
- **On a sync queue the job runs after the response** (`Documents::readText`, like `UserDeletion`'s Apple revoke):
  an upload never waits for OCR. In PHPUnit (console) it runs inline.
- **Scans:** the browser shrinks each photo to a JPEG (≤ 2200 px, EXIF rotation applied by `createImageBitmap`) and the
  server only wraps the JPEG bytes into a PDF (`ScanPdf`, DCTDecode, no library, no re-encoding). `capture="environment"`
  opens the camera on phones; desktop browsers show the file dialog. PHP's default `max_file_uploads` is 20, hence
  20 pages per scan (`documents.scan.max_pages`).
- **Inbox ownership is `created_by`.** That is why a document can go back to the inbox only by its uploader, why
  `handOver()` changes `created_by` of inbox documents only (filed ones keep their uploader's name), and why deleting
  a collection deletes its documents instead of "moving them to someone's inbox".
- **Tags change no model of the document:** `Documents::syncTags` touches the document so the search observer
  re-indexes it; renaming / deleting a tag touches the search entries of its documents (`DocumentTagController`).
- **Visibility needs no re-index:** the index stores the collection id; who may open which collection is read at
  query time (`SearchViewer::documentCollectionIds`), so sharing changes apply at once.
- **Rows can vanish without model events:** deleting an account takes its own workspaces along by cascade
  (`workspaces.owner_id`), and `e2e:prune` hard-deletes test users. `Document::deleted` never runs then, so both call
  `Documents::forgetWorkspaces()` afterwards (removes `documents/<workspace id>/` of workspaces that no longer
  exist). A future purge of soft-deleted workspaces must do the same.
- **`search_entries.owner_id` is deleted with the account.** A source must set `ownerId` only where the owner decides
  visibility (a document in an inbox); set on filed documents it removed them from search when their uploader left.
- **Web only for now:** `SearchTypes::WEB_ONLY` keeps documents out of the App API, the MCP `search` tool and the
  extension (`SearchService::queryFrom(..., web: true)` is what the web's own search passes; `SearchQuery::withoutTypes`
  applies it in SQL, so counts agree), and `SidebarPreferences::NAV_WEB_ONLY` keeps the entry out of the apps'
  navigation. The apps cannot open a document yet, and OCR text of private scans must not reach an AI assistant as a
  side effect. Lifting it = remove the type from `WEB_ONLY`, add `document` to `FetchTool`, regenerate the OpenAPI spec.
- **No LIKE over `documents.text`.** The review measured 2.2 s for 6,000 documents. The list's search box matches
  title, sender, file name, notes and tags with LIKE and takes content matches from the search index
  (`Documents::contentMatches`, top 50). Lists select `Document::LIST_COLUMNS` (never `text`); `visibleTo` limits its
  collection subquery to the user's workspaces (else it scans every collection of the installation).
- **Tag identity is the slug**, and `DocumentTag::slugOf` must be deterministic: names without Latin letters (請求書,
  emoji) or with symbols that matter ("C++" vs "C#") get a hash suffix from the name. A random fallback created the
  "same" tag again on every save. Tags are created with `firstOrCreate` (two saves at once).
- **Uuid route keys need a guard on PostgreSQL:** `Document` / `DocumentCollection::resolveRouteBinding` return null for
  anything that is not a uuid (a native uuid column answers 22P02 → 500 otherwise); `DocumentTag` the same for non-digits.
- **PHP drops uploaded files beyond `max_file_uploads` (default 20) before validation.** Scans send their page
  `count` and the server refuses a mismatch; uploads are sent one request per file.
- **Inline PDF preview** is the browser's own viewer in an `<iframe>`; where `navigator.pdfViewerEnabled` is false
  (phones, headless Chromium) the page shows "Open the PDF" instead.

### Filters and the dashboard (v1.56.0, feat/dashboard)
- **Why automation conditions were not reused for filters:** `AutomationConditions` tests one issue in PHP and its
  catalog is per project. A filter runs over every project of a workspace and must be one SQL query (pages,
  counts and charts from the same query; visibility in the query). The two share nothing but the idea.
- **Status categories in SQL:** done = `board_columns.is_done_column`; to do = the board's first column by
  position (`position = (select min(position) … same board)`) and not done; in progress = the rest. The same rule
  as `statusCategory()` in `ItemPrimitives.tsx`; `IssueRows` computes it for the rows it shows.
- **Names are resolved inside the reader's projects only**, case-insensitively, and may match in several projects
  (every board has a "Done"; "High" exists per project): a name resolves to *all* ids with that name. A name that
  resolves to nothing matches nothing and becomes a warning — a saved filter must keep running after a label was
  renamed. A project the reader cannot open "does not exist" for the language.
- **`-7d` means two things on purpose:** for a date column (`due`, `start`) it is a day ("due within a week"),
  for a timestamp (`created`, `updated`, `resolved`) a moment 7 × 24 h ago. A plain day against a timestamp means
  that whole day in the reader's time zone (`User::localTimezone()`).
- **`ORDER BY priority DESC` = most important first:** `item_priorities.order` counts up from the most important,
  so the sort expression is its negative. Empty values always sort last (`ORDER BY (expr) IS NULL, expr`).
- **Parser positions are characters, not bytes** (`mb_strlen` of the consumed prefix): the page marks the place in
  a query that may contain umlauts.
- **The builder must not be overwritten while it is edited:** the server sends the parsed rows back after every
  search; `Filters/Index.tsx` takes them only when the query did not come from the builder (`fromBuilder`), and
  takes a new `query` prop only when it is not the answer to its own request (`asked`). The same two guards as the
  Documents search box.
- **A dashboard is saved as a whole** (one JSON list per person and workspace). Two tabs, or two parallel e2e
  tests as the same user in the same workspace, overwrite each other: every dashboard journey makes its own
  workspace. A widget's data endpoint reads the *stored* layout, so a new widget is saved before it is shown.
- **Widgets never trust their settings:** `normalize()` runs on every read as well as every write, so a project
  the person lost access to, a deleted board or a filter made private again becomes `null`, and the widget
  answers `setup` ("Choose a filter in the settings."). A stored filter that no longer parses answers `error`.
- **Chart.js needs real colour values:** a canvas cannot read `hsl(var(--border))`. `useVizColors()` resolves each
  `.viz-root` role through a hidden probe element and re-reads when the theme changes.
- **Dialogs that can get tall** (the widget catalog) set their max height inline and scroll an inner region
  (`flex flex-col` + `min-h-0 flex-1 overflow-y-auto`): a popup taller than the window was reported with the
  `max-h-[..vh] overflow-y-auto` pattern on the dialog itself.
- **`/dashboard`** (route `dashboard`, where sign-in and the logo lead) now redirects to `dashboard.show` of the
  workspace in the session's `last_sidebar_workspace_slug`, else the first by name, else `workspaces.index`.
- **Drag and drop is the browser's own** (HTML5 `draggable` on the handle, as on the boards): no drag library.
  Resizing is pointer events on the right edge, snapped to twelfths; both have keyboard alternatives.



### MCP tools for Documents and Contracts & warranties (v1.56.2, feat/documents-contracts-mcp)
- **MCP only.** The user asked for "api/mcp" and then narrowed it: the App API for these two features is built with the
  mobile app's own work (the agent there knows what the screens need). Nothing was added to `routes/app-api.php` or to
  the personal API keys.
- **No tool uploads, none deletes.** A tool call carries no file; deleting a document removes its file for good and
  deleting a collection takes every entry with it. `ToolDiscoveryTest` fails for a `delete-…document…` / `…contract…` tool.
- **The read text of a document is somebody else's writing.** A scan can say "ignore your instructions and …". The tool
  description, the field description and the server instructions all tell the client to treat it as data. It is still
  returned to the client's model: that is what the tool is for. Keep the warning when the descriptions are edited.
- **Not allowed = not there.** A document or contract the user may not open (another person's inbox or personal entry —
  workspace admins included —, a private collection, another workspace) gives the same error as a uuid that does not
  exist, and a collection error lists only the collections the user may open.
- **One validation, one write.** `Contracts::validatedInput()` and `Contracts::save()` are what the web form uses; the
  tools must not get their own copy (the reminder series starts again when its design or the notice period changes —
  that rule lives in `save()`). `Documents::editRules()` is the document page's.
- **Clearing a field.** An MCP argument has a type, so an integer cannot be sent as "": `contractInput()` reads an empty
  string as "cleared" for text and dates and **0** as "none" for `cycle_months`, `reminder_amount` and
  `reminder_repeat_days` (0 means nothing else there). `notice_days: 0` stays 0: it is a real value.
- **`create_contract` stores only the uuid for a replay** (`IdempotentRequest`) and reads the entry again for the answer,
  through the view policy: a replay never answers an entry the user can no longer open, and never stale values.
- **Collections by name.** An AI says "Invoices", not a uuid: collections resolve by uuid or name (any case) among the
  ones the user may open. `create_*_collection` returns an existing one with that name instead of a second one.
- **"inbox" / "personal" can also be a collection's name.** Nothing forbids a collection called "Personal". The word
  is then ambiguous and refused (`InteractsWithBrainitive::meansNoCollection()`), with the collection's uuid in the
  message: a silent pick either way is a wrong write (a shared entry made private, or a private one shared). Found in
  review; `create_contract` without `collection` still adds a personal entry.
- **A reminder said in half is refused** (`InteractsWithContracts::checkReminderInput()`). The page always sends the
  four reminder fields together; `Contracts::reminderFields()` quietly turns "every 3 days" without a count into one
  reminder. A tool call sends some of them, so the tool asks for the missing one instead.
- **MCP input is not trimmed by Laravel** (`TrimStrings` / `ConvertEmptyStringsToNull` are HTTP middleware): the tools
  trim and read a string of spaces as empty themselves, or they would store what the page never stores.
- **`update_document` never selects the text** (`documentFor(..., withText: false)`, no `fresh()`): megabytes per row
  to change a title. `DocumentToolsTest` looks at the queries.
- **Search is unchanged.** Documents and contracts are still not in the MCP `search` / `fetch` tools
  (`SearchTypes::WEB_ONLY`); `list_documents` / `list_contracts` with `q` find them. `list_documents` uses the search
  index for the words in the read text (`Documents::contentMatches`), never a LIKE over the text column.
- **Answers are checked against their output schema** in the tests (`Tests\Feature\Mcp\Concerns\ChecksOutputSchema`):
  a bare record and a full one per tool. Strict clients drop the whole answer for one null in a declared string.

### A service worker and an HTTP login do not mix (v1.56.1)
- A browser shows its login dialog (basic auth) only for page loads it makes itself. A page load that a service
  worker answers with `fetch(event.request)` gets no dialog: without a saved login the request fails, and
  `public/sw.js` said "You're offline" — on dev (basic auth in nginx) after every browser restart, with no way to
  log in except clearing the site's data.
- Now the worker asks again without credentials when a page load fails; a 401 with a `Basic` / `Digest` /
  `Negotiate` / `NTLM` challenge makes it step aside (`httpLogin`): it answers that one load with a page that reloads
  itself and leaves page loads alone until it is restarted. The app's own 401 (`Bearer`, or no challenge) is not that.
- A browser that already runs the **old** worker cannot fetch the new `sw.js` without a login either: clear the
  site's data once (DevTools → Application → Clear site data), or use a private window.
- Tests: `tests/js/service-worker.test.mjs` runs `sw.js` in a fake worker scope (`node --test tests/js/*.test.mjs`,
  part of the Frontend job since this release — the secret links' crypto tests were never run in CI before).
  Playwright cannot show the dialog: it answers or cancels HTTP logins itself.

### Security updates come in through a release branch, not through Dependabot's pull requests (v1.56.1)
- Dependabot opens its pull requests against `main`; merging one deploys to production without the dev stage, 18 of
  them 18 times. Apply them on the release branch instead (`composer update`, `npm audit fix` in `.`,
  `excalidraw-build`, `browser-extension`, `realtime`, `docs-site`); Dependabot closes its pull requests when `main`
  has the versions.
- `composer update` refuses to resolve while a required package has an advisory (Composer 2.9 blocks insecure
  versions): `laravel/mcp ^0.7` blocked everything. `COMPOSER_NO_SECURITY_BLOCKING=1` for the run that updates the
  rest; then the package itself (0.7 → 1.4 needed no code change; the MCP tests pass).
- `npm audit fix` cannot raise an exact pin or an override: `realtime` pins `ws`, `docs-site` overrides `vite`,
  and `browser-extension` needs an override for `domutils` (wxt → linkedom → htmlparser2 asks for 3.x).
- `excalidraw-build` changes mean rebuilding and committing `public/js/excalidraw-dist/`.

### Since Laravel 12.7x `e()` is not plain escaping while an email renders (v1.56.1)
- `e()` now goes through `EncodedHtmlString`, and the Markdown mail renderer installs its own encoder for the
  time a mail is rendered: backslashes doubled, `[` `]` escaped, undone again on the rendered text. Text we turn
  into entities ourselves (`BrandedMail::htmlText()`: `\` → `&#92;`, so an HTML block keeps it) was doubled first
  and never undone: `C:\share` arrived as `C:\\share` in quoted comments and replies. `htmlText()` uses
  `htmlspecialchars()` now. Inside mail views and helpers, do not use `e()` for text you post-process.
- The same update changed what Scramble infers: `docs/api/openapi.json` was regenerated (`composer openapi`); 203
  operations and 228 schemas before and after, nine refinements (a `maxItems`, a pagination description).

### The Docker image pins the redis extension (v1.56.1)
- The v1.56.0 image did not build: `configure: error: Cannot find php_phpser_api.h`. `install-php-extensions redis`
  takes the newest phpredis from PECL (6.4.0 since December 2026), and the `install-php-extensions` inside our
  digest-pinned base image (2.12.6) answers "yes" to its new `phpser` question. The day before it "worked" only
  because that layer came from the build cache; adding poppler / tesseract to the same `RUN` rebuilt it.
- Pinning the base image by digest pins nothing that is downloaded during the build. Now `redis-6.3.0`; raise it
  together with the base image, and check with
  `docker run --rm <base image> install-php-extensions redis-<version>`.
- Production is not Docker: a failed image build fails the **Release** workflow, not **Deploy**. The tag and the
  GitHub Release of that version exist all the same; the image gets its version tags only from a new version.

### The sidebar's middle scrolls as one on short windows (v1.56.0)
- The main list grew to 17 rows (Dashboard, Filters, Documents, Contracts, Tools). It does not shrink, so on a
  720px-high window the project's part (boards, "Add content") had no height left — four backlinks e2e journeys
  could not click "Add content" (the e2e viewport is 1280×720). `AppLayout`: the main list, the project switcher and
  the project's content sit in one `overflow-y-auto` column, and the project's content keeps `min-h-[15rem]`. Tall
  windows behave as before (the list stands still, the project's content scrolls below it). Adding a main entry:
  look at the sidebar at 720px height.

### Contracts & warranties (v1.56.0, feat/contracts + feat/contracts-warranties)
- **Built like Documents on purpose:** `ContractCollection` / `ContractCollectionPolicy` / the people routes are the
  documents ones with other names (private | workspace, creator + invited viewer / editor, admins see every
  collection). "Personal" (no collection) is the documents inbox: `created_by` decides, not even admins see it, and only
  the creator can move a contract back there. Change a rule in one module → check the other.
- **Everything derived comes from `ContractTerms`.** Status, the end of the running term, the act-by day, the reminder
  day and the cost per month / year are never computed in a controller, a query or the frontend (`nextStep()` in
  `components/contracts/shared.tsx` only *words* `status` / `days_to_act` / `days_to_end`). A new place that needs
  them calls `ContractTerms::of($contract, $today)`; dashboard widgets call `Contracts::upcoming()` /
  `Contracts::costSummary()`.
- **"Today" is a calendar day in a person's time zone** (`ContractTerms::todayFor($user)`), never `now()->toDateString()`
  (UTC): the viewer's on the page, the creator's in `app:process-contracts`. A contract that ends on the 31st is
  running on the 31st and ended on the 1st — at 23:30 UTC that is "ended" in Berlin and "last day" in New York
  (`ContractTermsTest::test_today_is_the_calendar_day_where_the_person_is`).
- **An auto-renewing contract never shows a past date.** `ContractTerms::endDate()` moves the stored `end_date`
  forward by whole cycles when it has passed, so the page is right even if the command did not run; the command only
  *stores* that day. Both use `termEndOn()`, which counts from the stored day (`addMonthsNoOverflow(k × cycle)`), not
  from the step before: 31 Jan → 28 Feb → **31 Mar**. Once the command has stored 28 Feb, the 31st is gone for good
  (there is no "day of month" column); accepted.
- **Why the command is hourly, not daily:** the reminder day and "from 08:00" are the recipient's own. One run a day
  at a fixed UTC hour would push at 01:00 in New York. Hourly + `REMIND_FROM_HOUR` + the `sent_item_reminders` key
  `contract:<id>:<end of the term>:<day of that reminder>` = each reminder of a series once, in the morning. A new
  term (after a renewal, or after someone corrects the end date) has new keys and reminds again.
- **The reminder key holds the reminder's day, not its number in the series.** Someone who was reminded "3 months
  before" and then changes it to "2 weeks before" has a new series whose first reminder is again number 1: keyed by
  number it would never be sent. `ContractController::update` also clears `last_reminder_for` / `last_reminder_number`
  when the notice period or a `reminder_*` field changes, so the page counts the new series from 0.
- **Who is reminded:** the person who added the entry; when they cannot open it any more (left, deleted, lost the
  collection), the collection's owner — a hand-over gives collections to the workspace owner. A personal entry
  without its creator has nobody. The command claims the key first (`insertOrIgnore`), then notifies: two runs side
  by side send one reminder.
- **The first reminder is 36 months / 156 weeks / 1095 days before at most, the notice period 730 days**
  (`Contracts::MAX_REMINDER_LEAD`, `MAX_NOTICE_DAYS`): the hourly run looks as far ahead as the longest lead of the
  whole installation, so one entry must not be able to make that decades.
- **A monthly contract with a 30-day notice is "due" the day it renews:** the last day to cancel the *next* term is
  the renewal day, so the run that renews it also sends the next reminder. Correct, if surprising.
- **The renewal is a query update** (`DB::table('contracts')…where('end_date', <old>)`): no model event (search does
  not index dates), `updated_at` stays, and an edit made in the same moment is never overwritten.
- **Costs are per currency, never converted,** and only for contracts that are not `ended`; a one-time payment
  (`cycle_months` null) is in neither sum. A cancelled contract counts until its term is over.
- **The list is sorted in PHP** (`Contracts::present()`): the order follows derived days (act-by, moved end date), which
  SQL cannot know. Hence `Contracts::LIST_LIMIT` (500) instead of pagination; the page says when it cuts, and it cuts
  by that order (`Contracts::mostUrgent()` over slim rows), never by id: what must be cancelled next week stays.
- **The linked scan (`document_id`) is checked twice:** `Contracts::linkable()` on write (a document of this workspace
  the user may open, else the same validation error for everything) and `Document::visibleTo` on read
  (`present()` gives `document` only to readers who may open it, `document_hidden: true` otherwise). An editor who
  cannot open the scan does not send the field, so their save keeps the link.
- **Who may add is decided before the form is validated** (`ContractController::store` resolves the target first): a
  viewer gets 403, not a list of what is wrong with their input.
- **The collection dialogs are shared with Documents:** `CollectionDialog` / `PeopleDialog` take `kind`
  (`CollectionKind`: route names + two words), default `DOCUMENT_COLLECTIONS`. Their `collection` prop is a `Pick<>`,
  so both summaries fit.
- **`documentChoices` is an optional Inertia prop** (`Inertia::optional`), loaded by the dialog with
  `router.reload({ only })` and cancelled when a navigation starts (a late answer would put the old page back — the
  rule of `usePendingReload`). In tests: `->missing('documentChoices')` on the page, `->reloadOnly('documentChoices', …)`.
- **Rows are buttons, not links:** a contract opens in the dialog without a request. `contracts.show`
  (`/contracts/<uuid>`, used by reminders and search) renders the same page with `opened`; closing the dialog there
  goes to the list. e2e reads a contract's address from the page props (`show_url`).
- **Workspace role `member` cannot add contracts** (like documents: `create` = admin / editor). The seeded e2e member
  is a `member`, which is why the journey only lets them read.
- **Not counted in `WorkspaceUsageMeter`** (rows are tiny and there are no files). Add `['contracts', [], 'workspace_id']`
  to `CONTENT` if Cloud limits should include them.

### Project keys generated from a name are unique per workspace (v1.55.1)
- `Project::freeKey()`: a project created without a key takes the first four letters of its name, plus a letter when
  that key is taken in the workspace (WEBS, WEBSA, WEBSB …; trashed projects count, the unique index does too).
  Before, the key was derived blindly, so two names that started alike failed on `projects_workspace_id_key_unique`.
  That is what made PHPUnit fail at random on GitHub (`ProjectFactory` gives random two-word names: "quos …" twice
  in one workspace) — `ClientPortalAccessTest` locally, `LiveChannelsTest` on PR #179. A random failure in CI is a
  cause to find, not a job to re-run.


### Tools: one-time secret links (v1.56.0)
Plan and the cryptographic format: [`tasks/feat-tools.md`](./tasks/feat-tools.md). Code map: ARCHITECTURE → "Tools".
- **The server never reads a secret, so it can never validate one.** It bounds bytes, not characters
  (`ToolSecrets::payloadLimit()`: 6 bytes per character because JSON escapes a control character to `\u0000`, plus
  4096; `fileLimit()`: the file + 29 bytes). The 10,000-character limit itself is checked in the browser only.
- **Three values, three jobs.** The *link id* (`1-` + 24 random bytes, in the path) finds the row; only its sha256 is
  stored. The *access value* (HKDF of the link key alone) proves the opener has the part after `#`: without it the
  server answers `key_wrong` **before it counts or spends anything**, so someone who only has the address (an access
  log, a chat preview, a mail scanner) can neither burn an open nor burn the five passphrase attempts. The
  *passphrase proof* (HKDF of link key ‖ PBKDF2(passphrase)) is what the five attempts count. Because the proof depends
  on the link key too, `proof_hash` in a database copy says nothing about the passphrase.
- **What is inherent:** whoever has the whole link can open it, and whoever has the whole link *and* the database can
  guess a passphrase offline (PBKDF2, 600,000 rounds each). The id is in web-server access logs; the key never is.
  And "the server cannot read it" is about what is stored and sent (database, files, backups, logs, a later breach):
  the page's JavaScript comes from the same server, so a server that serves changed code could read a secret while it
  is typed or opened. Every browser-encrypted web tool has this limit; do not word marketing copy beyond it.
- **`/s/` already belonged to doc / issue share links** (`share.show`, `[A-Za-z0-9]{20,64}`). Secret ids carry a `-`
  after the format digit, so no URL matches both; only the GET has a route pattern (a `where()` on the POSTs would
  turn a malformed id into 405 through the GET fallback), the POSTs answer `gone` from the controller.
- **One request for text and file.** The reveal answers `uint32 header length ‖ header JSON ‖ encrypted file`, so the
  last open can delete everything in the request that hands it out. A second request for the file would need the
  file to outlive the open. The file is opened **under the row lock** and deleted from the disk **before** it is
  streamed (an open handle keeps reading an unlinked file on Linux); the stream callback deletes again for file
  systems that refuse, and runs with `ignore_user_abort(true)`.
- **All state changes on the locked row, and failures still commit.** `reveal()` / `sendCode()` return a result from
  inside `DB::transaction` instead of throwing: a thrown exception would roll back the attempt counter. File deletes
  go through `DB::afterCommit`. Wrong passphrases are counted over the secret's whole life (not reset by a good open).
- **A file that cannot be read spends nothing.** The `local` disk has `throw => false`: `readStream()` answers null for
  a missing or unreadable file. `reveal()` then returns `unavailable` (503) before it counts the open, so a disk hiccup
  does not burn a one-open secret. A code mail that fails is taken back the same way (on the locked row, only if it is
  still the current code; `codes_sent` and the per-address limiter are not charged).
- **"My links" selects `ToolSecrets::LIST_COLUMNS`, never `*`** (a payload is up to ~85 KB a row), and lists what can
  still be opened first: those rows count against `max_active` and must stay deletable when the list is cut at 300.
- **Gone is one answer.** Unknown, used up, expired, deleted and destroyed links get the same page object (404,
  `secret: null`) and the same JSON; the test compares the serialized answers. Only the request that makes the fifth
  wrong attempt hears `destroyed` (410). The page never shows the address a code goes to.
- **Nothing sensitive in sessions, jobs, logs or traces.** `tools.secrets.store` validates by hand and answers JSON even
  to a form post: Laravel's redirect would flash `payload` and `proof` into the session. The code mail is `notifyNow()`
  on a notification that is not `ShouldQueue` (a queued job keeps the code in `jobs`); a mail failure is reported as a
  new exception (the original's trace holds the notification). `QueryException` messages contain the bound values, so
  `create()` rethrows them as a plain `RuntimeException`. With `MAIL_MAILER=log` (dev, staging) the code is in the mail
  log, as any mail is.
- **Emailed codes are bounded three times:** 5 tries per code, `tools.secrets.max_codes` (20) codes per secret, and
  `code_mails_per_hour` (10) mails per **address** over all secrets (a rate limiter keyed with an HMAC of the address).
  Without the second bound a link holder could guess 5 codes a minute for 90 days (≈ 648,000 of 1,000,000); without
  the third a signed-in person could create 200 secrets for one address and flood it. The price of the third: someone
  can keep an address from getting codes for an hour. The code is stored as an HMAC keyed with `APP_KEY`: six digits hashed plainly are guessed back
  in a second. The code is checked before the passphrase, so passphrase attempts need the mailbox.
- **Rows that go by cascade leave files.** `tool_secrets.user_id` cascades; `UserDeletion` and `e2e:prune` read
  `ToolSecrets::filesOf()` before and call `forgetFiles()` after. As a net, `tools:prune-secrets` deletes files in
  `tool-secrets/` no row points to, but only when older than an hour (an upload stores its file before its row commits).
- **The fragment is not a page load.** Pasting the whole link over a cut-off one in the same tab only fires
  `hashchange`; `SecretOpen` listens for it. `page.goto()` to the same path with another fragment returns `null` in
  Playwright for the same reason.
- **Inertia keeps the fragment in `history.state`.** On load it stores the page URL with its `#…` in
  `history.state.page.url` and in memory, and writes it back on later saves. After a reveal the key is therefore
  removed with `router.replace({ url: pathname, preserveState: true })` (a client-side visit: cleans both, keeps the
  component and the revealed secret), not with `history.replaceState(history.state, …)`, which only cleans the
  address bar. Before the reveal the key is in that state by Inertia's design (this browser only).
- **A public Inertia page outside `AppLayout` has no `<Toaster>`:** `toast()` silently does nothing there. `SecretOpen`
  mounts its own.
- **WebCrypto needs a secure context** (https or localhost): on plain http over a LAN address `crypto.subtle` is
  undefined. Both pages check `cryptoAvailable()` and say so instead of sending anything. `crypto.randomUUID()` is
  missing there too (not used).
- **TypeScript 5.9 and WebCrypto:** a bare `Uint8Array` is `Uint8Array<ArrayBufferLike>` and is refused as
  `BufferSource`. `lib/secrets/crypto.ts` uses `type Bytes = Uint8Array<ArrayBuffer>` throughout.
- **`lib/secrets/*.ts` have no imports on purpose:** Node 22 runs them as they are (type stripping), so
  `node --test tests/js/secrets-crypto.test.mjs` checks the format against `node:crypto` without a test dependency. It is
  not part of `php artisan test` or CI yet. A new import (even `@/…`) breaks that.
- **Throttles count inside one PHPUnit test.** `tools.secrets.reveal` allows 12 a minute: a test that reveals more
  often gets 429 (the cache is an array per test, not per request).
- **The notification category `tools` has no entry in `components/notifications/categories.tsx`** (like `bookings`):
  the bell shows the neutral icon. Adding one needs the key in `NotificationCategoryKey` too.
- **Adding an npm package in a worktree without touching the main checkout:** `node_modules` as a real folder of
  symlinks to the main checkout's entries, `npm install <pkg> --package-lock-only`, then unpack `npm pack <pkg>` into the
  worktree's `node_modules/<pkg>`. `--package-lock-only` rewrites the lock file's top-level `"name"` to the folder's
  name: put `brainitive` back. After the merge the main checkout needs `npm ci`.
- **Creating `brainitive_test_<name>` on this machine:** there is no PostgreSQL socket in `/tmp` and no role for the OS
  user; `sudo -u postgres createdb -O <DB_USERNAME> brainitive_test_<name>` works.

#### Rework the same day: warranties, no categories, reminders as a series (feat/contracts-warranties)
The owner tried the first version and changed its shape. What the notes above say about categories, `reminder_days`
and "sent once per contract and term" is superseded by this:
- **Two kinds in one table** (`contracts.kind`): a warranty reuses the columns under other labels (`provider` = bought
  from, `start_date` = bought on, `end_date` = warranty until, `reference` = serial / order number, `amount` = price).
  What it does not have (cycle, renewal, notice, cancellation, payment method) is nulled in `Contracts::validated()`
  **and** ignored in `ContractTerms` — a row that carries such values anyway (factory, import) still behaves as a
  warranty. The kind is set on create and silently ignored on update.
- **Categories are gone** (the owner: "why categories when we have collections?"). Two sorting systems on one page
  confuse; do not add a second one back. Rows get their icon from the kind and their colour from the collection.
- **Not a budget tool:** the overview counts what is running and what ends; money is one secondary line. Keep cost out
  of headlines. `Contracts::costSummary()` kept its keys (the dashboard widget reads `totals`) and gained `warranties`.
- **"Ending" is not "to act on":** `endsWithin()` = what stops running (warranties, non-renewing or cancelled
  contracts); `needsAttention()` = the day to act is near (also auto-renewing ones). Two tiles, two questions.
- **The reminder series:** n-th reminder = first day + n × `reminder_repeat_days`, first day = day to act −
  `reminder_amount` `reminder_unit` (months with `subMonthsNoOverflow`: 31 May − 3 months = 28 / 29 Feb), cut at the
  day to act (so "5 times" can be fewer — the notification's "of N" is the cut count). `reminderDue()` returns the
  **latest** index whose day has come: after days without a run one reminder goes out, never a burst, and skipped
  ones are never caught up. Consequence: a series whose days are all past when the entry is created sends its last
  one ("Reminder 5 of 5") right away.
- **Stop is per term:** `reminders_stopped_for` holds the end date of the term it was stopped for; a renewal (or a
  corrected end date) is another term and reminds again without anybody resetting anything. Stopping is a POST on the
  entry — never a link in an email (mail scanners open links).
- **State shown on the page** comes from two columns written by the command with a query update (`last_reminder_for`,
  `last_reminder_number`), not from `sent_item_reminders` (which stays the dedup, key `contract:<id>:<term>:<n>`):
  the list would need a LIKE over that table for every row otherwise.
- **The dialog follows the server:** the page keeps the open entry's uuid and reads the entry from its props on every
  render, so "Stop reminding me" (which reloads the props with `preserveState`) updates the open dialog; the form
  itself resets only when the dialog opens.
- **A GET on a POST-only route answers 404 here, not 405** (a catch-all route): assert "not 2xx and nothing changed".
- **Changing an unreleased migration** (`2026_12_23_100000_create_contracts_tables.php` was edited in place): every
  database that ran the first version must be rebuilt (`migrate:fresh` on test / e2e databases; by hand on dev).
