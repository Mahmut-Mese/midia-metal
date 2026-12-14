#!/bin/sh
# Installed in .midia-live/shared. Hostinger fires at 12:55 and 13:55 UTC.
set -eu

london_time=$(TZ=Europe/London /bin/date +%H:%M)
if [ "$london_time" != "13:55" ]; then
    echo "DPD skipped at $london_time UK time. Daily booking runs at 13:55 UK time."
    exit 0
fi

cd -P "$(dirname "$0")/../current/backend"
exec /opt/alt/php83/usr/bin/php artisan shipping:book-dpd-pickups --no-interaction
