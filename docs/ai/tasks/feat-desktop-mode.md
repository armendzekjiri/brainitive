# Desktop feels native: desktop mode in the web app (BRAI-467)

**Branch:** feat/desktop-mode (from pre-release) · desktop repo: feat/glass-sidebar
**Status:** in progress
**Started:** 2026-11-29
**Board card:** BRAI-467 (desktop-app #item-1331)

## Problem / goal
Inside Brainitive Desktop everything in the tabs is the web app unchanged, so it feels like a
website: a web top bar duplicating native menus, selectable buttons, a hand cursor everywhere, the
page rubber-banding, an opaque web sidebar.

Non-goals: rebuilding screens natively (the Expo app does that through the API).

## Plan
1. Web: `markDesktopMode()` → `html.desktop` / `desktop-<os>`; CSS for native feel;
   `[data-desktop-hide]` on the TopBar search field, Capture and theme toggle. ✅
2. Glass sidebar: shell (macOS) = transparent main window + `Effect::Sidebar`, transparent tabs,
   UA ` BrainitiveGlass/1`; web = `desktop-glass`, transparent page + sidebar only where the web
   theme matches the system appearance. ✅
3. Desktop repo: native context menus for links, ⌘F find in page.
4. Quick Look for attachments.

## Tests
- e2e `e2e/tests/desktop-mode.spec.ts`: with the desktop user agent the `<html>` classes are set and
  the TopBar search field / Capture are hidden; in a browser nothing changes.
- Desktop repo: `user_agent_carries_the_app_marker` checks the glass mark (macOS only).
