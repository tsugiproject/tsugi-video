#!/bin/bash
# Prepare mounts and config, then run Apache or the worker loop.
set -euo pipefail

cd /var/www/video-server

role="${1:-web}"

# A plain directory here is the container disk. Creating the trees on it
# would fill the container instead of the disk you meant to mount.
require_mount() {
    local path="$1"
    local label="$2"
    if [[ ! -d "$path" ]]; then
        echo "Refusing to start: $label is missing ($path). Mount a filesystem there." >&2
        exit 1
    fi
    local here parent
    here="$(stat -c '%d' "$path")"
    parent="$(stat -c '%d' "$(dirname "$path")")"
    if [[ "$here" == "$parent" ]]; then
        echo "Refusing to start: $label is not a mounted filesystem ($path)." >&2
        exit 1
    fi
}

# serve publishes playback only. manage encodes, and it is the image the worker uses.
layout="${VIDEO_ROLE:-manage}"

require_mount /data/published "published disk"
if [[ "$layout" == "serve" ]]; then
    install -d -o www-data -g www-data -m 0770 \
        /data/published/work \
        /data/published/media \
        /var/www/video-server/var
    chown www-data:www-data /data/published /var/www/video-server/var
else
    require_mount /data/uploads "upload disk"
    install -d -o www-data -g www-data -m 0770 \
        /data/uploads/collections \
        /data/uploads/tus-staging \
        /data/published/work \
        /data/published/media \
        /var/www/video-server/var
    # The mount roots stay root-owned otherwise, and doctor reports storage as not writable.
    chown www-data:www-data /data/uploads /data/published /var/www/video-server/var
fi

if [[ -f /config/config.php ]]; then
    ln -sfn /config/config.php /var/www/video-server/config.php
else
    if [[ -L /var/www/video-server/config.php ]]; then
        rm /var/www/video-server/config.php
    fi
    php /usr/local/bin/video-render-config.php
fi

php /usr/local/bin/video-wait-mysql.php

# Web and worker both run this. The lock keeps them from creating tables at once.
runuser -u www-data --preserve-environment -- \
    flock /var/www/video-server/var/install.lock \
    /usr/local/bin/php /var/www/video-server/bin/install.php

if [[ "$role" == "worker" ]]; then
    if [[ "$layout" == "serve" ]]; then
        echo "The serving image does not encode. Run the worker from the manage image." >&2
        exit 1
    fi
    echo "worker: one job at a time, then a check every 60s"
    trap 'exit 0' TERM INT
    while true; do
        runuser -u www-data --preserve-environment -- \
            /usr/local/bin/php /var/www/video-server/bin/worker.php || true
        sleep 60 &
        wait $! || true
    done
fi

if [[ "$role" != "web" ]]; then
    exec "$@"
fi

if php -r 'exit(((require "/var/www/video-server/config.php")["tus"]["enabled"] ?? false) ? 0 : 1);'; then
    runuser -u www-data --preserve-environment -- \
        /usr/local/bin/php /var/www/video-server/bin/tusd.php &
    tusd_pid=$!
    sleep 1
    if ! kill -0 "$tusd_pid" 2>/dev/null; then
        echo "tusd exited. Folder upload will not run." >&2
    fi
fi

if [[ "$layout" == "serve" ]]; then
    echo "serve: ${VIDEO_BASE_URL:-http://localhost:8080}"
else
    echo "manage: ${VIDEO_MANAGE_URL:-http://localhost:8081}"
fi
exec apache2-foreground
