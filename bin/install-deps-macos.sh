#!/usr/bin/env bash
# The Homebrew list alone left whisper, tusd, and the browser assets for later.
# bin/macos.sh installs those, starts tusd when the port is free, and only
# prints a check when one is already there.
exec "$(cd "$(dirname "$0")" && pwd)/macos.sh"
