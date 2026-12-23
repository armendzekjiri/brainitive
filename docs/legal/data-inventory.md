# Personal-data inventory (Records of processing — working draft)

> **Status:** engineering inventory written from the code on 2026-10-26 (BRAI-156, release v1.44.0).
> It is the factual basis for the privacy policy, the sub-processor list and the DPA. It is **not**
> legal advice; a qualified lawyer must confirm the legal assessments (see [README](README.md)).
> **Rule:** every new integration, processor, cookie/storage key or retention job → update this file,
> `resources/js/Pages/Privacy.tsx`, `Legal/Subprocessors.tsx` and `Cookies.tsx` in the same PR.

Roles: **C** = we (the operator of Brainitive Cloud) are controller; **P** = we are processor for the
customer (workspace owner), who is controller (Art. 28 GDPR, `/legal/dpa`). Legal bases refer to
Art. 6 (1) GDPR: (b) contract, (c) legal obligation, (f) legitimate interest, (a) consent.

Brainitive Cloud facts given by the operator (2026-10-26): run by an individual (sole proprietor),
name/address not published; contact hello@brainitive.app; app server, backups (separate server) and
Umami (separate server, self-managed) at **OVHcloud**; e-mail delivery via **MXroute**. Data-centre
locations, log/backup/analytics retention: unknown → `config/legal.php` / `LEGAL_*` env.

## 1. Accounts and authentication — C, (b) / (f)

| Data | Where | Retention / deletion |
|---|---|---|
| name, email, password (bcrypt, `hashed` cast), avatar, bio, phone, timezone, preferences, `email_verified_at`, `last_login_at`, `suspended_at`, `terms_accepted_at` + `terms_version` (new) | `users` | until account deletion (hard delete) |
| provider ids `google_id`, `github_id`, `microsoft_id` (`{tid}:{oid}`), `apple_id` (+ encrypted Apple refresh token, only for revocation on deletion) — no other provider tokens or avatars | `users` | with the account |
| session: `user_id`, `ip_address`, `user_agent`, payload, last activity | `sessions` (driver `database`; Docker: redis) | lifetime 120 min, GC lottery |
| remember-me token | `users.remember_token`, cookie `remember_web_*` | framework default ≈ 400 days; social logins always "remember" |
| password reset tokens | `password_reset_tokens` | 60 min; **new:** `auth:clear-resets` daily |
| rate-limit keys (`email|ip`, `oauth-register:<ip>`) | cache store | minutes |
| admin audit log incl. `ip_address` | `admin_audit_logs` | **no automatic deletion** (open item) |
| MCP request log: IP + UA per `/mcp` request (middleware marked TEMPORARY) | Laravel log | log file not rotated by default (open item) |

- No 2FA. Email verification on by default (`require_email_verification`).
- OAuth scopes: Google `openid profile email` (Socialite default); GitHub `read:user user:email`;
  Microsoft OIDC + PKCE `openid profile email User.Read` (id_token only, Graph never called).
- Sign-up: the Terms notice (no checkbox, nothing pre-ticked) on Register and Login (OAuth); the
  accepted version is stored (`LegalInfo::termsAcceptance()`). **Gap:** the homepage sign-in modal
  (Welcome.tsx) has OAuth buttons without the notice — out of this ticket's scope.

## 2. Workspace content — P (towards the account holder: C for the account, (b))

Workspaces, projects, boards/issues (+ history `activity_logs`, no IP, no prune), pages + versions,
whiteboards (Excalidraw; `page_collab_states` Yjs), comments, attachments (public disk, UUID names —
reachable by URL without login), snippets, bookmarks (server fetches page metadata with UA
`Brainitive/1.0`), captures (no prune), plans, task lists, time entries, billing (clients: name,
email, address, VAT ID, notes; billing settings incl. IBAN/BIC; frozen report snapshots), workload,
search index (`search_entries`, Postgres FTS — no external search service).
Documents (v1.56.0, paperless archive): uploaded / scanned files on the **private** disk (`documents/<workspace id>/`,
served only after the view policy — no public URL), with title, sender, document date, tags, notes and the text read
from the file (`documents.text`; read on our own server with pdftotext / tesseract — no external OCR service). Deleted
at once with the document (no trash). Included in the personal data export (`documents.json`, `files/documents/`).
Contracts & warranties (v1.56.0): what a member enters about contracts / subscriptions and warranties (`contracts` with
`kind` contract | warranty, `contract_collections`): name / product, provider / shop, customer, serial or order number,
amount and currency, billing cycle, dates, notice period, link, payment method (free text — a label such as "card
ending 4242", no payment data is processed) and notes; optionally a link to one of the workspace's documents (the
scan, the receipt). No files of their own. Private things of members can be among them (personal entries are visible
to their creator only, not to workspace admins). Reminders (`contract_reminder`) go to the creator through the
notification channels they chose, as often as they set, until they stop them; which reminder went out last is kept on
the row. Deleted at once (no trash). Included in the personal data export (`contracts.json`, `contract_collections.json`).
Soft-deleted rows are **never force-deleted** (open item: purge job / documented trash period).

### 2a. Tools → one-time secret links — C, (b); recipient address (f) (v1.56.0, privacy policy 2.6)

User level: no workspace, no project (`tool_secrets.user_id`). What is shared (a text ≤ 10 000 characters, optionally one
file ≤ 25 MB, with the file's name and type) is **encrypted in the creator's browser** (AES-256-GCM, WebCrypto) before it
is sent. The key is in the link's URL fragment and never reaches the server, so **the server cannot read a secret, a file
or a file name**; format in `docs/ai/tasks/feat-tools.md`.

| Data | Where | Retention / deletion |
|---|---|---|
| ciphertext of the text part | `tool_secrets.payload` | until the last allowed open, the expiry (1 h – 90 d, chosen by the creator), 5 wrong passphrases or "Delete now" — deleted in that same request |
| ciphertext of the file | **private** disk `tool-secrets/<uuid>.bin` (server-made name, no public URL) | with the payload; `tools:prune-secrets` (every 5 min) also deletes files no row points to |
| sha256 of the link id, of the access value and of the passphrase proof; salt; PBKDF2 rounds | `tool_secrets` | hashes of proof with the payload; the rest with the row |
| recipient e-mail address (optional, "only for one address") — **a third person's data** | `tool_secrets.recipient_email`, `encrypted` cast (APP_KEY) | with the payload |
| emailed 6-digit code | only its HMAC (keyed with APP_KEY), 10 min, 5 tries | replaced / cleared on use; the mail is sent at once, never queued (no code in `jobs`) |
| rate-limit key per recipient address (≤ 10 code mails / hour) | cache store, key = HMAC of the address (never the address) | 1 hour |
| label (plain, optional), expiry, allowed / used opens, "notify me", last opened, how it ended | `tool_secrets` | **30 days** after the secret ended (`tools.secrets.retention_days`), then the row is deleted |

- Recipients: no account, no cookie beyond the session cookie of the page, **no IP / user agent stored**, never shown the
  address a code goes to. The pages are `noindex`, `no-store`, `Referrer-Policy: no-referrer`; `/s` has no analytics.
- Mail: the code mail goes to the stored address only (e-mail provider as in §5); "your link was opened" is an ordinary
  member notification (category `tools`) with label and time, never content or anything about the opener.
- Account deletion: rows cascade; `UserDeletion` deletes the files. Export: `secret_links.json` (label, settings, dates,
  state, recipient address of links still open — never ciphertext or hashes).
- Not logged: link ids, ciphertext, proofs, codes (`#[SensitiveParameter]`, database errors rethrown without their SQL).
  **To verify on the running instance:** web-server access logs record the path `/s/<id>` (the id without the key opens
  nothing and cannot spend an open; the key is never in a log).

## 3. Calendars and meetings — P/C (user's own data: C, (b))

`calendar_connections` (encrypted `access_token`, `refresh_token`, `credentials` incl. CalDAV app
passwords and ICS URLs; disconnect nulls tokens + soft-deletes). Google scopes `calendar`,
`calendar.events`, `tasks` (offline); Outlook `offline_access User.Read Calendars.ReadWrite`;
iCloud/CalDAV; ICS fetched server-side (SSRF-guarded). Calendar feed: `token_hash` + encrypted token,
fetch count, no IP. Meetings: attendees `{email,name,user_id}`; invitations sent **by the provider**.
Recipients: Google / Microsoft / Apple (only when connected).

## 4. Web push — C, (b)

`push_subscriptions`: endpoint, keys, `user_agent`, `device_label`, success/error timestamps.
Allowed services: FCM (Google), Mozilla, Apple, Windows (WNS). Payloads encrypted (Web Push).
Expired subscriptions pruned 30 days after `expired_at`.

### 4a. Mobile app (Expo) — C, (b) (v1.50.0; privacy policy § "Mobile app", 2026-11-04)

Source of truth for the app side: the mobile repo's `docs/store/privacy.md`.
`app_devices` per sign-in: `client`, `platform`, `name`, `os_version`, `app_version`, `last_ip`,
`last_used_at`, token hashes, `push_token` (encrypted, optional). Push goes through the **Expo push
service** (650 Industries, Inc., USA) → APNs / FCM, which see the token, title, body and `data.url`
(`SendMobilePush`; token cleared on `DeviceNotRegistered`). Device-only: refresh token in
keychain / keystore, offline cache + outbox + drafts (deleted on sign-out). No analytics / ads /
crash SDKs. Sign in with Apple: `users.apple_id`, encrypted `apple_refresh_token` (only to revoke on
account deletion). Expo safeguard (DPF / SCC) still to be confirmed (`/legal/subprocessors`).

## 5. Email — C (service mails) / P (helpdesk, lead and portal mails)

Outgoing via SMTP (Cloud: MXroute; config also supports ses/postmark/resend; admin-console SMTP
password encrypted). Inbound helpdesk: Postmark / Mailgun forwarding webhooks, or IMAP polling every
minute (mailbox passwords encrypted). `helpdesk_inbound_emails` pruned after 180 days.
Notification email digest (BRAI-429): `pending_notification_emails` holds a member's waiting activity
email lines (title, issue key/title, context, short comment preview, link) for ~60 s; deleted once
sent, leftovers pruned after 7 days. No new recipient or processor.

## 6. AI — P (workspace's instruction)

No platform AI provider and no platform key. Per workspace: OpenAI-compatible endpoint + encrypted key
(`workspaces.settings`). Sent: selected editor/card text (≤50k chars), project name/description,
project health snapshot (titles, keys, milestones; assignee only as boolean), meeting notes text.
MCP (Passport): tokens 30 d access / 60 d refresh / 1 y PAT; scopes `mcp:use`, `capture`;
`mcp_requests` pruned after 7 days; **new:** `passport:purge` daily.

## 7. GitHub App / webhooks — P

Encrypted app secrets/keys; installations, repositories, dev links (author, title, url, state); raw
deliveries pruned after 14 days. Host api.github.com.

## 8. Customers' public pages — P (customer = controller)

| Surface | Data | Notes |
|---|---|---|
| Helpdesk widget, `/support/{slug}`, `/portal/tickets/{uuid}` | contact email + name, subject, message, attachments, field values, email metadata | no IP/UA stored; operator line + privacy line (new) |
| Lead forms `/f/{slug}` | answers, mapped name/email/phone/company, utm, referrer, **consent_at + consent_text (new)** | analytics events `lead_form_events` (session id, type, step; no IP/UA) pruned after 91 days; the visit id is now **memory-only** (was sessionStorage) |
| Booking pages `/book/{slug}`, manage link `/book/manage/{token}` (v1.45.0) | guest name, email, time zone, answers, optional consent_at + consent_text; booked time; calendar event id / call link | only free start times leave the server (never the host's events); manage token stored as sha256; event written to the host's chosen calendar with the guest as attendee (the provider emails the invite); per-IP + per-email throttle, honeypot; no analytics (`/book` excluded); no IP/UA stored; bookings kept until the page or account is deleted |
| Feedback portal `/feedback/{slug}`, client portal `/client/{slug}` | guest identity (email, name, last seen), posts, votes, follows, decisions (name+email kept for audit), comments | guest login tokens hashed, 30 min, pruned 1 day after expiry; identities not pruned |
| Share links `/s/`, plans `/share/plans/`, release notes `/r/`, `/changelog/` | read-only content; `view_count`, `last_viewed_at` | no visitor data |
| Outgoing webhooks / lead webhooks | event payloads to customer-chosen URLs | deliveries pruned after 30 days |

Guest sign-in (`/guest/login`) is platform-level (one identity across portals) → **C**, (b).

## 9. Realtime / live

Realtime server (Hocuspocus + live hub) keeps presence `{id,name,avatar}` in memory only; logs only a
startup line. Yjs state persisted via the app. nginx forwards X-Forwarded-For (not stored by the
realtime server; nginx access logs: see logs).

## 10. Device storage (§ 25 TDDDG) — all strictly necessary (§ 25 (2) no. 2)

Cookies: `<slug(APP_NAME)>-session` (120 min), `XSRF-TOKEN`, `remember_web_*`, `sidebar_state` (7 d).
localStorage / sessionStorage / IndexedDB / Cache Storage: full list on `/cookies` (Cookies.tsx).
New keys: `brainitive-embeds-allowed` (two-click embeds), `brainitive:analytics-consent` (the visitor's
statistics answer: `{choice: granted|denied, version, at}` — strictly necessary to remember the choice).
`umami.disabled` (the short-lived opt-out before consent) is no longer written; if present it counts as
"denied" and is removed when the visitor answers.
The old cookie banner and its `brainitive_cookie_consent` key were removed (they asked consent for
analytics/marketing cookies that never existed and named Google Analytics, which isn't used).

## 11. Analytics — C, **(a) consent** + § 25 (1) TDDDG

Self-hosted Umami at stats.novabrainhub.de (operator's own OVH server). **Runs only with the visitor's
consent** (follow-up to BRAI-156, `feat/analytics-consent`): the server renders no tracker, only a
config object (`window.brainitiveAnalytics`) where analytics may run — brainitive.app/www
(`App\Support\Legal\Analytics`), never on customer pages or secret-bearing paths (`/f`, `/support`,
`/widget`, `/portal`, `/feedback`, `/client`, `/guest`, `/s`, `/r`, `/changelog`, `/share`, `/invite`,
`/reset-password`, `/verify-email`, `/calendar/feed`, `/oauth`, `/offline`, and `/tools`, where one-time secrets are
typed before they are encrypted). The browser shows a small
notice ("Allow" / "No thanks", equal buttons, non-blocking) and loads the script only after "Allow";
no answer or "No thanks" = no script, no request to the stats host. Global Privacy Control / Do Not
Track = "no" without asking. The answer is kept in localStorage `brainitive:analytics-consent`
(version 1; a new version asks again); changed / withdrawn on `/cookies`, which removes the script at
once. Umami's auto-track is off (`data-auto-track="false"`); `resources/js/lib/analytics/tracker.ts`
sends page views itself on load and on Inertia navigations: **path only** (no query string, no hash,
**no page title** — titles can name private documents), referrer = previous path or the external
referrer's origin + path; excluded paths are skipped and also dropped by the `data-before-send`
filter. Umami by design: no cookies, no IP stored, daily-salted session hash, geo from IP. **To verify
on the running instance:** Umami version (≥ 2.13 for before-send / exclude-hash / track(fn)), web-server
log settings, data retention.

## 12. Logs, errors, backups, hosting

- Laravel log: `single` (no rotation) by default; Docker `stderr`. No Sentry/Bugsnag/Flare.
- `failed_jobs` (payloads): **new** `queue:prune-failed --hours=720`.
- nginx access logs: retention unknown → `LEGAL_SERVER_LOG_RETENTION`.
- Backups: separate OVH server (operator); frequency/retention unknown → `LEGAL_BACKUP_RETENTION`.
  README claims "backups included" for Cloud — matches the operator's statement, policy unverifiable
  from the repo.
- Production + staging (dev.brainitive.app) on the same OVH server (162.19.229.57 per CI docs).
- Self-hosted (Docker): no telemetry; the only default outbound call is the hourly GitHub star count
  (`GITHUB_STARS=true`, server → api.github.com, no user data). Self-hosted installs never load our
  Umami and show their own operator's legal data only.

## 13. Third-party requests from the browser

| Before | Now (BRAI-156) |
|---|---|
| Google Fonts (Reenie Beanie) on every page | self-hosted TTF (OFL, `resources/fonts/reenie-beanie/`) |
| esm.sh: Excalidraw fonts | copied into `public/build/excalidraw-assets` at build, `EXCALIDRAW_ASSET_PATH` set |
| jsDelivr KaTeX CSS | bundled `katex/dist/katex.min.css` |
| cdn.quilljs.com (helpdesk-embed.blade.php) | file was unused → deleted |
| Google s2 favicon fallback for bookmarks | no fallback; generic icon |
| YouTube-nocookie, Figma, X (platform.twitter.com) embeds | two-click: load only after "Load content" |
| Remaining (by user choice): bookmark favicons/OG images from the bookmarked site; lead-form logo/cover from an https URL the customer enters | documented |

## 14. Data-subject rights — what exists

- Rectification: profile, workspace settings. Erasure: Profile → Delete account (**fixed**: no longer
  cascades other people's work; blocked while owning a shared workspace; uses `UserDeletion`).
  OAuth-only accounts must reset a password first to delete (open item).
- Export: project export ZIP (excludes members, tickets, leads, time entries, history).
- **Access + portability (Art. 15 / 20): Profile → Your data → "Download my data"** (feat/data-export).
  Queued job `ExportPersonalData` → `PersonalDataArchive` → ZIP on the private disk
  (`data-exports/<uuid>/`), `data_exports` row; signed link 24 h, owner's session only, in-app + email
  (`data_export_ready`); file deleted after 24 h (`exports:cleanup` hourly), row pruned after 30 days,
  files removed on account deletion; 1 request / hour (`data-export:<user>`). Contents (JSON + README):
  account (profile, settings, notification choices, sign-in provider names, terms), memberships, issues
  created / assigned / reported, own comments (issues, pages, client portals), own pages + drafts,
  whiteboards (.excalidraw), task-list items, captures, snippets, bookmarks, time entries, My Day,
  sticky notes, notifications of the last 365 days (title + link, no body), push devices (label, UA,
  dates), sessions (IP, UA, last activity), calendar connections (provider, account, calendar name,
  server host) + feed options, app tokens / OAuth clients (names, scopes, dates), own activity (2 years,
  ≤ 10 000, field names only), admin actions on the account (action + date), guest-portal identities
  (linked, or same address when the account is verified) with decisions / comments / ideas / votes /
  follows, uploaded attachments (copied up to 500 MB, else listed), the profile photo, and one-time secret links
  (`secret_links.json`: label, settings, dates, state; never their encrypted content). Workspace
  content only from workspaces / projects the person can still open; trashed own content flagged.
  Never: secrets (hashes, tokens, credentials, keys, session ids), other people's records.
