---
title: Contracts and warranties
description: "Keep track of what is running in Brainitive: contracts and subscriptions with their renewal dates and the last day to cancel, warranties with the day they end, and reminders you design yourself."
order: 82
---

# Contracts and warranties

Contracts & warranties answers one question: what is running, and when does it end? It keeps two kinds of things:

- **Contracts** – everything that runs until you cancel it or it runs out: domains, hosting, AI and software
  subscriptions, insurance, phone plans, rent, Spotify.
- **Warranties** – things you bought, and until when their warranty holds: a laptop, a dishwasher, a bike.

It lives at the workspace level, outside projects. Click **Contracts** in the sidebar. Business and private things can
sit side by side: who sees an entry is decided by the collection it is in.

## Add a contract

Click **New contract**. Only the name is needed; add the rest when you know it.

- **Name** and **Provider** – what it is, and who you pay
- **Collection** – where it lives and who sees it (see below)
- **Started on** and **Current term ends on** – the day it renews or expires. With a start date and a billing cycle,
  Brainitive offers the end of the running term with one click
- **Renews automatically** – on that day a new term starts, until you cancel
- **Notice period in days** – how long before the end it must be cancelled
- **Reminder** – see [Reminders](#reminders)
- **Amount**, **Currency** and **Paid** – monthly, quarterly, every 6 months, yearly, every 2 years, or once
- **Customer or contract number**, **Paid with**, **Link to the portal** and **Notes**
- **Scanned contract** – a document from [Documents](./documents). Only people who can open that document see the link

## Add a warranty

Click **New warranty**.

- **Product** and **Bought from**
- **Bought on** and **Warranty until** – the last day the warranty holds
- **Reminder** – see [Reminders](#reminders)
- **Price** and **Currency**
- **Serial or order number**, **Link** and **Notes**
- **Receipt** – a document from [Documents](./documents), for example the scanned invoice

A warranty has no billing cycle, renewal or notice period. An entry stays what it was created as: a contract does not
become a warranty later.

Click an entry in the list to change it. From its **⋯** menu you can also mark a contract as cancelled, or delete the
entry.

## What the list tells you

Each row shows the entry, its provider or shop, and what happens next:

| You see | It means |
|---|---|
| **Renews in 12 days** | The contract renews automatically on that day |
| **Cancel by 15 Dec** | It renews automatically and has a notice period: this is the last day to cancel |
| **Ends in 12 days** | The contract does not renew: it runs out on that day |
| **Cancelled, ends 31 Jan** | You marked it as cancelled; it still runs until the end of the term |
| **Ended 30 Jun** | The contract is over |
| **Warranty until 14 Mar 2028** | The warranty holds until that day |
| **Warranty ends in 20 days** | It ends within the next 60 days |
| **Warranty expired** | It is over |

What needs a decision soonest comes first; what is over sinks to the bottom.

An automatically renewing contract moves on by itself: when the term is over, the next one starts and the date moves
forward by one billing cycle (by a year when the contract is paid once). You never have to update the date by hand.

On the left, **Show** switches between everything, only contracts and only warranties.

## The overview

Above the list you see, for the place you have open (everything, your personal entries, or one collection):

- **Running** – how many contracts are running and how many warranties are still valid. Below it, as a side note, what
  the running contracts cost per month and per year.
- **Ending in the next 60 days** – what stops running soon: warranties, and contracts that do not renew by themselves
  or that you cancelled.
- **Next to act on** – what needs a decision first.

Costs are optional and never the point: they are added up per currency (never converted), a quarterly or yearly price
is spread evenly, and one-time payments, warranties and ended contracts are not counted.

## Collections

A collection holds entries that belong together ("IT & subscriptions", "Insurance", "Household devices") and decides
who can see them. Collections are the one way to sort; there are no categories. Click **+** next to **Collections** to
create one, and choose who can see it:

- **Private** – only you and the people you invite. Workspace admins can also open it.
- **Everyone in the workspace** – every member can read it; editors can add contracts and warranties.

On an empty page Brainitive offers two collections to start with: **IT & subscriptions** for the whole workspace and
**Private** for yourself and the people you invite.

Open a collection and click **Share** to invite members of the workspace: **Can read** or **Can edit**.
**⋯ → Edit collection** renames it or changes who sees it.

An entry without a collection is **Personal**: only you can see it, not even workspace admins. To share it, edit it
and choose a collection.

Deleting a collection also deletes what is in it. Brainitive tells you how many entries before you confirm.

## Reminders

Tick **Remind me** and decide how the reminders come:

- **First reminder** – so many days, weeks or months before the day to act. For a contract that is the last day to
  cancel (the end of the term minus the notice period); for a warranty it is the day it ends.
- **How many reminders** and **Every … days** – one reminder, or a series: for example 3 months before, then every
  3 days, 5 in total. That is also what Brainitive suggests when you switch the reminder on.

> “Hetzner server” renews on 14 Jan 2027. Cancel by 15 Dec 2026.
>
> The warranty for “Bosch dishwasher” ends on 14 Mar 2028.

- Reminders go to the person who added the entry, in the morning of their own time zone, one at a time. A series says
  which one it is ("Reminder 2 of 5"). If that person has left the workspace or can no longer open the entry, the
  owner of its collection is reminded instead.
- The first reminder can be up to 36 months (156 weeks, 1095 days) before. When you change a reminder after one was
  sent, the new one counts as a new series and reminds again.
- They arrive in the [inbox](./notifications), and as a push notification or an email if you turned those on for
  **Reminders & due dates** in your profile.
- **Stop reminding me** – open the entry (the reminder links to it) and click **Stop reminding me**. That stops the
  reminders for the running term; **Remind me again** switches them back on. When an automatically renewing contract
  moves to its next term, its reminders start again by themselves.
- No reminder comes after the day to act, and none for cancelled or ended entries. A reminder needs the day the term
  or the warranty ends.

## Find an entry

The search box on the page looks through names, providers, customer, serial and order numbers and notes. Contracts and
warranties also show up in **⌘K** and on the [search page](./search), for the people who may open them.

## Who can do what

| | Read | Add and change entries | Rename, share, delete the collection |
|---|---|---|---|
| The person who created the collection | yes | yes | yes |
| Workspace admins | yes | yes | yes |
| Invited with **Can edit** | yes | yes | no |
| Invited with **Can read** | yes | no | no |
| Other members, private collection | no | no | no |
| Workspace editors, collection for everyone | yes | yes | no |
| Other members, collection for everyone | yes | no | no |

Adding personal entries needs the workspace role admin or editor. The reminders of an entry can be stopped by the
person who added it and by everyone who may change it.

## Privacy

When someone leaves the workspace, their collections and their personal entries go to the workspace owner.

Contracts and warranties are part of [your personal data export](./your-profile).

The mobile and desktop apps do not show them yet; use Brainitive in the browser.

## With an AI assistant

An assistant you connected over [MCP](./ai-and-mcp) can list your contracts and warranties ("what do I have to cancel in the
next 30 days?", "what do my subscriptions cost per year?"), add and change entries with their reminder, and stop the
reminders of the running term. It sees only what you can open: your personal entries stay yours. It cannot delete an entry.
