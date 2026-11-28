#!/bin/bash
# Stops the recorder. Settings (including the token) are removed too.
: "${MEDIADIR:=/home/fpp/media}"
"$(dirname "$0")/start.sh" stop
rm -f "${MEDIADIR}/config/rrl-recorder.json" "${MEDIADIR}/plugindata/rrl-recorder-status.json"
