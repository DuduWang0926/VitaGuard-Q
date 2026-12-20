#!/bin/sh
# Run a project script from WSL, preferring a native interpreter.
set -eu
if command -v python3 >/dev/null; then exec python3 -B "$@"; fi
script=$1
shift
winlocal=$(cd /mnt/c && /mnt/c/Windows/System32/cmd.exe /d /c "echo %LOCALAPPDATA%" | tr -d "\r")
for python in "$(wslpath -u "$winlocal")"/Programs/Python/Python3*/python.exe; do
    if [ -x "$python" ]; then
        export WSLENV="VITAGUARD_DEVICE_KEY${WSLENV:+:$WSLENV}"
        exec "$python" -B "$(wslpath -w "$script")" "$@"
    fi
done
echo "Python 3.9+ required" >&2
exit 1
