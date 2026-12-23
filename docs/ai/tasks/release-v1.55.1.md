# Release v1.55.1

A fix release cut on the day of v1.55.0, to get the pipelines green on their own again.

## What happened with v1.55.0

- The pre-release run failed on three journeys against dev.brainitive.app (the same three as for
  v1.54.0), so the release pull request to `main` was opened by hand (#177).
- On `main` the Release run passed and published v1.55.0. The Deploy run failed on the Gantt journey
  and skipped the production deploy; a re-run of the failed job passed and deployed.
- The CLA check had not started on any pull request since 2026-12-04.

## Branches merged

| Branch | What |
|---|---|
| `fix/flaky-e2e-and-dev-journeys` | Plans: the chart no longer jumps while a plan saves (the cause of the Gantt failure). Journeys: Gantt, time zone, and the three that failed on dev only. Details: `fix-flaky-e2e-and-dev-journeys.md`. |

Not in the repository: the repository Actions policy that lets the CLA workflow run on
`pull_request_target` again (see KNOWLEDGE.md).

## Gate (local, 2026-12-22)

- Pint: passed. `tsc --noEmit`: clean. `npm run build`: exit 0.
- PHPUnit (PostgreSQL): 2,487 passed (37,042 assertions).
- e2e, Chromium, whole suite in four shards of three workers (one run of all of it was stopped
  halfway by the machine running out of memory): 105 + 87 + 95 + 95 passed, 0 failed, 0 flaky.

## To confirm after the merge

- The pre-release run against dev: the three dev-only journeys (the project-icon one rests on an
  assumption about nginx's file cache that could not be checked from here).
- The CLA check on this release's pull request.
