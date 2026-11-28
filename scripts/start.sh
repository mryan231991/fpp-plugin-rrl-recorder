#!/bin/bash
# Start, stop or restart the request recorder in the background.
#   start.sh [start|stop|restart|status]
: "${MEDIADIR:=/home/fpp/media}"
DIR="$(cd "$(dirname "$0")/.." && pwd)"
PIDFILE="${MEDIADIR}/plugindata/rrl-recorder.pid"
LOG="${MEDIADIR}/logs/rrl-recorder.log"
mkdir -p "${MEDIADIR}/plugindata" "${MEDIADIR}/logs"

running() {
    [ -f "$PIDFILE" ] || return 1
    local p; p=$(cat "$PIDFILE" 2>/dev/null)
    [ -n "$p" ] && [ -r "/proc/$p/cmdline" ] && tr '\0' ' ' < "/proc/$p/cmdline" 2>/dev/null | grep -q 'recorder.py'
}

stop() {
    running || return 0
    local p; p=$(cat "$PIDFILE")
    kill "$p" 2>/dev/null || sudo -n kill "$p" 2>/dev/null
    for _ in $(seq 1 60); do running || break; sleep 0.5; done   # it saves before exiting
    running && { kill -9 "$p" 2>/dev/null || sudo -n kill -9 "$p" 2>/dev/null; }
    rm -f "$PIDFILE"
}

start() {
    running && return 0
    # Keep the log from growing forever: trim to the last 2000 lines.
    if [ -f "$LOG" ] && [ "$(wc -l < "$LOG")" -gt 5000 ]; then
        tail -n 2000 "$LOG" > "$LOG.tmp" && mv "$LOG.tmp" "$LOG"
    fi
    MEDIADIR="$MEDIADIR" nohup setsid python3 "$DIR/recorder.py" >> "$LOG" 2>&1 < /dev/null &
    echo $! > "$PIDFILE"
    chmod 666 "$PIDFILE" "$LOG" 2>/dev/null
}

case "${1:-start}" in
    stop) stop ;;
    restart) stop; start ;;
    status) if running; then echo "running $(cat "$PIDFILE")"; else echo "stopped"; fi ;;
    *) start ;;
esac
