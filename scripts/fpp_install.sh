#!/bin/bash
# Runs on install and after each plugin update (as root). Restarts the recorder so new code takes effect.
DIR="$(cd "$(dirname "$0")/.." && pwd)"
chmod +x "$DIR"/scripts/*.sh "$DIR"/recorder.py 2>/dev/null
"$DIR/scripts/start.sh" restart
echo "Rocky Ridge Lights Request Recorder installed and started."
