# Docs: Outline-like editor feel (BRAI-466)

**Branch:** feat/outline-doc-feel (from pre-release)
**Status:** done (focused e2e green; full gate runs on the release branch)
**Started:** 2026-11-29
**Board card:** BRAI-466 (main-board #item-1330)

## Problem / goal
Documents should feel like Outline's editor. Most of the editing features are already there (Inter
body, floating format toolbar, `/` menu, markdown shortcuts, drag handle, 16px / 1.7). Seen side
by side, what is left is visual calm:

1. The title is Hanken Grotesk (app font), the body Inter: two typefaces on one page.
2. Document text and headings use the app's blue-tinted `--foreground`.
3. Lists are airy, every heading is 700, inline code is heavy.
4. The page header (breadcrumbs, buttons) stays fully visible while you write.

Non-goals: always-editable docs (the draft → publish workflow stays), heading anchors /
collapsible headings (follow-ups), any change to issue / comment editors.

## Plan
- `.doc-surface` on the document column (`Pages/Pages/Show.tsx`): Inter for title + meta + body,
  `--doc-fg` / `--doc-muted` neutral text colours (light + dark).
- `PAGE_TITLE_CLASS` gets `doc-title` (Inter, doc colour, tighter tracking).
- `.lexical-doc` typography (`resources/css/app.css`): text in `--doc-fg`, h1 700 / h2 650 /
  h3–h4 600, tighter list items, inline code 0.875em / 400.
- Focus mode: while editing, typing in the body fades the header bar
  (`data-focus-mode="on"`); moving the mouse or focusing the header brings it back.
- e2e `e2e/tests/document-feel.spec.ts`: title and body share a font family; typing hides the
  header, moving the mouse shows it again.

## Done when
- Gate green (pint, tsc, PHPUnit, e2e, build); before/after screenshots compared.
- ARCHITECTURE "Pages" notes the doc typography + focus mode.
