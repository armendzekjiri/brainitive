# Tools: a user-level page of small tools, first one "one-time secret links"

**Branch:** feat/tools (from `release/v1.56.0`)
**Status:** done
**Started:** 2026-12-23
**Board card:** none (the Brainitive connector was not signed in for this session)

## Problem / goal
People send passwords and other secrets through chat and email, where they stay readable for ever. Brainitive gets
a **Tools** page for small helpers that belong to a person, not to a workspace or project. Its first tool shares a
secret (a text and optionally one file) through a link that destroys itself: it expires, it can be opened only a few
times, and the server can never read what is shared.

## Approach
- **User level.** `/tools` and `/tools/secrets` sit in the `auth` + `verified` group, outside every workspace prefix.
  The data has a `user_id` and nothing else. The tools are a list (`components/tools/catalog.tsx` → `TOOLS`); the next
  tool is one entry plus its page and routes.
- **The server stores only ciphertext.** The browser encrypts with a fresh random key and puts the key in the URL
  fragment, which browsers never send. The file's name and type are inside the encrypted text part.
- **Opening is two steps.** `GET /s/{id}` only describes the link (chat apps and mail scanners fetch links);
  `POST /s/{id}/reveal` is the only request that spends an open and returns ciphertext.
- **The opener proves they have the whole link.** Every POST carries an *access value* derived from the link key.
  The server keeps its hash and refuses a request without the right one before it counts or spends anything: the
  address alone (a server log, a link preview) can neither use up an open nor the five passphrase attempts. This
  goes beyond the brief ("a damaged fragment must not consume an open" is enforced by the server, not only the page).
- **One table, no trash.** A row loses its payload the moment it ends (used up, expired, wrong passphrase, deleted)
  and stays 30 days as a status line for "My links".
- **`/s/` is shared with the doc / issue share links** (`share.show`, token `[A-Za-z0-9]{20,64}`). A secret's id is
  `1-` + 32 base64url characters: the `-` after the format digit can never match the share-link pattern, so the two
  routes cannot shadow each other (a test asserts both still resolve).
- Alternatives not taken: a second request for the file (it would have to outlive the last open); one blob for
  text + file (a text-only secret would need the disk too); a Blade page for the recipient (new `<script>`s to nonce).

## Cryptographic format (version 1)
Module: `resources/js/lib/secrets/crypto.ts` (WebCrypto only, no imports). Everything binary that travels as text is
**base64url without padding**.

| Name | What |
|---|---|
| link key `K` | 32 random bytes (`crypto.getRandomValues`), only in the URL fragment: `/s/<id>#<43 chars>` |
| salt `S` | 16 random bytes per secret, stored by the server (`salt`), public |
| passphrase key `P` | only with a passphrase: `PBKDF2-HMAC-SHA-256(NFKC(passphrase) as UTF-8, S, iterations, 32 bytes)`; `iterations` = 600 000 when created, stored with the secret (`kdf_iterations`); the opening browser refuses fewer than 310 000 or more than 5 000 000 |
| input key material | `K` (32 bytes) without a passphrase, `K ‖ P` (64 bytes) with one |
| payload key | `HKDF-SHA-256(ikm, salt = S, info = "brainitive-secret-v1 payload", 32 bytes)` → AES-256-GCM |
| file key | the same with `info = "brainitive-secret-v1 file"` |
| proof | only with a passphrase: the same with `info = "brainitive-secret-v1 proof"`, 32 bytes, sent as 43 characters |
| access value | always, from `K` alone: `HKDF-SHA-256(K, salt = S, info = "brainitive-secret-v1 access", 32 bytes)`, sent as 43 characters with every request about the secret |

- **Payload** (stored in `tool_secrets.payload` as base64url): `0x01 ‖ IV (12 random bytes) ‖ AES-256-GCM(payload key,
  IV, plaintext, AAD = "brainitive-secret-v1 payload")` with the 16-byte tag at the end (WebCrypto's layout). The
  plaintext is UTF-8 JSON: `{"v":1,"text":"…","file":null | {"name":"…","type":"…","size":123}}`.
- **File** (stored as `tool-secrets/<uuid>.bin`): `0x01 ‖ IV (12) ‖ AES-256-GCM(file key, IV, file bytes,
  AAD = "brainitive-secret-v1 file")`. 29 bytes longer than the file.
- **Why the proof depends on `K`:** the server keeps `sha256(proof)` and compares in constant time (`hash_equals`).
  Because the proof is derived from the link key as well, the stored hash says nothing about the passphrase to someone
  who has the database but not the link; and the passphrase is useless without the link. Someone with the link has
  five attempts.
- **Why the access value does not:** it must tell "wrong link" from "wrong passphrase". A wrong access value is refused
  without counting; a right access value with a wrong proof is a counted passphrase attempt.
- **Link id:** `1-` + 24 random bytes (192 bits) as base64url, made by the server; only its sha256 is stored. It is
  not the key and is not derived from it.
- **Emailed code:** 6 digits from `random_int`, stored as `HMAC-SHA-256(APP_KEY, "<row id>:<code>")`, 10 minutes,
  5 tries, a new one at most every 60 seconds, at most 20 per secret, and at most 10 mails an hour to one address.
- **What the server can see:** sizes, the settings (expiry, opens, whether a passphrase / a file / an address was
  set), the label, the creator, the recipient address (encrypted at rest with `APP_KEY`), and when it was opened.
- **Reveal answer** (`application/octet-stream`): `uint32 big-endian header length ‖ header JSON ‖ file blob`. The
  header is `{"v":1,"payload":"<base64url>","opens_left":n,"file_bytes":n}`. One request, so the last open can
  delete everything the moment it is answered.
- **Size limits on the server** (it cannot count characters): payload ≤ `max_text_chars × 6 + 4096` bytes before
  base64 (JSON escapes a control character to six bytes) → `ceil(n × 4 / 3)` characters; file ≤
  `max_file_kb × 1024 + 29` bytes.
- **Password generator** (`resources/js/lib/secrets/password.ts`): `crypto.getRandomValues` with rejection sampling
  (no modulo bias); a candidate that lacks one of the chosen character classes is thrown away whole and drawn again,
  so the result is uniform over all passwords that contain every class.

## Changes
- Migrations: `2026_12_23_100000_create_tool_secrets_table.php`.
- Models / relationships: `ToolSecret` (belongs to `User`; `recipient_email` `encrypted`; everything secret `$hidden`;
  `deleting` removes the file), factory.
- Policy (+ register in AppServiceProvider): `ToolSecretPolicy` (`delete` = the creator, others 404).
- Controller / routes: `ToolController` (`tools.index`), `ToolSecretController` (`tools.secrets.index|store|destroy`),
  `PublicToolSecretController` (`tools.secrets.open|code|reveal` under `/s/{id}`), middleware `SecretLinkHeaders`,
  command `tools:prune-secrets` (scheduled every five minutes).
- Support: `App\Support\Tools\ToolSecrets` (+ `SecretReveal`, `ToolSecretLimit`), `config/tools.php`, routes in
  their own file `routes/tools.php`.
- Also touched: `PersonalDataArchive` (`secret_links.json`: settings and state, no ciphertext), `UserDeletion` and
  `E2ePrune` (files of rows that go by cascade), `LegalInfo` (privacy policy 2.6).
- Notifications: `ToolSecretOpenedNotification` (catalog type `tool_secret_opened`, new category `tools`),
  `ToolSecretCodeNotification` (mail only, sent at once, never queued: a queued job would store the code).
- Frontend: `Pages/Tools/Index.tsx`, `Pages/Tools/Secrets.tsx`, `Pages/Tools/SecretOpen.tsx`, `components/tools/`
  (`catalog`, `PasswordGenerator`, `QrCode`, `shared`), `lib/secrets/crypto.ts`, `lib/secrets/password.ts`, sidebar
  entry `tools`, types in `types/index.d.ts`.
- Dependency: `qrcode-generator` (MIT, no dependencies): the QR code of the link is drawn in the browser.
- MCP tool(s): none (a secret an AI client could read is not a secret).

## Test plan
- PHPUnit `tests/Feature/Tools/` (`TEST_DB_SUFFIX=tools`): creating + limits + caps, the page does not consume,
  reveal consumes and deletes at the last open, expiry, passphrase proof (destroyed after 5), emailed code, the
  notification, "My links", delete now, unknown / gone answer identically, the clean-up command, account deletion,
  headers, throttles, guests.
- `node --test tests/js/secrets-crypto.test.mjs`: the format above checked against Node's own `crypto`
  (PBKDF2, HKDF, AES-256-GCM), round trips, tampering, the password generator.
- e2e `e2e/tests/tools-secrets.spec.ts`: written, **not run** in this branch (the machine was busy; run it with the
  release gate).
- Results on the branch (2026-12-23): `tests/Feature/Tools` 53 tests green, `CatalogNotificationContractTest` and
  `DocumentTextTest` (both changed) green, the Node tests 11 of 11, `tsc --noEmit` clean, `pint --dirty` clean.
  **Not run here:** the full PHPUnit suite, the e2e suite, `npm run build`, the docs-site build.

## Review
- Backend, frontend and database lanes (the repository's reviewer agents, read only): 16 medium findings, no critical
  or high. Fixed: a file that cannot be read no longer spends an open (`unavailable`, 503); a code mail that fails is
  taken back on the locked row and charges neither budget; "My links" selects only what it shows and lists live links
  first; indexes fit the queries; model defaults; the key is removed from `history.state` too (`router.replace`);
  field errors clear when the field is fixed; a deleted link leaves the "Your link is ready" panel; the hidden file
  input is out of the tab order; the passphrase fields ask password managers not to save them (not verified in a
  browser).
- Not done here: the **security review**. This project runs it through Codex (`troni-security`) on a board card; no
  card and no signed-in connector in this session. It is the lane that matters most for this feature.
- Left for the merge: the changelog entry in `HelpModal.tsx` and the homepage card (`Welcome.tsx`), both outside this
  branch on purpose; the release branch has moved on (Contracts, Dashboard), see "Merge notes".

## Merge notes
Both sides append to the same places; keep both sets of lines: `SidebarPreferences::NAV` / `NAV_WEB_ONLY` (add
`'tools'`), `navItems.tsx`, `SidebarNavKey` in `types/index.d.ts`, `NotificationCatalog` (`tools` category +
`tool_secret_opened`), `EmailPreviews` (two entries + two imports), `AppServiceProvider` (policy), `UserDeletion` /
`E2ePrune` / `PersonalDataArchive` (one block each), `routes/web.php` (one `require`), `routes/console.php` (one
schedule line), `CatalogNotificationContractTest` (one line), `LegalInfo::DOCUMENTS['privacy']` (one version bump for
the release), `Privacy.tsx`, `data-inventory.md`, `package.json` / `package-lock.json` (`qrcode-generator`; run
`npm ci` afterwards). `tests/Feature/Documents/DocumentTextTest.php` now asserts that `documents` is *in*
`NAV_WEB_ONLY`, not that it is the only entry.

## Docs to update (ARCHITECTURE / CONVENTIONS / KNOWLEDGE / skills)
ARCHITECTURE "Tools", KNOWLEDGE "Tools: one-time secret links", `docs/legal/data-inventory.md`, `Pages/Privacy.tsx`
(+ version), `docs-site/guide/tools.md`, `docs-site/guide/notifications.md`, `docs-site/self-hosting/configuration.md`.

## Open questions
- Two simultaneous reveals of a one-open secret are serialized by `SELECT … FOR UPDATE` on the row; PHPUnit shows
  it sequentially only (one connection, one transaction per test). A test with two real connections is missing.
- The Node tests are not wired into CI.
- The recipient page never shows the address a code goes to (not even masked). Friendlier with a hint, but the hint
  would tell anyone who has the link part of the address.
- A secret's creator who opens their own link while signed in is not notified ("never notify the actor").
- No App API / MCP / mobile twin: `tools` is in `SidebarPreferences::NAV_WEB_ONLY`.
