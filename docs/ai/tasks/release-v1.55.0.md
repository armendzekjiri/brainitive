# Release v1.55.0 — a new look

**Branch:** release/v1.55.0 (from pre-release)
**Status:** gate done locally, pushed
**Date:** 2026-12-22

## What is in it
| Branch | What |
|---|---|
| `feat/outline-style-sidebar` | The Outline-style redesign (sidebar, font, workspace / project pages, documents, boards, lists, captures, comments), the project's Lists overview, inline card creation, the one-page PDF export and the "Star us on GitHub" card. Plan: [`feat-outline-style-sidebar.md`](./feat-outline-style-sidebar.md) |
| `feat/sidebar-content-menu` | ⋯ / right-click menu on boards, lists, plans, helpdesks and lead forms in the sidebar (GitHub #155, second part). Plan: [`feat-sidebar-content-menu.md`](./feat-sidebar-content-menu.md) |

| `fix/page-links-on-home` | The workspace home linked to pages by id (`/pages/80`): a 500 on PostgreSQL, already in v1.54.0. Links use the uuid now and a non-UUID page address is a 404. |

| `fix/nightly-e2e` | The nightly Firefox / WebKit run was red every night since v1.54.0: focus mode now ends on a real pointer move (position, not `movementX/Y`, which WebKit reports as 0); the time zone journey is skipped in Firefox (it cannot start with `Asia/Calcutta`); the offline document journey waits longer for the editor after a reload. |

All branches were merged locally with `--no-ff`; only this branch is pushed. The feature branch
started from `main`, so the merge also brings `main`'s merge commits and the dependabot bump of
`follow-redirects` (PR #139), which `pre-release` did not have yet.

## Release chores
- What's new: `v1.55.0` in `HelpModal.tsx`.
- Homepage: the Docs tab names the one-page PDF export.
- docs.brainitive.app: task lists (overview, adding tasks), boards (creating a card in the column),
  docs (sidebar menu for the other kinds, PDF export).

## Not done in this release
- The homepage screenshots (`public/images/screenshots/`) still show the old look.
- docs.brainitive.app still says "docs" where the app now says "Pages".
- GitHub #155: multi-select in the sidebar. GitHub #164: interface translations.

## Gate (local, 2026-12-22)
- Pint, `tsc`, `npm run build`, docs-site build: green.
- PHPUnit (PostgreSQL): 2,487 passed.
- e2e, full Chromium suite: 360 passed, 10 failed, 5 did not run on the first pass — mostly page-load
  timeouts while other jobs (blog cover rendering) ran on the same machine. `--last-failed` alone:
  16 of 17 passed. The last one, `timezone-sync.spec.ts`, passes on its own (3 of 3) and fails only
  inside a shared run here: other workers' pages sync this machine's time zone (Europe/Budapest) onto
  the shared owner account while the journey checks for Asia/Kolkata. It is not touched by this
  release; if CI trips over it, re-run the job.
