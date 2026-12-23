---
title: Contracts and subscriptions
description: "Keep track of contracts and subscriptions in Brainitive: what they cost per month and per year, when they renew or end, the last day to cancel, and a reminder before it."
order: 82
---

# Contracts

Contracts keeps track of everything you pay for again and again, and of contracts that end one day: domains, hosting,
AI and software subscriptions, insurance, phone plans, rent, Spotify. For each one you see who the provider is, what it
costs, when it renews or ends, and by when you have to cancel. It lives at the workspace level, outside projects. Click
**Contracts** in the sidebar.

Business and private things can sit side by side: who sees a contract is decided by the collection it is in.

## Add a contract

Click **New contract**. Only the name is needed; add the rest when you know it.

The **quick start** buttons (Domain, Hosting, AI subscription, Streaming, Insurance, Phone plan) set the category and
how often it is paid, so you only fill in the name and the price.

- **Name** and **Provider** – what it is, and who you pay
- **Category** – one of the built-in categories: Domains, Hosting, Software & AI, Phone & internet, Insurance,
  Streaming & media, Utilities, Memberships, Rent & leasing, Banking & finance, Other
- **Collection** – where it lives and who sees it (see below)
- **Amount**, **Currency** and **Paid** – monthly, quarterly, every 6 months, yearly, every 2 years, or once
- **Started on** and **Current term ends on** – the day it renews or expires. With a start date and a billing cycle,
  Brainitive offers the end of the running term with one click
- **Renews automatically** – on that day a new term starts, until you cancel
- **Notice period in days** – how long before the end it must be cancelled
- **Remind me, days before** – see [Reminders](#reminders)
- **Customer or contract number**, **Paid with**, **Link to the portal** and **Notes**
- **Scanned contract** – a document from [Documents](./documents). Only people who can open that document see the link

Click a contract in the list to change it. From its **⋯** menu you can also mark it as cancelled or delete it.

## What the list tells you

Each row shows the contract, its provider, what it costs, and what happens next:

| You see | It means |
|---|---|
| **Renews in 12 days** | It renews automatically on that day |
| **Cancel by 15 Dec** | It renews automatically and has a notice period: this is the last day to cancel |
| **Ends in 12 days** | It does not renew: it runs out on that day |
| **Cancelled, ends 31 Jan** | You marked it as cancelled; it still runs until the end of the term |
| **Ended 30 Jun** | It is over. Ended contracts stay at the bottom of the list |

The contracts that need a decision soonest come first.

An automatically renewing contract moves on by itself: when the term is over, the next one starts and the date moves
forward by one billing cycle (by a year when the contract is paid once). You never have to update the date by hand.

## What it all costs

Above the list you see the total **per month** and **per year** of the running contracts, and what is **next to act
on** in the coming 60 days. The figures are about the place you have open: everything you can see, your personal
contracts, or one collection.

- Costs are added up per currency. Brainitive never converts between currencies.
- A quarterly or yearly price is spread evenly: 30 € per quarter counts as 10 € per month and 120 € per year.
- One-time payments and ended contracts are not counted. A cancelled contract counts until its term is over.

## Collections

A collection holds contracts that belong together ("IT & subscriptions", "Insurance", "Household") and decides who
can see them. Click **+** next to **Collections** to create one, and choose who can see it:

- **Private** – only you and the people you invite. Workspace admins can also open it.
- **Everyone in the workspace** – every member can read it; editors can add contracts.

On an empty page Brainitive offers two collections to start with: **IT & subscriptions** for the whole workspace and
**Private** for yourself and the people you invite.

Open a collection and click **Share** to invite members of the workspace: **Can read** or **Can edit** (add, change
and delete contracts). **⋯ → Edit collection** renames it or changes who sees it.

A contract without a collection is **Personal**: only you can see it, not even workspace admins. To share it, edit it
and choose a collection. A contract has one collection at a time.

Deleting a collection also deletes the contracts in it. Brainitive tells you how many before you confirm.

## Reminders

Set **Remind me, days before** and Brainitive reminds you before the last day to act: the last day to cancel when
there is a notice period, otherwise the day the term ends. For example, a contract that renews on 14 January with a
notice period of 30 days must be cancelled by 15 December; with a reminder of 14 days you hear about it on 1 December:

> “Hetzner server” renews on 14 Jan 2027. Cancel by 15 Dec 2026.

- The reminder goes to the person who added the contract, once per term, in the morning of their own time zone.
- It arrives in the [inbox](./notifications), and as a push notification or an email if you turned those on for
  **Reminders & due dates** in your profile.
- A reminder needs the day the term ends. Cancelled and ended contracts send none.

## Find a contract

The search box on the Contracts page looks through names, providers, customer and contract numbers and notes. Click a
category on the left to see only its contracts. Contracts also show up in **⌘K** and on the
[search page](./search), for the people who may open them.

## Who can do what

| | Read | Add and change contracts | Rename, share, delete the collection |
|---|---|---|---|
| The person who created the collection | yes | yes | yes |
| Workspace admins | yes | yes | yes |
| Invited with **Can edit** | yes | yes | no |
| Invited with **Can read** | yes | no | no |
| Other members, private collection | no | no | no |
| Workspace editors, collection for everyone | yes | yes | no |
| Other members, collection for everyone | yes | no | no |

Adding personal contracts needs the workspace role admin or editor.

## Privacy

When someone leaves the workspace, their collections and their personal contracts go to the workspace owner.

Contracts are part of [your personal data export](./your-profile).

The mobile and desktop apps do not show contracts yet; use Brainitive in the browser.
