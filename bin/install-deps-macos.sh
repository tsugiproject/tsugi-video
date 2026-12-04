#!/usr/bin/env bash
# The Homebrew list alone left whisper, tusd, and the browser assets for later.
# php bin/startmac.php checks those, installs what is missing, and starts tusd
# when the port is not already open.
cd "$(dirname "$0")/.."
if command -v php >/dev/null 2>&1; then
    exec php bin/startmac.php
fi
exec bash bin/macos.sh
