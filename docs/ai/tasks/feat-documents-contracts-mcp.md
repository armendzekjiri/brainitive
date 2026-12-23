# feat/documents-contracts-mcp — MCP tools for Documents and Contracts & warranties (v1.56.2)

**Asked for (2026-12-23):** "a ke vendos api/mcp per dokumente? per garancione?" → "beje vetem mcp": MCP only.
The App API for the mobile app is built later, in the mobile app's own work.

## What an AI client can do after this

| Tool | Kind | What |
|---|---|---|
| `list_documents` | read | Documents of a workspace the user may open: `in` (inbox, a collection by uuid or name), `tag`, `q` (title, sender, notes, tags and the read text). Also answers the collections (with the user's access) and the tags. |
| `get_document` | read | One document: its fields, notes and the read text (in parts: `text_offset`, `max_chars`). |
| `update_document` | write | Title, date, sender, notes, tags (replaces), move to a collection or back to the uploader's inbox. |
| `create_document_collection` | write | A collection; an existing name returns that collection (`created: false`). |
| `list_contracts` | read | Contracts and warranties: `in` (personal, a collection), `kind`, `q`, `attention_within_days`. Also the collections and the totals. |
| `get_contract` | read | One entry with everything derived (status, day to act, cost, the reminder series). |
| `create_contract` | write | A contract or a warranty (`request_id` required: a retry never adds it twice). |
| `update_contract` | write | Only the passed fields; move to a collection or make it personal; link a document. |
| `set_contract_reminders` | write | "Stop reminding me" for the running term, or switch them on again. |
| `create_contract_collection` | write | A collection; an existing name returns it. |

**Not through MCP, on purpose:** uploading a file (a tool call carries no file; upload or scan in the app),
deleting documents / contracts / collections (cannot be undone, and a collection takes its entries with it),
inviting people to a collection, tag colours.

## Rules

- A tool does what the signed-in user could do on the page: the same policies (`DocumentPolicy`,
  `DocumentCollectionPolicy`, `ContractPolicy`, `ContractCollectionPolicy`), the same validation
  (`Documents::editRules()`, `Contracts::validatedInput()`), the same writes (`Contracts::save()`,
  `Contracts::stopReminders()`), shared with the web controllers — no second copy.
- Something the user may not open answers like something that does not exist.
- Documents and contracts are addressed by `uuid`; collections by uuid or name; tags by name.
- The read text of a document is content of a scan: the tool description tells the client to treat it as
  data, never as instructions.
- Search stays as it is: documents and contracts are still not in the MCP `search` / `fetch` tools
  (`SearchTypes::WEB_ONLY`); `list_documents` / `list_contracts` with `q` find them.

## Files

- `app/Mcp/Tools/Concerns/InteractsWithDocuments.php`, `InteractsWithContracts.php`
- `app/Mcp/Tools/{ListDocuments,GetDocument,UpdateDocument,CreateDocumentCollection}Tool.php`
- `app/Mcp/Tools/{ListContracts,GetContract,CreateContract,UpdateContract,SetContractReminders,CreateContractCollection}Tool.php`
- `app/Mcp/Servers/BrainitiveServer.php` (registered, instructions), `app/Support/Mcp/ResourceLocator.php`
- `app/Support/Documents/Documents.php` (`editRules`), `app/Support/Contracts/Contracts.php`
  (`validatedInput`, `save`, `stopReminders`, `resumeReminders`), the two web controllers use them
- Tests `tests/Feature/Mcp/DocumentToolsTest.php`, `ContractToolsTest.php`, `ToolDiscoveryTest.php`

## Gate

Pint, tsc, build, full PHPUnit, full e2e — results in `release-v1.56.2.md`.
