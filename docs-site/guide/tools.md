---
title: Tools (one-time secrets)
description: "Send a password, a key or a file through a link that destroys itself. Brainitive encrypts it in your browser, so the server cannot read it."
order: 83
---

# Tools

Tools are small helpers that belong to you, not to a workspace or a project. Click **Tools** in the sidebar.

The first tool is **One-time secret**.

## One-time secret

Use it to send someone a password, an API key, a note or a file without leaving it readable in a chat or an email
for ever. You get a link. The link works a limited number of times and for a limited time, and then the secret is
gone.

### Create a link

1. Open **Tools → One-time secret**.
2. Type or paste the **Secret** (up to 10,000 characters), choose a **File** (one file, up to 25 MB), or both.
3. Choose the options you want (see below) and click **Create secret link**.
4. Copy the link or let the recipient scan the QR code, and send it to them.

::: warning
Copy the link at once. The link is shown one time. It is not stored anywhere, so Brainitive cannot show it again after you leave or reload
the page. If you lose it, delete the link under **My links** and create a new one.
:::

### Options

| Option | What it does |
|---|---|
| **Generate password** | Makes a random password in your browser and puts it into the secret field. You choose the length (8 to 64 characters), the kinds of characters, and whether to leave out characters that look alike (l, 1, I, O, 0) |
| **Passphrase** | The recipient must type it to open the link. Tell it to them another way than the link, for example in a call. After 5 wrong attempts the secret is destroyed |
| **Expires after** | 1 hour, 1 day, 7 days, 30 days or 90 days. 7 days if you do not change it |
| **Can be opened** | 1 to 10 times. After the last time the secret is deleted |
| **Only for one email address** | The recipient must enter a 6-digit code that Brainitive emails to this address. The code works for 10 minutes. Brainitive does not send the link for you |
| **Label** | A name for your own list, for example "Database password for Sam". It is not encrypted, so do not put the secret here |
| **Tell me when it is opened** | You get a notification with the label and the time. It never says anything about the content |

### What the recipient sees

The recipient needs no account. The link opens a page that says a secret was shared, and whether a passphrase or a
code from their email is needed. Nothing happens to the secret until they click **Reveal the secret**. Then they see
the text with a **Copy** button, and a **Download** button if there is a file. The page also says how many times the
link can still be opened.

Opening the page does not use up the link. Chat apps and mail scanners open links on their own, so only the click on
**Reveal the secret** counts.

A link that was used up, has expired or was deleted shows one message: **This secret is no longer available**.

If the page says **This link is incomplete**, the last part of the link (after the `#` sign) got lost on the way.
Send the whole link again. Nothing was used up.

### My links

Below the form, **My links** lists the links you created, with their label, when you created them, when they expire
and their state:

| State | Meaning |
|---|---|
| **Waiting** | Nobody has opened it yet |
| **Opened 1 of 3** | It was opened, and can still be opened |
| **Used up** | It was opened as often as you allowed. The secret is deleted |
| **Expired** | Its time ran out. The secret is deleted |
| **Destroyed after wrong passphrases** | Someone typed a wrong passphrase 5 times. The secret is deleted |
| **Deleted by you** | You clicked **Delete now** |

Click **Delete now** to end a link at once. The list never shows the secret or the link itself. A link that has
ended stays in the list for 30 days.

### How it is protected

- **Encrypted in your browser.** Before anything is sent, your browser encrypts the text and the file (and the
  file's name) with a new random key. The server stores only the encrypted data. It cannot read it.
- **The key is part of the link.** It is the part after the `#` sign. Browsers never send that part to a server, so
  the key reaches only the people you give the link to.
- **A passphrase adds a second key.** With a passphrase the link alone cannot decrypt the secret. The passphrase
  never leaves your browser either.
- **Deleted, not hidden.** With the last open, at the expiry or when you delete a link, the encrypted data is
  deleted from the server.

Anyone who has the whole link can open it. Send it only to the person it is for, and add a passphrase or an email
address when it matters.

This page needs a secure connection (https). Without one, browsers do not offer encryption, and the page says so
instead of sending anything.

## On your own server

The limits can be changed with [environment variables](../self-hosting/configuration#tools). The encrypted files are
stored on the server's private disk and removed by the [scheduler](../self-hosting/queue-and-scheduler).

## Related

- [Notifications](./notifications) – the **Tools** category decides how "your link was opened" reaches you
- [Sharing](./sharing) – read-only links to documents and issues
