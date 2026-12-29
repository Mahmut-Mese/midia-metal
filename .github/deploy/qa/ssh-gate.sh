#!/bin/sh
# Installed privately in control/. The forced command passes no arguments.
set -eu
[ "$#" -eq 0 ] || exit 1
gate="${0%/*}/ssh-gate.py"

# Hostinger can remove the system python3 link during a runtime upgrade.
# Probe only provider paths. Never read the archive or run the SSH command here.
for python in /opt/alt/python311/bin/python3 /usr/bin/python3 /opt/alt/python3[1-9][0-9]/bin/python3.[1-9][0-9]; do
    [ -x "$python" ] || continue
    if "$python" -E -s -B -c '
import os, signal, sys
if sys.version_info < (3, 9) or not callable(getattr(signal, "pidfd_send_signal", None)):
    sys.exit(1)
os.close(os.pidfd_open(os.getpid()))
' </dev/null >/dev/null 2>&1; then
        exec "$python" -E -s -B "$gate"
    fi
done

echo 'No compatible Python interpreter for the QA gate.' >&2
exit 127
