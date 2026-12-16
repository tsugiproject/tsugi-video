#!/usr/bin/env bash
# One idempotent Ubuntu setup. Run it as root: sudo bash bin/ubuntu.sh
# Each line is "<name> - check" when that piece is already usable, or
# "<name> - installed" (or built, linked, enabled) when this run had to fix it.
#
# apt and Apache stay root. Anything that leaves a file the site will read or
# write is sudo -u www-data, so the app does not end up owned by root.
# tusd is the pinned release binary, so a Go compiler is not installed.
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
cd "$repo"

if [[ "$(uname -s)" != "Linux" ]]; then
    echo "bin/ubuntu.sh is for Ubuntu. This machine is $(uname -s)." >&2
    exit 1
fi

if [[ "${EUID}" -ne 0 ]]; then
    echo "bin/ubuntu.sh is run as root: sudo bash bin/ubuntu.sh" >&2
    exit 1
fi

tusd_version='2.10.1'
problems=0
export DEBIAN_FRONTEND=noninteractive

# Drop from root to the account Apache and tusd run as.
as_www() {
    sudo -u www-data -- env HOME="$repo" "$@"
}

check() {
    printf '%s - check\n' "$1"
}

fixed() {
    printf '%s - %s\n' "$1" "$2"
}

problem() {
    printf '%s - %s\n' "$1" "$2" >&2
    problems=$((problems + 1))
}

package_installed() {
    dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q 'install ok installed'
}

was_missing() {
    local name="$1"
    local item
    for item in "${missing[@]}"; do
        if [[ "$item" == "$name" ]]; then
            return 0
        fi
    done
    return 1
}

# --- packages ---------------------------------------------------------------

packages=(
    ca-certificates
    sudo
    curl
    unzip
    git
    cmake
    build-essential
    pkg-config
    libomp-dev
    ffmpeg
    apache2
    libapache2-mod-php
    php-cli
    php-mysql
    php-mbstring
    php-xml
    php-curl
)
missing=()
for package in "${packages[@]}"; do
    if ! package_installed "$package"; then
        missing+=("$package")
    fi
done
if [[ ${#missing[@]} -gt 0 ]]; then
    apt-get update --allow-releaseinfo-change
    apt-get install -y "${missing[@]}"
fi
for package in "${packages[@]}"; do
    if was_missing "$package"; then
        fixed "$package" installed
    else
        check "$package"
    fi
done

if id www-data >/dev/null 2>&1; then
    check "www-data"
    owner="$(stat -c '%U' "$repo")"
    if [[ "$owner" == "www-data" ]]; then
        check "application owner"
    else
        chown -R www-data:www-data "$repo"
        fixed "application owner" "www-data"
    fi
else
    problem "www-data" "the Apache account is missing"
fi

# --- PHP ---------------------------------------------------------------------

if php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' 2>/dev/null; then
    check "php $(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
else
    problem "php" "need 8.1 or newer"
fi

for extension in pdo_mysql fileinfo mbstring xml curl; do
    if php -m 2>/dev/null | grep -qx "$extension"; then
        check "php $extension"
    else
        problem "php $extension" "missing after the package install"
    fi
done

for binary in ffmpeg ffprobe; do
    if command -v "$binary" >/dev/null 2>&1; then
        check "$binary"
    else
        problem "$binary" "missing after the ffmpeg package"
    fi
done

# --- Apache modules ----------------------------------------------------------

apache_changed=0
if command -v a2enmod >/dev/null 2>&1 && command -v apache2ctl >/dev/null 2>&1; then
    enabled="$(apache2ctl -M 2>/dev/null || true)"
    for module in rewrite headers proxy proxy_http; do
        if grep -q "${module}_module" <<<"$enabled"; then
            check "apache $module"
        else
            a2enmod "$module" >/dev/null
            fixed "apache $module" enabled
            apache_changed=1
        fi
    done
    if grep -q 'php.*_module' <<<"$enabled"; then
        check "apache php"
    else
        problem "apache php" "libapache2-mod-php is installed but the module is not loaded"
    fi
    # The Server tab reads /var/log/apache2 as www-data. Those files are
    # root:adm and mode 640, so the scan finds nothing until www-data is in
    # adm. Rotated logs stay in that group, so this keeps working.
    if id www-data >/dev/null 2>&1 && getent group adm >/dev/null; then
        if id -nG www-data | grep -qw adm; then
            check "apache log group"
        else
            usermod -aG adm www-data
            fixed "apache log group" "www-data added to adm"
            apache_changed=1
        fi
    fi
    if [[ "$apache_changed" -eq 1 ]]; then
        apache2ctl graceful
        fixed "apache" reloaded
    fi
else
    problem "apache" "apache2ctl is not installed"
fi

# --- tusd, prebuilt. No Go compiler. ----------------------------------------

tusd_bin="$repo/var/tusd/tusd"
if [[ -x "$tusd_bin" ]] && "$tusd_bin" -version 2>/dev/null | grep -q "$tusd_version"; then
    check "tusd $tusd_version"
else
    as_www bash "$repo/bin/install-tusd.sh"
    fixed "tusd $tusd_version" installed
fi

# --- Uppy and hls.js, already in the tree when the git checkout is whole ----

if [[ -s "$repo/public/assets/uppy.min.mjs" && -s "$repo/public/assets/uppy.min.css" ]]; then
    check "uppy"
else
    as_www bash "$repo/bin/install-uppy.sh"
    fixed "uppy" installed
fi

if [[ -s "$repo/public/assets/hls.min.js" ]]; then
    check "hls.js"
else
    as_www bash "$repo/bin/install-hlsjs.sh"
    fixed "hls.js" installed
fi

# --- whisper.cpp and the base.en model --------------------------------------

whisper_src="$repo/var/whisper.cpp"
whisper_built=""
for candidate in "$whisper_src/build/bin/whisper-cli" "$whisper_src/build/bin/main"; do
    if [[ -x "$candidate" ]]; then
        whisper_built="$candidate"
        break
    fi
done

if [[ -z "$whisper_built" ]]; then
    echo "building whisper.cpp"
    if [[ ! -d "$whisper_src/.git" ]]; then
        rm -rf "$whisper_src"
        as_www git clone --depth 1 https://github.com/ggml-org/whisper.cpp.git "$whisper_src"
    fi
    as_www cmake -S "$whisper_src" -B "$whisper_src/build" -DCMAKE_BUILD_TYPE=Release
    as_www cmake --build "$whisper_src/build" -j"$(nproc)"
    for candidate in "$whisper_src/build/bin/whisper-cli" "$whisper_src/build/bin/main"; do
        if [[ -x "$candidate" ]]; then
            whisper_built="$candidate"
            break
        fi
    done
    if [[ -z "$whisper_built" ]]; then
        problem "whisper-cli" "the build finished without a binary"
    else
        fixed "whisper-cli" built
    fi
fi

if [[ -n "$whisper_built" ]]; then
    if command -v whisper-cli >/dev/null 2>&1; then
        check "whisper-cli"
    else
        ln -sfn "$whisper_built" /usr/local/bin/whisper-cli
        fixed "whisper-cli" linked
    fi
fi

model="$repo/models/ggml-base.en.bin"
if [[ -s "$model" ]] && [[ "$(stat -c%s "$model")" -ge 100000000 ]]; then
    check "whisper model"
else
    if [[ -z "$whisper_built" || ! -f "$whisper_src/models/download-ggml-model.sh" ]]; then
        problem "whisper model" "whisper.cpp is not available to download base.en"
    else
        as_www mkdir -p "$repo/models"
        as_www bash -c "cd $(printf '%q' "$whisper_src") && sh ./models/download-ggml-model.sh base.en"
        downloaded="$whisper_src/models/ggml-base.en.bin"
        if [[ ! -s "$downloaded" ]]; then
            problem "whisper model" "download did not write ggml-base.en.bin"
        else
            as_www cp "$downloaded" "$model"
            fixed "whisper model" installed
        fi
    fi
fi

# --- database, only when config.php already points at one -------------------

if [[ ! -f "$repo/config.php" ]]; then
    problem "config.php" "copy config.example.php to config.php and set the passwords"
else
    if as_www php "$repo/bin/install.php" >/dev/null; then
        check "database and storage"
    else
        problem "database" "create the database and user in the config.php comments, then re-run"
    fi
fi

# Alias /media/ has to be {storage}/media. A leftover path 403s every playlist
# and the player spins. This run does not edit the vhost.
if [[ -f "$repo/config.php" ]]; then
    media_dir="$(VIDEO_CONFIG="$repo/config.php" php -r '
        $c = require getenv("VIDEO_CONFIG");
        $s = $c["paths"]["storage"] ?? "";
        if (!is_string($s) || trim($s) === "") {
            exit(1);
        }
        echo rtrim($s, "/") . "/media";
    ' 2>/dev/null || true)"
    canon_dir() {
        local path="$1"
        while [[ "$path" == */ ]]; do
            path="${path%/}"
        done
        if [[ -d "$path" ]]; then
            readlink -f "$path"
        else
            printf '%s\n' "$path"
        fi
    }
    if [[ -z "$media_dir" ]]; then
        problem "media alias" "config.php has no paths.storage"
    else
        expected="$(canon_dir "$media_dir")"
        alias_targets=()
        shopt -s nullglob
        for file in /etc/apache2/sites-enabled/* /etc/apache2/conf-enabled/*; do
            [[ -f "$file" ]] || continue
            while IFS= read -r line || [[ -n "$line" ]]; do
                line="${line%%#*}"
                if [[ "$line" =~ ^[[:space:]]*Alias[[:space:]]+\"?/media/?\"?[[:space:]]+\"?([^\"[:space:]]+) ]]; then
                    alias_targets+=("${BASH_REMATCH[1]}")
                fi
            done < "$file"
        done
        shopt -u nullglob
        if [[ ${#alias_targets[@]} -eq 0 ]]; then
            problem "media alias" "no enabled Alias /media/ for $expected"
        else
            alias_bad=""
            for target in "${alias_targets[@]}"; do
                if [[ "$(canon_dir "$target")" != "$expected" ]]; then
                    alias_bad="$target"
                    break
                fi
            done
            if [[ -n "$alias_bad" ]]; then
                problem "media alias" "Alias /media/ is $alias_bad; storage media is $expected"
            else
                check "media alias"
            fi
        fi
    fi
fi

doctor_status=0
if [[ -f "$repo/config.php" ]]; then
    as_www php "$repo/bin/doctor.php" || doctor_status=$?
fi
if [[ "$doctor_status" -ne 0 ]]; then
    problems=$((problems + 1))
fi

# Cron encodes. A worker started by Apache is killed when Apache restarts.
# This run does not edit the crontab. It only says when the line is missing.
if id www-data >/dev/null 2>&1; then
    cron_text="$(crontab -u www-data -l 2>/dev/null || true)"
    if grep -Eq '^[[:space:]]*[^#[:space:]].*bin/worker\.php' <<<"$cron_text"; then
        check "worker cron"
    else
        problem "worker cron" "www-data's crontab does not run bin/worker.php"
        cat <<EOF

The worker has to be cron. A process Apache started is killed when Apache
restarts, and the encode dies with it.

Add this line with: sudo crontab -u www-data -e

* * * * * cd ${repo} && /usr/bin/php bin/worker.php >> ${repo}/var/cron.log 2>&1

EOF
    fi
fi

if [[ "$problems" -eq 0 ]]; then
    echo "ubuntu - check"
    exit 0
fi
echo "ubuntu - ${problems} still need attention" >&2
exit 1
