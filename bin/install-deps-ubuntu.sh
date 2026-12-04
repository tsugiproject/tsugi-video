#!/usr/bin/env bash
# The package list alone left whisper, tusd, and the browser assets for later.
# bin/ubuntu.sh installs those and only prints a check when one is already there.
exec "$(cd "$(dirname "$0")" && pwd)/ubuntu.sh" "$@"
