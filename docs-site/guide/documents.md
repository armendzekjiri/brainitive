---
title: Documents (paperless)
description: "Scan paper with your phone or upload PDFs to Brainitive, sort them into private or shared collections, tag them and find them by what is written on them."
order: 81
---

# Documents

Documents is the paperless archive of a workspace: invoices, contracts, letters and receipts in one place, sorted and
searchable. It lives at the workspace level, outside projects. Click **Documents** in the sidebar.

Documents are files (PDFs and pictures). The pages you write in a project are something else: see [Pages](./docs).

## Add documents

- **Upload** – click **Upload** and choose files, or drop them anywhere onto the page. PDF, JPEG, PNG and WebP files
  are accepted, up to 20 at a time.
- **Scan pages** – click **Scan pages**. On a phone, **Take a picture** opens the camera; take one picture per page.
  On a computer, **Choose pictures** picks photos you already have. Put the pages in order with the arrows, give the
  scan a title if you like, and save: the pages become one PDF.

For a good scan, lay the paper flat in good light and fill the picture with it.

New documents land in your **Inbox** unless you have a collection open. Only you can see your inbox.

## Collections

A collection holds documents that belong together ("Invoices 2026", "Contracts") and decides who can see them.
Click **+** next to **Collections** to create one, and choose who can see it:

- **Private** – only you and the people you invite. Workspace admins can also open it.
- **Everyone in the workspace** – every member can read it; editors can add documents.

Open a collection and click **Share** to invite members of the workspace: **Can read** or **Can edit** (add, change
and delete documents). **⋯ → Edit collection** renames it or changes who sees it.

Deleting a collection also deletes the documents in it. Brainitive tells you how many before you confirm.

To move a document, open it and choose another **Collection**. A document has one collection at a time.

## Describe a document

Open a document to see it next to what is known about it. Every field saves when you leave it:

- **Title**
- **Date on the document** – the date printed on the paper, not the day you uploaded it
- **From** – who sent it
- **Tags** – type a name and press Enter. A new name creates the tag
- **Notes**

**Download** saves the file. **Delete** removes the document and its file for good.

## Tags

Tags work across collections: "tax" can be on an invoice and on an insurance letter. Click a tag on the left to see
every document with it. Workspace admins and editors can rename, recolour or delete a tag from its **⋯** menu;
deleting a tag takes it off the documents and keeps the documents.

## Find a document

The search box on the Documents page looks through titles, senders, tags, notes and the text of the documents.
Documents also show up in **⌘K** and on the [search page](./search), for the people who may open them.

Brainitive reads the text of a document after you add it:

- from PDFs that contain text, directly;
- from scans and pictures, by text recognition (OCR).

That takes a few seconds per page. Until it is done the document shows **Reading…**. If the text was not read, open the
document and click **Read the text again**. On a self-hosted server the text can only be read when the
[programs for it are installed](../self-hosting/configuration#documents).

## Who can do what

| | Read | Add and change documents | Rename, share, delete the collection |
|---|---|---|---|
| The person who created the collection | yes | yes | yes |
| Workspace admins | yes | yes | yes |
| Invited with **Can edit** | yes | yes | no |
| Invited with **Can read** | yes | no | no |
| Other members, private collection | no | no | no |
| Workspace editors, collection for everyone | yes | yes | no |
| Other members, collection for everyone | yes | no | no |

Uploading into your own inbox needs the workspace role admin or editor.

## Privacy

Document files are not public. They are stored outside the public folder, and Brainitive checks on every request that
you may open the document before it sends the file. There are no share links for documents.

When someone leaves the workspace, their collections and the documents in their inbox go to the workspace owner.

Documents count towards the workspace's [file storage](./cloud-plans).

## With an AI assistant

An assistant you connected over [MCP](./ai-and-mcp) can find documents ("the invoice from Hetzner in December" — it also
searches the text read from the files), read a document's text, and file it: title, date, sender, notes, tags and the
collection. It sees only what you can open: your inbox stays yours. It cannot upload, scan or delete a document.
