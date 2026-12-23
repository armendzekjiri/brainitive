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

## To confirm after the merge

- The Release workflow on `main` is green and `docker pull` gives 1.56.1.
- The MCP connection from Claude / ChatGPT still works (`laravel/mcp` went up a major version; its tests pass).
- Dependabot has closed its pull requests.
