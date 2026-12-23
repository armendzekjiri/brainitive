# Documents: a paperless archive with collections, tags and searchable scans

**Branch:** feat/documents (into release/v1.56.0)
**Status:** done
**Started:** 2026-12-22
**Board card:** none (Brainitive MCP not signed in this session)

## Problem / goal
People keep paper and PDFs (invoices, contracts, letters) outside Brainitive. They want one place per
workspace to scan or upload them, sort them into collections, tag them, and find them again by what is
written in them.

## Approach
A workspace-level module like Snippets / Bookmarks, called **Documents** (Pages stay "Pages").

- **Collection** = where a document lives and who sees it. Visibility `private` (creator + invited people)
  or `workspace` (every member). Workspace admins see every collection (the Bookmark rule), so nothing is
  orphaned when someone leaves.
- **Inbox** = documents without a collection. Private to the uploader. Every upload lands there unless a
  collection is open.
- **Tags** = workspace-wide labels (`document_tags`), many per document, across collections. Project
  `labels` belong to a project and cannot be reused.
- **Files are private.** Stored on the `local` disk under `documents/<workspace id>/`, never on the public
  disk; served only through a route that runs the view policy. Counted against the workspace's file storage.
- **Text.** A queued job reads the text: `pdftotext` for PDFs with a text layer, else `pdftoppm` +
  `tesseract` (OCR), `tesseract` for images. All three are optional binaries: without them a document is
  stored and listed, its text status is `unavailable`. The Docker image ships them. No new PHP / JS package.
- **Scan.** "Scan pages" takes photos (phone browser: the camera through `capture="environment"`), shrinks
  them to JPEG in the browser and uploads them as one document; the server wraps the JPEGs into one PDF with
  a small own writer (`ScanPdf`, DCTDecode pages, no re-encoding). The native app scanner (edge detection)
  is a later ticket in the mobile repo.
- **Search.** A `DocumentSource` puts title, sender, tags, notes and the read text into `search_entries`;
  visibility in SQL: collections the viewer may see, or their own inbox.

Not in this version: email-in, watched folder, AI suggestions for title / date / sender, a trash, bulk
actions, App API / mobile endpoints, MCP tools, linking a collection to a project.

## Changes
- Migrations: `document_collections`, `document_collection_user`, `documents`, `document_tags`,
  `document_document_tag`.
- Models: `DocumentCollection`, `Document`, `DocumentTag` (+ `Workspace::documentCollections()` /
  `documents()` / `documentTags()`), factories.
- Policies (registered in AppServiceProvider): `DocumentCollectionPolicy` (view, create, contribute, update,
  delete), `DocumentPolicy` (view, update, delete).
- Support: `App\Support\Documents\Documents` (store, storeScan, delete, move, list filters, hand-over),
  `ScanPdf`, `TextReader` (binaries through `Process`), `config/documents.php`; job `ExtractDocumentText`.
- Controller / routes: `DocumentController`, `DocumentCollectionController`, `DocumentTagController`;
  `documents.*` in the workspace group (already behind `file.room`).
- Storage accounting: `documents` in `WorkspaceUsageMeter::FILES` (the file only; the read text is not counted as
  content, so no content-limit check is needed on upload); bytes reserved on upload, released on delete.
- Account / membership: `UserDeletion` hands collections and documents to the workspace owner;
  `Workspace::removeUser` does the same for a removed member.
- Search: `SearchTypes::DOCUMENT` (+ group), `DocumentSource`, viewer + visibility rule, presenter, observer;
  frontend type icon. No `SearchReindex::VERSION` bump: the table starts empty. Web only (`SearchTypes::WEB_ONLY`):
  the App API, MCP and the extension do not return documents yet.
- Frontend: `Pages/Documents/Index.tsx`, `Pages/Documents/Show.tsx`, `components/documents/*`, sidebar nav
  entry `documents`, types in `types/index.d.ts`.
- Docker: `poppler-utils`, `tesseract-ocr` (+ `eng`, `deu`) in the runtime image.
- Release: HelpModal changelog v1.56.0, Welcome card, docs-site guide + configuration.

## Test plan
- PHPUnit `tests/Feature/Documents/*`: role matrix for collections and documents (creator, collaborator
  viewer / editor, workspace admin / editor / viewer, outsider, other workspace); upload (types, size, private
  disk, never the public disk); file route authz + headers; inbox privacy; move; tags; collaborators; delete
  (file gone, bytes released); storage limit (402); scan → PDF (valid structure, page count); text job with
  `Process::fake` (text layer, OCR fallback, no binaries); search visibility; UserDeletion + removeUser hand-over.
- e2e `e2e/tests/documents.spec.ts`: upload → inbox → new collection → file it → tag → filter; a private
  collection is not visible to another member; scan dialog builds one document from two pictures.
- Manual: real PDF + real photo with the binaries installed.

## Docs to update
ARCHITECTURE (new module), CONVENTIONS (private files rule), KNOWLEDGE (what was learned), docs-site
`guide/documents.md` + `self-hosting/configuration.md`, `docs/legal/data-inventory.md`.

## Review (2026-12-23)
php-reviewer, frontend-reviewer and database-reviewer ran on the working tree; every High and Medium finding is fixed
(see KNOWLEDGE → Documents for what was learned). **The security review did not run:** Troni Security (Codex) needs
its Brainitive connector signed in and a card in Security Review. Do that before this reaches `main`.
Left open on purpose: the command palette cannot jump to a collection (`PlaceSearch`); on SQLite the list's LIKE
does not escape `%` / `_` and is ASCII-only for case (the same as captures and places).

## Open questions
- A trash (30 days) instead of deleting at once.
- Should private collections be hidden from workspace admins? Today they see them, as with bookmarks.
