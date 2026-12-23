---
title: Filters and the query language
description: "Search issues across every project in Brainitive with a condition builder or a query language (like JQL): fields, operators, functions, saved and shared filters."
order: 16
---

# Filters

**Filters** in the sidebar searches the issues of every project you can open in the workspace. Build the search
from conditions, or write it as a query. Keep a search as a **saved filter** to use it again and to show it on
your [dashboard](./dashboard).

## Search with conditions

The **Basic** view has one row per condition: a field, how it compares, and a value.

1. Click **Add a condition**.
2. Choose the field (Assignee, Status, Label, Due date …), the comparison (is, is not, is any of, contains, is
   empty …) and the value. Values are suggested as you type.
3. With more than one condition, choose whether issues must match **all** or **any** of them.
4. **Sort by** orders the result.

The result updates as you change the rows. Below the rows you see the same search as a query.

## Search with a query

Switch to **Query** to write the search as text. Press **Enter** or click **Search** to run it. While you type,
field names, keywords and the values of a field are suggested; press **Tab** or **Enter** to take one.

```
assignee = me() AND statusCategory != done AND due <= 7d ORDER BY priority DESC
```

A query is conditions joined by `AND` and `OR`, with brackets where needed, and an optional `ORDER BY` at the end.
Upper and lower case do not matter, for keywords and for names. Put a value in quotes when it has spaces or
special characters: `status = "In Review"`.

`AND` binds tighter than `OR`: `a OR b AND c` means `a OR (b AND c)`. `NOT` negates what follows it.
Queries with brackets or `NOT` can only be edited in the Query view.

If the query has a mistake, Brainitive says what is wrong and marks the place. A name that does not exist
(a label that was renamed, say) is no mistake: the condition matches nothing and a note tells you which name.

### Operators

| Operator | Meaning | Example |
|---|---|---|
| `=` `!=` | is, is not | `priority = High` |
| `IN (…)` `NOT IN (…)` | any of, none of | `label IN (bug, regression)` |
| `IS EMPTY` `IS NOT EMPTY` | has no value, has one | `assignee IS EMPTY` |
| `~` `!~` | contains, does not contain (text) | `title ~ login` |
| `<` `<=` `>` `>=` | before / after, less / more | `due < today()` |

"Is not" includes issues with no value: `assignee != me()` also finds unassigned issues.

### Fields

| Field | What it is | Compares with |
|---|---|---|
| `project` | Project, by key or name | `=` `!=` `IN` |
| `board` | Board name | `=` `!=` `IN` |
| `status` | Column name | `=` `!=` `IN` |
| `statusCategory` | `"to do"`, `"in progress"` or `done` | `=` `!=` `IN` |
| `type` | Issue type | `=` `!=` `IN` |
| `priority` | Priority | `=` `!=` `IN`, empty |
| `assignee`, `reporter`, `creator` | A person, by name or email, or `me()` | `=` `!=` `IN`, empty |
| `label` | Label | `=` `!=` `IN`, empty |
| `sprint` | Sprint name, or `openSprints()`, `futureSprints()`, `closedSprints()` | `=` `!=` `IN`, empty |
| `release` | Release name | `=` `!=` `IN`, empty |
| `parent` | Key of the parent issue | `=` `!=` `IN`, empty |
| `key` | Issue key | `=` `!=` `IN` |
| `title` | Title | `~` `!~` `=` `!=` |
| `description` | Description | `~` `!~`, empty |
| `text` | Title, description or key | `~` `!~` |
| `points` | Story points | `=` `!=` `<` `<=` `>` `>=`, empty |
| `created`, `updated`, `resolved` | When it was created, last changed, done | dates |
| `due`, `start` | Due date, start date | dates, empty |

Also understood: `summary` for `title`, `issuetype` for `type`, `fixVersion` for `release`, `labels`,
`storyPoints`, `category`, `completed`.

### Dates

A date value is one of:

- a day: `2026-12-31`
- a span from now: `7d` (in seven days), `-7d` (seven days ago), with `h`, `d`, `w`, `m`, `y`
- a function: `now()`, `today()`, `startOfWeek()`, `endOfWeek()`, `startOfMonth()`, `endOfMonth()`, `startOfYear()`

Days are your own days, in your time zone. `created = 2026-12-01` means any time on that day.

```
due < today() AND statusCategory != done          overdue
due <= endOfWeek()                                due this week or earlier
created >= -7d                                    created in the last seven days
resolved >= startOfMonth()                        done this month
```

### Sorting

`ORDER BY` takes up to five fields, each with `ASC` (the default) or `DESC`:
`ORDER BY priority DESC, due`. You can sort by key, project, type, status, priority, assignee, title, points,
created, updated, due, start and resolved. `priority DESC` puts the most important first. Issues without a
value come last.

## Saved filters

Click **Save as**, give the filter a name and choose who can use it:

- **Only me**
- **Everyone in the workspace** – each person gets the issues they themselves may open. Sharing a filter shares
  the question, never the answer.

Saved filters are listed on the left. Open one, change it and click **Save** to update it; the owner and
workspace admins can change or delete a shared filter. **Ready-made** filters (My open issues, Due this week,
Overdue, Unassigned …) are always there.

A saved filter always shows what matches now. To show it on your dashboard, add a **Filter results**,
**Filter count** or **Issues by …** widget and choose the filter.
