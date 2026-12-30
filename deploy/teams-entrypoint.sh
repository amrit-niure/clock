#!/bin/bash
set -e

# Keep Kimai's normal entrypoint responsible for installation and the web server.
# A failed report is retried once a minute during the midnight hour in Darwin.
(
  completed=''
  while true; do
    today=$(TZ=Australia/Darwin date +%F)
    if [ -n "${TEAMS_WORKFLOW_URL:-}" ] && [ "$(TZ=Australia/Darwin date +%H)" = '00' ] && [ "$completed" != "$today" ]; then
      if su -s /bin/sh www-data -c '/opt/kimai/bin/console kimai:bundle:teams:daily-report --env=prod --no-interaction'; then
        completed=$today
      fi
    fi
    delay=$((60 - $(date +%s) % 60))
    sleep "$delay"
  done
) &
exec /entrypoint.sh
