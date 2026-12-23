# Release v1.56.2 — MCP tools for Documents and Contracts & warranties

**Branch:** `release/v1.56.2` (from `main` at v1.56.1). **Merged locally:** `feat/documents-contracts-mcp`.

## What is in it

One thing: AI assistants connected over MCP (Claude, ChatGPT …) can work with the two features of v1.56.0 that
were web only. Plan and tool list: [`feat-documents-contracts-mcp.md`](./feat-documents-contracts-mcp.md).

- Documents: `list_documents`, `get_document`, `update_document`, `create_document_collection`
- Contracts & warranties: `list_contracts`, `get_contract`, `create_contract`, `update_contract`,
  `set_contract_reminders`, `create_contract_collection`

No migration, no new setting, no new package. The web pages behave as before (their controllers now call
`Contracts::save()` / `stopReminders()` / `resumeReminders()` and `Documents::editRules()`, moved out of them
unchanged).

## Not in it, on purpose

- **The App API** for these features (`/api/v1`, mobile + desktop): asked for first, then narrowed to MCP only
  (2026-12-23). It is built with the mobile app's own work.
- Upload and delete through MCP; documents and contracts in the MCP `search` / `fetch` tools.

## Review

`php-reviewer` on the whole change: no authorization finding (another person's inbox and personal entries stay
hidden from workspace admins in every tool; private collections and other workspaces answer like nothing; a replayed
`create_contract` checks the view policy again). Four findings, all fixed:

1. A collection named "Personal" / "Inbox" was shadowed by the keyword → the word is refused as ambiguous, with the
   collection's uuid in the message.
2. A reminder passed in half was stored as one reminder or none → refused, naming the missing argument.
3. Tool input was not trimmed (Laravel's trimming is HTTP middleware) → the tools trim.
4. Missing tests for denials that worked → added (move into a read-only / hidden collection, linking a hidden
   document, personal entries of others for an admin, another workspace, the replay after the entry moved away).

Also from the review: `update_document` loaded the read text twice → it no longer selects it.

**Security review (Codex, `troni-security`): not run.** It needs its connector signed in and a card in Security
Review; the generic security reviewer is blocked by the project's hook on purpose. Open for v1.56.0, v1.56.1 and
this release.

## To decide / to know

- Every app already connected over MCP gets the document tools with this release: there is no extra switch per
  connection. The tools answer only what the signed-in user may open, and the read text only when a tool is called
  for it — but a connected assistant can now read scans. If that should be opt-in (a setting per workspace or per
  connected app), it is a small follow-up.
- Mobile card `## API (ready)` sections: nothing to add, no App API endpoint was built.

## Gate

Run locally on 2026-12-23, on the final code:

| Check | Result |
|---|---|
| Pint | passed |
| `tsc --noEmit` | no errors |
| `npm run build` | built |
| docs-site build | built |
| PHPUnit, full | 2,707 passed (41,580 assertions) — 24 new in `tests/Feature/Mcp/{DocumentToolsTest,ContractToolsTest}.php` |
| e2e, full (Chromium, 4 shards) | 105 + 92 + 98 + 98 = 393 passed |

Not checked with a real client: the tools from Claude or ChatGPT against a running server.
