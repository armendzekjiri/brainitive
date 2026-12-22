# Outline-style sidebar + Inter as the UI font

**Branch:** feat/outline-style-sidebar
**Status:** built, gate green locally — waiting for the maintainer's look on their machine
**Started:** 2026-12-22
**Board card:** — (not created yet: the Brainitive MCP was not signed in in this session)

## Problem / goal
The sidebar was hard to read: pale row text on white, small uppercase group headers, a blue
active state, a chevron **and** an icon on every tree row, no "you are here" on boards / lists /
docs, and three invisible action buttons that took 72px from every page name. The maintainer
wants the look and feel of Outline (getoutline.com). This branch does the **sidebar and the font**;
the document view follows in a later branch.

Outline is BSL 1.1: we took its **design values** from the source (sizes, weights, colours,
spacing) and wrote our own Tailwind code. No Outline code is copied.

## What Outline does (read from `app/components/Sidebar`, `shared/styles/theme.ts`)
- Rows: 14px, weight 475, 24px line, min-height 30px, 4px radius, 16px indent per level.
- Row text `rgb(78, 92, 110)`, near-black on hover; sidebar `hsl(212 31% 95%)`, hover 90%,
  current 85% — neutral steps, no accent colour.
- Section headers: 13px, 600, `0.03em` tracking, sentence case.
- The row icon turns into the expand chevron on hover; actions lie over the row's end.

## Approach
- **Font:** `@fontsource-variable/inter` (`'Inter Variable'`, self-hosted, OFL-1.1) is the UI font
  app-wide (`app.css` `html`, `tailwind.config.js` `fontFamily.sans`). The static `@fontsource/inter`
  and Hanken Grotesk imports stay: lead forms and public snippets name those families themselves.
  The Inter `cv02/03/04/11` feature settings are gone (they did nothing on Hanken Grotesk and would
  now switch to alternate glyphs, e.g. a single-storey "a").
- **Tokens** (`app.css`, light + dark + the desktop glass variant): tinted `--sidebar-background`,
  neutral `--sidebar-accent` (hover), new `--sidebar-active` (current row) and `--sidebar-muted`
  (row text); Tailwind `sidebar-muted` / `sidebar-active`.
- **One row style:** `components/sidebar/rows.tsx` — `SIDEBAR_ROW`, `SIDEBAR_ROW_ACTIVE`,
  `SIDEBAR_ROW_LINK`, `SIDEBAR_ROW_SIMPLE`, `SIDEBAR_ICON_SLOT`, `SidebarRowActions` +
  `sidebarActionRoom()`, `SidebarDisclosureIcon`, `SidebarGroupToggle`, `useIsCurrentPath`.
  Every sidebar row in `AppLayout` uses them (main nav, project tools, boards / lists / plans /
  helpdesks / lead forms, pinned, page tree, "Show all in project", "Add content").
- **Current row:** main nav (`item.active`), project rows (`useIsCurrentPath(href)`: the row's
  path or a page below it) and docs (`currentPageUuid`) get the darker step + `aria-current="page"`.
- **Page tree:** the icon is the disclosure (chevron on hover / keyboard focus). On a doc with
  sub-pages the icon button toggles (`Expand <name>` / `Collapse <name>`), the name opens the doc.
- **Row actions** (⋯, +, pin) lie over the end of the row and show on hover; the name gets the full
  width until then. A pin that stays visible keeps its place (`data-pin-shown`). On touch screens
  the buttons are part of the row, as before.
- **Groups:** headers in sentence case with the chevron after the label (always shown while
  collapsed); no divider lines — 8px after a group's rows, collapsed headers stack tightly.
- **Gutter:** 12px on both sides (the extra `SidebarGroup` padding is gone); the drag grips sit in
  that gutter (`-left-3`) instead of over the row's icon.

## Second round (same branch, same day): pages in the same look
Asked for page by page while the maintainer tested locally.

- **Workspace home** (`Pages/Workspaces/Show.tsx`): full width, white page. The header image is a
  plain cover strip (nothing printed over it), name and meta below it, normal buttons. One stat
  strip, "Recent boards" (was "Pinned": they are the 3 most recently active boards, nobody pinned
  them), projects as rows, then **tabs** Pages · Lists · Bookmarks · Snippets (Pages open by
  default) instead of four stacked card grids, and a side rail (activity, due dates, team) behind a
  hairline. Server props unchanged.
- **Project page** (`Pages/Projects/Show.tsx`): no banner; header on a soft wash of the project's
  colour, quick links as pills, sections across the full width, "Recently updated" beside them on
  `xl` screens (CSS grid — the **DOM order of BRAI-106 is unchanged**). After "too much white and
  black": one colour + icon per kind of content (`KIND_COLORS` / `KIND_ICONS`), tinted cards and
  chips (`components/tone.tsx`: `tint`, `tone`, `TONED`).
  The Pages tree now uses the sidebar's hooks: drag by the grip to move, ⋯ / right-click for Rename,
  Duplicate, Move…, Delete (`usePageTreeDndState`, `usePageItemMenuState`, `PageTreeRow`,
  `PageRowMenu`, `PageRowContextMenu`) — a second instance next to the sidebar's; both refresh from
  the same props after a save.
- **Project settings** (`Pages/Projects/Edit.tsx`): full-width shell, left-aligned content
  (`max-w-5xl`), tabs in the sidebar's row style, cards flattened with `FLAT_CARDS`
  (`components/ui/flat-cards.tsx`, reads the new `data-slot` attributes of `ui/card.tsx`).
- **Task list** (`Pages/Lists/Show.tsx`, `components/lists/{TaskRow,TaskComposer,TaskPickers}.tsx`):
  Todoist-like — white page, one 800px column, checkboxes on the title's left edge with the grip in
  the gutter, hairlines between rows, composer as one box with a bare name field and a footer
  (Cancel / Add task).
- **Inputs like Outline** (app-wide): `ui/input`, `ui/textarea`, `ui/select` trigger lose their
  shadow and focus glow; focus darkens the hairline (`border-foreground/45`).

- **Quick capture + captures page** (`components/captures/QuickCaptureDialog.tsx`,
  `Pages/Captures/Index.tsx`): dialogs are white with a softer backdrop app-wide (`ui/dialog`,
  `ui/alert-dialog`: `bg-card`, `bg-black/50`). Quick capture and "Edit capture" share `DetailRow`
  (icon + label left, field right). Captures page: full width, underline tabs, note cards in a grid
  with icon buttons (Edit / Archive / Restore keep their accessible names).
  Two corrections from the maintainer: **no colour in the backgrounds there** (the amber wash and
  tinted cards were removed; only the type label is coloured) and **fields must show where to type**
  (the borderless textarea / detail fields got their hairlines back). Quick capture stays plain text
  (no rich editor): it is converted into cards, tasks, pages, bookmarks and snippets later.

- **Document page** (`Pages/Pages/Show.tsx`, `.lexical-doc` in `app.css`), after reading Outline's
  `shared/editor/components/Styles.ts` and `app/scenes/Document/components/*`:
  - **One scrolling area.** The contents list used to be a second panel with its own scrollbar
    between text and list; now the document column and a sticky contents list share one grid inside
    the scroll container (`showToc`; `xl:grid-cols-[1fr_54rem_minmax(17rem,1fr)]`, 58rem on `2xl`).
  - **Icon on the title's line**, in the gutter left of it (`md:absolute md:-left-[52px]`; above the
    title on phones). Title 36px / 600.
  - **Contents list** in Outline's form: plain links, 10px in per level, current heading in the
    accent colour (`aria-current="location"`); the label stays "On this page".
  - **Typography:** headings 28 / 22 / 18 / 16px at 600, body 16px / 1.65, quote with a thin bar,
    text-coloured links, rounded tables with a tinted header, bordered code blocks
    (`--doc-divider`, `--doc-code-bg`, `--doc-code-border`).
  - **Contents click:** jumps straight to the clicked heading (`jumpUntilRef` holds the highlight
    for the length of the scroll). The list keeps its active entry in view by setting its own
    `scrollTop`; `scrollIntoView()` there scrolled the document too and stopped a jump at every
    heading in between (a regression of the one-scroll-area layout, fixed the same day).
  - **Export (HTML + PDF):** `EXPORT_HTML_STYLES` now mirrors the document design for plain tags;
    the title carries the icon. **PDF = one long page** (`EXPORT_PDF_SCRIPT`: the sheet is laid out
    at A4 width, measured, and `@page` is set to that height; past 5 m it stays on A4 with
    `break-inside: avoid` rules). Collapsed blocks are opened for the PDF. Fonts are inlined as data
    URLs (`exportFontFaces`): fetched by URL they never finished loading in the written window.
    Checked with a real PDF of the test page: 1 page, 210 × 1367 mm.
  - **Decided by the maintainer:** documents **stay full width** by default (v1.42.0,
    `document-width.spec.ts`); Outline's centred column shows after "Exit full width".
  - **Font:** the import is `@fontsource-variable/inter/opsz.css` (weight + optical size). With the
    browser's automatic optical sizing, titles and headings use Inter's display cut (the maintainer
    asked for the closest thing to San Francisco); the Latin file is 73 KB instead of 48 KB.
  - A test page with every block type was created in the maintainer's local project
    ("Engineering handbook (design test page)"); it is local data, not in the repo.

- **Lists overview (new page):** `…/projects/{project}/task-lists` had only a POST route, so opening
  that address showed the error page. Now `task-lists.index` lists the project's task lists with
  progress and overdue counts in the list page's look; the list page's breadcrumb is
  project › Lists › name. PHPUnit + e2e written and green.

- **Board** (`Pages/Boards/Show.tsx`, `components/board/BoardHeader.tsx`): white page (every
  `bg-background` in the file is now `bg-card`), grey lanes with `rounded-lg`, cards with a hairline
  that darkens on hover (no Jira drop shadow, no fill change), column / lane / filter labels in
  sentence case (13px semibold), view tabs underlined in the text colour, title 26px.
  **Creating a card is inline now:** the column's "+ Create" (and the header "+") turns into a
  card-shaped composer at the bottom of the column — title, type picker, optional "+ Parent"
  (always shown and required for subtasks), Enter adds and keeps it open, Esc closes. It kept
  `role="dialog"` + the name "Create card", the placeholder and the "Create" button, so the board
  helpers (`e2e/helpers/boards.ts` `createCard`, `item-types-toggle.spec.ts`) work unchanged.

- **Helpdesk board** (`Pages/Helpdesks/Show.tsx`): the board's lanes and cards — white page, grey
  `rounded-lg` lanes with the header written on them (a colour dot instead of the coloured band,
  sentence case, plain count), ticket cards with the hairline. Screenshot checked with empty lanes
  only (my script's ticket creation got a 422), so the ticket card itself is unverified by eye.

- **Rich text outside documents** (issue descriptions, comments, ticket replies): every
  `RichLexicalEditor` without `documentMode` now carries `lexical-doc lexical-doc-compact` — the
  document typography one size smaller (14px body, headings 22 / 18 / 16 / 14). The editor's inline
  font is `'Inter Variable'` now (it was the static `Inter`, so documents did not get the display
  cut either). Test issue with a long description and threaded comments in the maintainer's local
  project: KOER-11 (local data).

- **Issue comments** (`CommentItem` + the activity feed in `components/item/ItemDetail.tsx`): the
  body was raw HTML with `prose` classes, but the typography plugin is not installed, so lists had no
  bullets, tables no lines, and the name looked like the text. Now: name in bold with a relative
  time above, the text in a soft bubble with `COMMENT_BODY`
  (`lexical-editor-content lexical-doc lexical-doc-compact rich-html`), and CSS for plain tags under
  `.lexical-doc.rich-html` (lists, `<pre>`, inline `<code>`, plain `td` / `th`).

- **Workspaces list** (`Pages/Workspaces/Index.tsx`): white page across the full width; each
  workspace is a row (logo or initial, name + role, description, projects · members · owner) with
  its header image as a small strip at the end, instead of big cover cards. The name stays an `h3`
  (`workspaces-projects.spec.ts` looks for that heading).

- **"Star us on GitHub" card** (asked for alongside the redesign): see ARCHITECTURE → "Star on
  GitHub". A sidebar card, once per person after a week of use; PHPUnit only (an e2e journey would
  need a week-old account in the seed).

**One word: "Pages".** The same thing was called Pages (sidebar, create dialog, URLs), Docs (project
page section, counts) and Documents (home tab). Now "Pages" everywhere in the UI: the project page
section is "Pages & whiteboards", the home tab is "Pages", counts say "N pages", and the capture
type "Doc" is "Page" (`lib/captures.ts`; the organize button reads "Create page").

Not run yet in this round (the maintainer asked to hold the tests until the batch is done): the
e2e journeys and PHPUnit. Checked: `tsc`, the build, and screenshots of every page above.

## Not in this branch
- The document / editor typography, and the pages not listed above (they still sit on the
  `--background` grey with boxed cards).
- Release chores (HelpModal changelog, Welcome page, docs-site): done on the release branch.

## Tests
- e2e `e2e/tests/sidebar-rows.spec.ts`: current row on Home / a board; a doc with sub-pages
  (icon toggles without navigating, name opens it and marks it current); actions show on hover.
- Existing `custom-sidebar`, `page-move`, `sidebar-item-menu` journeys pass unchanged.
