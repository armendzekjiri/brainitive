# A menu on boards, lists, plans, helpdesks and lead forms in the sidebar (GitHub #155, second part)

**Branch:** feat/sidebar-content-menu (on top of feat/outline-style-sidebar)
**Status:** done
**Started:** 2026-12-22
**Board card:** — (the Brainitive MCP was not signed in in this session)

## Problem / goal
v1.53.0 gave docs, whiteboards and folders in the sidebar a real ⋯ / right-click menu. Boards,
lists, plans, helpdesks and lead forms still only had the pin button. #155 asks for the same menu
on "all items in the sidebar".

## What the menu offers
Only actions that already exist for the kind; nothing new on the server.

| Entry | Who | Kinds |
|---|---|---|
| Open, Open in new tab, Copy link, Pin / Unpin | everyone who sees the row | all |
| Rename… | may edit the project's content | all |
| Duplicate | may edit | plans (the only kind with a duplicate endpoint) |
| Settings | may edit | boards, helpdesks (their settings pages) |
| Delete (confirmation names what goes with it) | project admins | all |

## Approach
- **Permissions:** the five policies use one rule each for `update` (workspace owner / admin,
  project admin / editor) and `delete` (workspace owner / admin, project admin), the same values
  `HandleInertiaRequests::markEditablePages` already computes. Two flags per sidebar project:
  `can_edit_content`, `can_delete_content`. `SidebarContentMenuTest` pins them to all five policies
  for every role, so a policy change that the flags don't follow fails a test.
- **Frontend:** `components/sidebar/ContentItemMenu.tsx` — `useContentItemMenuState(workspace,
  project)` (context + rename dialog + delete confirmation, mounted once in `ProjectContent`),
  `ContentRowMenu` (⋯) and `ContentRowContextMenu` (right-click, off on touch). `SidebarItemRow`
  uses them for every row whose pin is not a page, so the Pinned group gets the menu too.
- **Requests:** rename and delete go to the kinds' normal endpoints, which answer with a redirect.
  A browser follows a 302 after PUT / DELETE with the same method (→ 405), so `send()` uses
  `fetch(…, { redirect: 'manual' })`: reaching the redirect means "saved"; 403 / 422 come as JSON.
- A list's address follows its name: renaming the open list goes to the new address. Deleting the
  open item goes to the project; otherwise the user stays and the sidebar refreshes.

## Tests
- PHPUnit `tests/Feature/Sidebar/SidebarContentMenuTest.php`: flags = policies for five roles and
  five kinds; rename / delete as JSON requests (validation, editor may not delete).
- e2e `e2e/tests/sidebar-content-menu.spec.ts`: rename a board from ⋯; rename the open list and
  delete it from right-click (with Cancel first); a project editor gets Rename but no Delete.

## Still open in #155
- Multi-select (shift-click) with bulk delete / move in the sidebar.
