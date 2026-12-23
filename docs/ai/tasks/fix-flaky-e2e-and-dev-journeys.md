# fix/flaky-e2e-and-dev-journeys (v1.55.1)

## Why

The v1.55.0 release showed four things that keep a green release from happening on its own:

1. **Deploy to production was skipped**: `live-boards.spec.ts` (Gantt) failed twice in the Deploy run on
   `main`, while the Release run on the same commit passed it.
2. **`timezone-sync.spec.ts`** failed once (passed on retry) in the Release run.
3. **Three journeys fail on dev.brainitive.app** in every pre-release run since v1.54.0, so
   "Ready for main" never opens the release pull request.
4. **The CLA check** ends in `startup_failure` on every pull request since 2026-12-04.

## Causes and changes

| What | Cause | Change |
|---|---|---|
| Gantt journey | A real UI bug. The save status beside the plan's name had the width of its text. At some widths the header buttons wrapped on and off the title's line when the text changed ("Unsaved changes" ↔ "Saving…"), so the chart moved by a row (44 px) during every save. The journey's mouse press landed during that. Seen in the failed run's video. | `Pages/Plans/Show.tsx`: the status has a fixed slot (`w-48`, truncated, full text as tooltip). New journey `plan-header.spec.ts` checks the chart's position for every status text at five widths. The Gantt journey also waits for the row to be saved before it draws the bar. |
| Time zone journey | It saves a zone on the seeded owner, which the other workers share: a page they open saves their browser's zone on the same account in between. | Saving and reading back is repeated until the journey's own value shows (`toPass`); the last step only checks that this browser stays quiet. |
| dev: page title | The dev instance is named "Brainitive Dev". | The journey accepts one more word after "Brainitive". |
| dev: focus mode | With the realtime server the editor becomes editable once connected. The journey typed before that, and the keys were app shortcuts ("n" opened the Create dialog). | It clicks the editable element and waits for focus before typing. |
| dev: project icon | The old file answered 200 with the same ETag from nginx after the delete: most likely nginx's open-file cache (not confirmed on the server). | On a remote server the journey waits up to 150 s for the 403/404. |
| CLA | GitHub blocks `pull_request_target` on public repositories since 2026-12-02 unless a repository Actions policy allows it. | Repository policy "CLA check may run on pull_request_target" (id 38507), limited to `.github/workflows/cla.yml`, events `pull_request_target` and `issue_comment`. A setting, not a file in this repository. |

## Checks

- `plan-header.spec.ts`: before the fix the chart sat at 410 px for most texts and 454 px for
  "Saved 12 minutes ago" (1280 px wide); after it, one position per width.
- Affected journeys locally (Chromium): 14 passed. The Gantt journey passed 6 of 6 before the change
  as well, so the local run does not prove the fix; the cause was read from the CI video.
- The dev-only fixes can only be confirmed by the pre-release run against dev.
- Full gate: see `release-v1.55.1.md`.
