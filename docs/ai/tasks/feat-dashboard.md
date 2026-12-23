# Dashboard with widgets, saved filters and a query language

**Branch:** feat/dashboard (into release/v1.56.0)
**Status:** done
**Started:** 2026-12-23
**Board card:** none (Brainitive MCP not signed in this session)

## Problem / goal
After sign-in people land on the list of workspaces, which the sidebar's switcher already offers. They want a
dashboard instead: a page they fill with widgets (their work, sprints, charts, inboxes), as in Jira — and custom
filters with a query language (Jira's JQL) to feed lists, counts and charts.

## Approach
Three parts, one release.

1. **Filters (the engine).** `App\Support\Filters`: a small query language over issues —
   `assignee = me() AND statusCategory != done AND due <= 7d ORDER BY priority DESC` — parsed into a tree
   (`FilterParser` → `FilterQuery`), printed back (`FilterPrinter`) and compiled to **one SQL query**
   (`FilterCompiler`) limited to the projects of the workspace the reader can open. Unknown names match nothing and
   come back as warnings; syntax errors carry a position. Automation conditions are not reused: they test one issue
   in PHP and are per project.
2. **Saved filters + the Filters page.** `saved_filters` (private or shared with the workspace; results are always
   computed with the reader's own access). `Pages/Filters/Index.tsx`: a builder (rows of field / operator / value,
   match all / any) and a text editor with suggestions, as two views of the same query; result table; starters.
3. **Dashboard.** One personal dashboard per person and workspace (`dashboards.widgets` JSON). Widgets come from a
   catalog (`DashboardWidgets`: title, group, settings schema, default size); each loads its own data as JSON
   (`dashboard.widgets.data`), computed with the usual policies, and renders through a handful of shared renderers
   (list, number, bars, lines, progress, note, links). Layout: an ordered list on a 12-column grid; a widget is 3
   to 12 columns wide (drag its right edge, or pick a named width) and has an optional fixed height; reorder by
   drag (native HTML5, as the boards do) or from the widget's menu. Charts are Chart.js (`chart.js`,
   `react-chartjs-2`, both MIT — asked for by the maintainer on 2026-12-23), coloured from the `.viz-root` roles.

`/dashboard` (where sign-in and the logo lead) opens the dashboard of the last workspace; the workspaces list stays
at `/workspaces` ("All workspaces" in the switcher). The sidebar gets **Dashboard** and **Filters**; "Home" stays the
workspace's own page (projects, pages).

Web only for now (`SidebarPreferences::NAV_WEB_ONLY`); no App API, no MCP.

## The query language
```
query   := [expr] [ORDER BY field [ASC|DESC] {, field [ASC|DESC]}]
expr    := clause | expr AND expr | expr OR expr | NOT expr | ( expr )
clause  := field (= | != | < | <= | > | >= | ~ | !~) value
         | field [NOT] IN ( value {, value} )
         | field IS [NOT] EMPTY
value   := "text" | word | number | 2026-12-31 | -7d | 2w | function()
```
Fields: project, board, status, statusCategory, type, priority, assignee, reporter, creator, label, sprint, release,
parent, key, title, description, text, points, created, updated, due, start, resolved.
Functions: me(), now(), today(), startOfWeek(), endOfWeek(), startOfMonth(), endOfMonth(), openSprints(),
futureSprints(), closedSprints(). Names compare without case. Dates are the reader's own days.

## Changes
- Migrations: `saved_filters`, `dashboards`.
- Models: `SavedFilter`, `Dashboard`; policies `SavedFilterPolicy`.
- Support: `App\Support\Filters\{FilterQuery, FilterParser, FilterPrinter, FilterFields, FilterCompiler,
  FilterSyntaxError, IssueFilter, FilterOptions}`, `App\Support\Dashboard\{DashboardWidgets, WidgetData\*}`.
- Controllers / routes: `FilterController` (`filters.index|store|update|destroy`), `DashboardController`
  (`dashboard`, `dashboard.show|update`, `dashboard.widgets.data`).
- Frontend: `Pages/Filters/Index.tsx`, `components/filters/*`, `Pages/Dashboards/Show.tsx`, `components/dashboard/*`,
  sidebar entries, types.
- Release: changelog (the v1.56.0 entry grows), homepage, docs-site guides.

## Test plan
- PHPUnit `tests/Feature/Filters/*`: parser (every operator, precedence, errors with positions), printer round trip,
  compiler per field against real rows, visibility (other projects / workspaces never match), saved filter policy.
- PHPUnit `tests/Feature/Dashboard/*`: default dashboard, saving a layout (validation of types and settings), every
  widget's data for a member and for someone without access, the `/dashboard` redirect.
- e2e: build a filter in the builder, see it as text, save it, show it on the dashboard; add / configure / move /
  remove a widget.

## Docs to update
ARCHITECTURE, CONVENTIONS (adding a widget / a filter field), KNOWLEDGE, docs-site `guide/dashboard.md`,
`guide/filters.md`.

## Open questions
- Shared team dashboards; more than one dashboard per person.
- Filters over tickets and list tasks (issues only for now); custom fields in the language.
