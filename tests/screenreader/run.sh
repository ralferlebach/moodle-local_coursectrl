#!/usr/bin/env bash
# Run the screen reader stories with Orca (Linux).
#
# Usage: run.sh <report.md>
#
# Needs: orca, at-spi2-core, xvfb, openbox, xdotool, dbus, speech-dispatcher; "npm ci" in ../playwright;
# the variables printed by tests/playwright/seed.php of the three plugins (see README.md).
# The speech service discards the sound; what Orca says is read from its debug log.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
report=$(realpath -m "$1")
if [[ -z "${SCREENREADER_SESSION:-}" ]]; then
  exec env SCREENREADER_SESSION=1 dbus-run-session -- bash "$here/run.sh" "$report"
fi

work=$(mktemp -d)
export HOME="$work" XDG_RUNTIME_DIR="$work/run" XDG_CONFIG_HOME="$work/config" DISPLAY=":${SCREENREADER_DISPLAY:-77}"
export GTK_MODULES=gail:atk-bridge ACCESSIBILITY_ENABLED=1 ORCA_LOG="$work/orca.log" PLAYWRIGHT_DIR="$here/../playwright"
mkdir -m 700 "$XDG_RUNTIME_DIR"
mkdir -p "$XDG_CONFIG_HOME/speech-dispatcher"
printf 'LogLevel 1\nAudioOutputMethod "alsa"\nAddModule "dummy" "sd_dummy" ""\nDefaultModule dummy\n' \
  > "$XDG_CONFIG_HOME/speech-dispatcher/speechd.conf"

pids=()
stop() {
  for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || true; done
  pkill -f "socket-path $XDG_RUNTIME_DIR" 2>/dev/null || true
}
trap stop EXIT
Xvfb "$DISPLAY" -screen 0 1280x1000x24 >/dev/null 2>&1 &
pids+=($!)
sleep 1
/usr/libexec/at-spi-bus-launcher --launch-immediately >/dev/null 2>&1 &
pids+=($!)
openbox >/dev/null 2>&1 &
pids+=($!)
gsettings set org.gnome.desktop.interface toolkit-accessibility true 2>/dev/null || true
# The Python the distribution built the accessibility bindings for.
# Its log is written line by line, otherwise the last words would appear with the next ones.
cat > "$work/start_reader.py" <<'PY'
import builtins
import os
import runpy
import sys

original = builtins.open


def line_buffered(file, mode='r', buffering=-1, *args, **kwargs):
    return original(file, mode, 1 if file == os.environ['ORCA_LOG'] else buffering, *args, **kwargs)


builtins.open = line_buffered
sys.argv = [sys.argv[1], '--replace', '--debug-file=' + os.environ['ORCA_LOG']]
runpy.run_path(sys.argv[0], run_name='__main__')
PY
"${ORCA_PYTHON:-python3}" "$work/start_reader.py" "$(command -v orca)" > "$work/orca.out" 2>&1 &
pids+=($!)
for _ in $(seq 1 60); do
  if grep -aq 'Screen reader on' "$ORCA_LOG" 2>/dev/null; then break; fi
  sleep 0.5
done
if ! grep -aq 'Screen reader on' "$ORCA_LOG" 2>/dev/null; then
  cat "$work/orca.out"
  echo "Orca did not start" >&2
  exit 2
fi
node "$here/stories.js" "$report"
