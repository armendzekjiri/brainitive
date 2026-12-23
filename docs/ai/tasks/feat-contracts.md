# Contracts & warranties: what runs, when it ends, and reminders before that

**Branch:** feat/contracts (from release/v1.56.0, merged into it locally)
**Status:** done
**Started:** 2026-12-23
**Board card:** none (built by a sub-agent without the Brainitive connector; the coordinator tracks it)

## Problem / goal
People keep track of contracts and subscriptions in spreadsheets or not at all: domains, hosting, AI
subscriptions, insurance, phone plans, Spotify. They want one place per workspace that answers: who is the
provider, what does it cost and how often, when did it start, when does it end or renew, by when must it be
cancelled — and a reminder before that. Business and private things alike.

## Approach
A workspace-level module called **Contracts**, built like Documents (v1.56.0).

- **Collection** (`contract_collections`) = where a contract lives and who sees it: `private` (creator + invited
  viewers / editors) or `workspace` (every member; workspace editors add). Workspace admins see every collection.
  Collections are made by users; nothing is pre-created. The empty page offers two one-click suggestions:
  "IT & subscriptions" (workspace) and "Private" (private).
- **Personal** = contracts without a collection: only their creator sees them, not even workspace admins (the
  documents inbox rule).
- **Categories are built in** (`ContractCategories`): domains, hosting, software, telecom, insurance, streaming,
  utilities, memberships, rent, finance, other — key, label, Lucide icon name, colour. One per contract.
- **Derived values live in one class** (`ContractTerms`), so the page, the reminders and the summaries agree:
  - `endDate()`: the stored `end_date`; for an auto-renewing, not cancelled contract whose date has passed it is
    moved forward by whole cycles (12 months without a cycle), so a page is right even before the command ran;
  - `actBy()` = end date − `notice_days` (the last day to cancel; the end date without a notice period);
  - `status()` = `active` | `cancelled` (cancelled, still running) | `ended`;
  - `monthlyCost()` = amount / cycle months, `yearlyCost()` = amount × 12 / cycle months; a one-time payment
    counts in neither.
  "Today" is always a calendar day in a person's time zone (`User::localTimezone()`): the viewer's on the page,
  the creator's for renewals and reminders.
- **Auto-renewal + reminders:** `app:process-contracts` (scheduled) persists the moved `end_date` of auto-renewing
  contracts and sends `contract_reminder` (category `reminders`) to the contract's creator, once per contract and
  term (`sent_item_reminders`, key `contract:<id>:<end date>`), from 08:00 local on the reminder day
  (act-by − `reminder_days`) until the act-by day.
- **Overview:** totals per month and per year, grouped per currency (never converted), and what needs attention
  in the next 60 days. Public for dashboard widgets: `Contracts::upcoming()` and `Contracts::costSummary()`.
- **The scanned contract** is a link to a document of the Documents module (`document_id`, null on delete). Only
  a document the user may open can be linked, and the link is shown only to people who may open that document.
- **Search:** a `contract` type (web only), visible through the collection or — personal — to the creator.

Not in this version: file uploads (the scan lives in Documents), App API / mobile, MCP tools, price history,
currency conversion, reminders to people other than the creator, a trash.

## Changes
- Migrations: `contract_collections`, `contract_collection_collaborators`, `contracts`.
- Models / relationships: `ContractCollection`, `Contract` (+ `Workspace::contractCollections()` / `contracts()`),
  factories.
- Policy (+ register in AppServiceProvider): `ContractCollectionPolicy` (create, view, contribute, update,
  delete), `ContractPolicy` (view, update, delete).
- Support: `App\Support\Contracts\{Contracts, ContractTerms, ContractCategories}`; command
  `app:process-contracts` in `routes/console.php`; `ContractReminderNotification` (+ catalog type, EmailPreviews).
- Controller / routes: `ContractController` (`contracts.index|store|show|update|destroy`),
  `ContractCollectionController` (`contracts.collections.*`, `contracts.collections.people.*`) in the workspace
  group.
- Leaving / privacy: `Contracts::handOver()` from `Workspace::removeUser` and `UserDeletion::delete`;
  `PersonalDataArchive::contracts()` → `contract_collections.json`, `contracts.json`.
- Search: `SearchTypes::CONTRACT` (+ group, `WEB_ONLY`), `ContractSource`, viewer + visibility arm, presenter,
  observer, frontend icon.
- Frontend (Pages, components, types/index.d.ts): `Pages/Contracts/Index.tsx`,
  `components/contracts/{ContractDialog,shared}.tsx`; the documents `CollectionDialog` / `PeopleDialog` take an
  optional `kind` (routes + words) and are reused; sidebar entry `contracts` (web only).
- MCP tool(s): none.

## Test plan
- PHPUnit `tests/Feature/Contracts/`: role matrix (creator, invited viewer / editor, workspace admin / editor /
  viewer, outsider, other workspace; 404 for members, 403 for non-members); personal contracts hidden from
  admins; validation (amount, currency, dates, url scheme, category, a document the user cannot open); derived
  status / act-by / costs at date boundaries; the command (several missed terms, cancelled ones untouched);
  reminders (once, recipient's time zone, preferences); cost summary per currency; hand-over; data export; search
  visibility.
- e2e `e2e/tests/contracts.spec.ts`: add a contract from a preset, see its cost and chip, file it into a
  collection, find it, cancel it; a private collection is hidden from another member until they are invited.
  Written, not run in this branch (the release gate runs it).

## Docs to update (ARCHITECTURE / CONVENTIONS / KNOWLEDGE / skills)
ARCHITECTURE (new module), KNOWLEDGE (what was learned), docs-site `guide/contracts.md`,
`docs/legal/data-inventory.md`.

## Verification (2026-12-23)
- `TEST_DB_SUFFIX=contracts php artisan test tests/Feature/Contracts`: 35 tests green; also green with the change:
  `tests/Feature/Documents`, `tests/Feature/Search`, `CatalogNotificationContractTest`, `EmailTemplatesTest`,
  `AdminEmailPreviewTest`, `Profile/DataExportTest`, `Entitlements/LimitChecksTest`, `Boards/WorkflowRuleSettingsTest`,
  `AppApi/NavigationTest`, `AppApi/OpenApiSpecTest`, `Sidebar/SidebarPreferencesTest`.
- `./vendor/bin/pint --dirty` and `npx tsc --noEmit` (app and `e2e/tsconfig.json`) green.
- **Not run in this branch** (left to the release gate, the machine was shared): the full PHPUnit suite, `npm run build`,
  and the e2e journey `e2e/tests/contracts.spec.ts` — it is written but has never run. The page was not opened in a
  browser either; its render was only smoke-checked on the server (React `renderToString` with stubs: every list
  state, the form and the read-only details render without an error).
- The reviewer agents (php / frontend / database / security) did not run; the diff was checked by hand against
  `skills/review-checklist.md`.

## Rework 2026-12-23 (branch feat/contracts-warranties): warranties, no categories, repeating reminders
The owner tried the merged version: "it's more to know what is running", "why categories when we have collections?",
warranties belong here, and reminders should repeat until stopped.
- **Kinds:** `contracts.kind` contract | warranty; one dialog, the kind decides fields and labels; "New contract" and
  "New warranty"; a kind filter in the rail (`?kind=`). A warranty: product, bought from, bought on, warranty until,
  price, serial / order number, receipt, notes, reminder — no cycle, renewal, notice period or cancellation.
- **Categories removed** everywhere (column, `ContractCategories`, rail, filter, glyphs, search keywords, export,
  quick starts). Rows: an icon by kind in the collection's colour.
- **Overview:** Running (contracts running, warranties valid; cost as one secondary line) · Ending in the next 60 days
  · Next to act on. `Contracts::costSummary()` keeps its keys and adds `warranties`.
- **Reminders:** `reminder_days` → `reminder_amount` + `reminder_unit`, `reminder_repeat_days`, `reminder_times`
  (form default 3 months / every 3 days / 5 times); "Stop reminding me" / "Remind me again"
  (`contracts.reminders.stop|resume`, POST; the creator or whoever may update); per-term state on the row
  (`reminders_stopped_for`, `last_reminder_for`, `last_reminder_number`); one reminder per entry and run, the latest
  due, numbered "Reminder 2 of 5"; warranty wording.
- **Migration changed in place** (unreleased): `contracts` + `kind`; − `category`; − `reminder_days`;
  + `reminder_amount`, `reminder_unit`, `reminder_repeat_days`, `reminder_times`, `reminders_stopped_for`,
  `last_reminder_for`, `last_reminder_number`.
- **Dashboard:** `WidgetData::contractsUpcoming` says "Warranty ends" for a warranty; `Contracts::upcoming()` rows carry `kind`.
- **Verified:** `tests/Feature/Contracts` 41 tests, `tests/Feature/Dashboard`, Search, Documents, the notification
  contract / email template / preview tests and `DataExportTest` green on `brainitive_test_contracts`; Pint and tsc
  green. **Not run:** the e2e journeys (rewritten for the new UI, plus a warranty journey), the full suite, the build;
  the page was only smoke-rendered on the server, not opened in a browser.

## Open questions
- Should reminders also go to the managers of a shared collection, not only to the contract's creator?
- Deleting a collection deletes its contracts (as with documents). Moving them to "Personal" would be the
  alternative.
- The command runs hourly (not once a day) so reminders arrive in the recipient's morning; see KNOWLEDGE.
- Workspace role `member` cannot add contracts (the documents rule: admin / editor). Wanted?
