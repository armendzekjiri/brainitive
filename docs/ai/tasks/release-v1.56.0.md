# Release v1.56.0

Five new things in one release: a personal **dashboard**, **filters** with a query language, **documents** (a
paperless archive), **contracts & warranties**, and a **tools** page with one-time secret links.

`release/v1.56.0` was cut from `release/v1.55.1` (not from `pre-release`), because v1.55.1 (#179) was still open
when the work started; it contains every commit of it.

## Branches merged

| Branch | What |
|---|---|
| `feat/documents` | Documents: upload or scan, private / workspace collections, tags, text read from PDFs and scans (OCR), search by content, private files. `feat-documents.md` |
| `feat/dashboard` | Dashboard of widgets (edit mode, drag to move, drag the edge to resize, Chart.js charts) and Filters: a query language over issues, builder + text editor, saved filters. `feat-dashboard.md` |
| `feat/contracts`, `feat/contracts-warranties` | Contracts & warranties: what runs until when, notice periods, reminders the user designs and can stop, collections. `feat-contracts.md` |
| `feat/tools` | Tools (user level): one-time secret links, encrypted in the browser. `feat-tools.md` |
| `release/v1.55.1` | The fix for the randomly failing PHPUnit run: project keys generated from a name are unique per workspace. |

New dependencies (all MIT, asked for or approved by the maintainer during the work): `chart.js`, `react-chartjs-2`
(dashboard charts), `qrcode-generator` (the QR code of a secret link, made in the browser because the link holds the
key). The Docker image gains `poppler-utils` and `tesseract-ocr` (+ eng, deu).

## Reviews

- Documents, Dashboard + Filters: php-reviewer, frontend-reviewer, database-reviewer; findings fixed (KNOWLEDGE has
  what was learned). Contracts & warranties: php-reviewer (backend and database lane) and frontend-reviewer on the
  reworked shape; one High (a reminder lost after its settings were changed) and the Mediums fixed. Tools: the three
  reviewers, run by its author; findings fixed.
- Left open on purpose (reviewers' design questions, the maintainer decides): the renewal period of a contract is
  its billing cycle (a 12-month contract paid monthly renews monthly here); an entry created inside its reminder
  window gets the latest reminder of the series at once; focus is not returned to the row when a dialog closes (as
  in every controlled dialog of the app).
- **Security review (Troni Security / Codex): not run for any of it.** Its Brainitive connector was not signed in
  and there are no cards. Tools (browser cryptography, a public route), Documents (private files) and the filter
  language (user text → SQL) are the parts it should look at before this reaches `main`.

## Gate (local, 2026-12-23)

- `./vendor/bin/pint --test`, `npx tsc --noEmit` (app and e2e), `npm run build`, docs-site build: green.
- PHPUnit (PostgreSQL), full: 2,682 passed, 1 failed — `AdminEmailPreviewTest` made 122 requests against the
  route's 120 a minute (two new emails); the test was fixed and passes. Nothing in the app changed after that run
  except the sidebar layout (frontend).
- e2e (Chromium), full, four shards: 105 + 92 + 98 + 98 = 393 passed. The first run of shard 1 had four failing
  backlinks journeys: the sidebar's project part had no height at 720px (see KNOWLEDGE); fixed, then all four shards
  were run again from the start.
- `node --test tests/js/secrets-crypto.test.mjs`: 11 passed.

## To confirm after the merge

- The Docker image builds with the new packages and reads a scan.
- On dev: the dashboard after sign-in, a filter query, an upload and a scan from a phone, a contract with a
  reminder, a secret link opened in another browser.
- The scheduled commands run on the server: `app:process-contracts` (hourly), `tools:prune-secrets` (every 5 min).
- Not built: native scanner in the mobile app, email-in for documents, shared team dashboards, filters over
  tickets and tasks, App API / MCP for any of the five.
