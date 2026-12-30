# Teams daily work report

The local Compose deployment can post one report for the previous Australia/Darwin calendar day at midnight. It lists active, non-system users, their recorded time and their expected time from Who's working, including exceptions. People scheduled to work with no time recorded are marked `NO TIME LOGGED`. Users without a saved schedule are labelled `schedule not set`; no individual messages are sent.

Time entries and scheduled blocks are intersected with the Darwin day. Schedules use each person's own timezone, including daylight-saving changes. Open timers are counted up to the report boundary and marked as running. For an entry crossing the boundary, Kimai's total duration after breaks is apportioned across the entry; Kimai does not record when a break occurred.

## Setup

1. Choose a Teams channel whose members may see everyone's hours. In Teams Workflows, create a workflow using **When a Teams webhook request is received**, followed by the action to post the adaptive card to that channel. Configure the trigger to accept requests from Kimai (for a simple URL-only setup, select the option that allows anyone with the URL). Add a co-owner so the workflow continues if its owner leaves.
2. Put the workflow URL in `deploy/.env` as `TEAMS_WORKFLOW_URL=...`. Treat it as a password; don't commit it or paste it into logs. The URL must use HTTPS. The URL-only integration does not support workflows that require a separate bearer token.
3. From `kimai-main/deploy`, run `docker compose up -d kimai`. The scheduler is part of the Kimai container. An empty URL disables sending. Kimai and its database must be running at midnight. Failed sends are retried once a minute until 01:00 Darwin time; there is no automatic catch-up after that hour.
4. Preview without sending or marking the report as sent:

   ```sh
   docker compose exec -u www-data kimai /opt/kimai/bin/console kimai:bundle:teams:daily-report --preview --env=prod
   ```

   Add `--date=2026-01-05` to preview a specific Darwin date. Output includes personal timesheet data, so handle it accordingly.

The report is recorded as sent only after the workflow endpoint accepts it. A database lock prevents concurrent scheduled jobs. If the process stops after Teams accepts the request but before the database records success, a retry may post a duplicate. Workflow acceptance does not prove the channel post succeeded; check the workflow's run history when diagnosing delivery.

The scheduled wrapper is configured by `deploy/docker-compose.yml`. Other production deployments must run `kimai:bundle:teams:daily-report --env=prod` from their own scheduler during the midnight hour in Australia/Darwin, with `TEAMS_WORKFLOW_URL` available to the command.
