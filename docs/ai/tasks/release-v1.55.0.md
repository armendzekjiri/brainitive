# Release v1.55.0 — a new look

**Branch:** release/v1.55.0 (from pre-release)
**Status:** gate running locally, then one push
**Date:** 2026-12-22

## What is in it
| Branch | What |
|---|---|
| `feat/outline-style-sidebar` | The Outline-style redesign (sidebar, font, workspace / project pages, documents, boards, lists, captures, comments), the project's Lists overview, inline card creation, the one-page PDF export and the "Star us on GitHub" card. Plan: [`feat-outline-style-sidebar.md`](./feat-outline-style-sidebar.md) |
| `feat/sidebar-content-menu` | ⋯ / right-click menu on boards, lists, plans, helpdesks and lead forms in the sidebar (GitHub #155, second part). Plan: [`feat-sidebar-content-menu.md`](./feat-sidebar-content-menu.md) |

| `fix/page-links-on-home` | The workspace home linked to pages by id (`/pages/80`): a 500 on PostgreSQL, already in v1.54.0. Links use the uuid now and a non-UUID page address is a 404. |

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

## Gate
Pint, tsc, build, PHPUnit (PostgreSQL), e2e, docs-site build: see the release PR.
