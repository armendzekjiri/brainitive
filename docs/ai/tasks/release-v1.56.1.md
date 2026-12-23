# Release v1.56.1

Three things, none of them a feature:

1. **The Docker image of v1.56.0 was never published**: its build failed on the PHP redis extension (phpredis
   6.4.0 does not build with the `install-php-extensions` of our pinned base image). Production (not Docker)
   deployed fine. `Dockerfile`: `redis-6.3.0`; checked in the pinned base image, all ten extensions install.
2. **Security updates** (branch `chore/security-updates`): what the 18 open Dependabot pull requests asked for and
   the rest of what `composer audit` / `npm audit` reported. PHP within the allowed ranges plus `laravel/mcp`
   0.7 → 1.4; npm in the app, `excalidraw-build` (bundle rebuilt), `browser-extension`, `realtime`, `docs-site`.
   All six audits report nothing.
3. **"You're offline" behind an HTTP login** (branch `fix/sw-http-login`): the service worker steps aside when the
   server asks for basic auth, so the browser can show its dialog. Unit tests for the worker, now run in CI.

Also done on the server (not in the repository): `poppler-utils` and `tesseract-ocr` (+ eng, deu) installed, so
Documents reads text on production and dev; a second basic-auth user for dev.

## What the updates broke, and the fixes (branch `fix/after-framework-update`)

- Quoted text in emails doubled its backslashes (Laravel 12.78 routes `e()` through the mail renderer's
  encoding): `BrandedMail::htmlText()` escapes with `htmlspecialchars()`.
- `docs/api/openapi.json` regenerated with the updated Scramble: the same 203 operations, nine refinements.

## Gate (local, 2026-12-23)

- Pint, `tsc`, frontend build, docs-site build, `node --test tests/js/*.test.mjs` (16), realtime tests (71),
  browser extension (type check, 27 tests, Chrome and Firefox builds): green.
- PHPUnit (PostgreSQL), full, on the final code: 2,683 passed.
- e2e (Chromium), full, four shards: 105 + 92 + 98 + 98 = 393 passed.
- The complete Docker image builds locally from this branch.

## To confirm after the merge

- The Release workflow on `main` is green and `docker pull` gives 1.56.1.
- The MCP connection from Claude / ChatGPT still works (`laravel/mcp` went up a major version; its tests pass).
- Dependabot has closed its pull requests.
