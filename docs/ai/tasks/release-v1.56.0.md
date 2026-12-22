# Release v1.56.0

Documents: a paperless archive for every workspace.

`release/v1.56.0` was cut from `release/v1.55.1` (not from `pre-release`), because v1.55.1 (#179) was
still open when the work started. Merge #179 first; this release then adds only the branch below.

## Branches merged

| Branch | What |
|---|---|
| `feat/documents` | Documents: upload or scan, private / workspace collections with invited people, tags, text read from PDFs and scans (OCR), search by content, private files. Details: `feat-documents.md`. |

## Gate (local, 2026-12-23)

- Pint: passed. `tsc --noEmit`: clean. `npm run build`: exit 0. Docs site build: passed.
- PHPUnit (PostgreSQL): 2,518 passed (37,504 assertions); 31 of them new in `tests/Feature/Documents`.
- e2e, Chromium, whole suite in four shards of three workers: 105 + 88 + 96 + 96 passed, 0 failed,
  0 flaky. New: `e2e/tests/documents.spec.ts` (3 journeys).
- By hand: a two-page scan built with `ScanPdf` opens in poppler and Ghostscript and is read by
  tesseract (German) in about a second.

## Reviews

- php-reviewer, frontend-reviewer, database-reviewer: run on the working tree, findings fixed.
- **Security review (Troni Security / Codex): not run.** Its Brainitive connector was not signed in
  and there is no card. It has to run before this reaches `main`.

## To confirm after the merge

- The Docker image builds with `poppler-utils` and `tesseract-ocr` (+ eng, deu) and reads a scan.
- On dev: an upload, a scan from a phone, and a search for words inside a document.
- Not built yet: the native scanner in the mobile app, email-in, a watched folder, AI suggestions, a trash.
