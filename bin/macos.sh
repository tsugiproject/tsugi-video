#!/usr/bin/env bash
# Idempotent macOS setup. Each line is "<name> - check" when that piece is
# already usable, or "<name> - installed" (or built, linked, started) when
# this run had to fix it. MAMP stays the web server. The run finishes with
# php bin/doctor.php, and a warning there fails the run before tusd starts.
# When the checks pass, one tusd listens on the address in config.php.
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
cd "$repo"

if [[ "$(uname -s)" != "Darwin" ]]; then
    echo "bin/macos.sh is for macOS. This machine is $(uname -s)." >&2
    exit 1
fi

tusd_version='2.10.1'
problems=0
php_bin=""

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

tusd_port_open() {
    "$php_bin" -r 'exit(@fsockopen($argv[1], (int) $argv[2], $errno, $errstr, 0.3) ? 0 : 1);' "$1" "$2"
}

# Doctor has already passed. Start tusd unless that port is taken.
start_tusd() {
    local err listen status message host port dir log pid try
    err="$(mktemp)"
    listen="$("$php_bin" -r 'require "src/bootstrap.php";
if (!tus_enabled()) { fwrite(STDERR, "disabled\n"); exit(2); }
try { $listen = tus_listen(); }
catch (Throwable $error) { fwrite(STDERR, $error->getMessage(), "\n"); exit(1); }
echo $listen["host"], " ", $listen["port"], "\n";' 2>"$err")" && status=0 || status=$?
    if [[ "$status" -ne 0 ]]; then
        if [[ "$status" -eq 2 ]]; then
            message="set tus.enabled in config.php"
        else
            message="$(head -n 1 "$err")"
            [[ -n "$message" ]] || message="could not read tus.listen"
        fi
        rm -f "$err"
        problem "tusd" "$message"
        return
    fi
    rm -f "$err"
    read -r host port <<<"$listen"
    host="${host#\[}"
    host="${host%\]}"
    if tusd_port_open "$host" "$port"; then
        check "tusd"
        return
    fi
    dir="$repo/var"
    if [[ ! -d "$dir" ]] && ! mkdir -p "$dir"; then
        problem "tusd" "could not create var/ for the log"
        return
    fi
    log="$dir/tusd.log"
    pid="$(nohup "$php_bin" "$repo/bin/tusd.php" >>"$log" 2>&1 & echo $!)"
    if [[ -z "$pid" || "$pid" -lt 1 ]]; then
        problem "tusd" "did not start. See var/tusd.log"
        return
    fi
    printf '%s\n' "$pid" >"$dir/tusd.pid"
    for try in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
        sleep 0.25
        if tusd_port_open "$host" "$port"; then
            fixed "tusd" started
            return
        fi
    done
    problem "tusd" "did not open ${host}:${port}. See var/tusd.log"
}

if ! command -v brew >/dev/null 2>&1; then
    problem "homebrew" "install it from https://brew.sh and re-run"
    echo "macos - ${problems} still need attention" >&2
    exit 1
fi
check "homebrew"

# Install a missing formula only. brew install otherwise updates Homebrew,
# upgrades an outdated formula and its dependents, and then cleans the cellar.
export HOMEBREW_NO_AUTO_UPDATE=1
export HOMEBREW_NO_ENV_HINTS=1
export HOMEBREW_NO_INSTALL_UPGRADE=1
export HOMEBREW_NO_INSTALL_CLEANUP=1
export HOMEBREW_NO_INSTALLED_DEPENDENTS_CHECK=1
export HOMEBREW_NO_AUTOREMOVE=1

php_is_ready() {
    local bin="$1" modules
    [[ -x "$bin" ]] || return 1
    "$bin" -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' >/dev/null 2>&1 || return 1
    # grep -q closes the pipe early. PHP exits 255 on that SIGPIPE, and
    # pipefail then reports a present pdo_mysql as missing.
    modules="$("$bin" -m 2>/dev/null || true)"
    grep -qx 'pdo_mysql' <<<"$modules"
}

mamp_php=""
if [[ -d /Applications/MAMP/bin/php ]]; then
    while IFS= read -r candidate; do
        mamp_php="$candidate"
    done < <(find /Applications/MAMP/bin/php -path '*/bin/php' -type f 2>/dev/null | sort)
fi

if command -v php >/dev/null 2>&1 && php_is_ready "$(command -v php)"; then
    php_bin="$(command -v php)"
    check "php $($php_bin -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
elif [[ -n "$mamp_php" ]] && php_is_ready "$mamp_php"; then
    php_bin="$mamp_php"
    check "php $($php_bin -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;') (MAMP)"
elif brew list --formula php >/dev/null 2>&1; then
    problem "php" "Homebrew PHP is installed but pdo_mysql is missing"
else
    brew install php
    php_bin="$(brew --prefix)/bin/php"
    if php_is_ready "$php_bin"; then
        fixed "php" installed
    else
        problem "php" "Homebrew PHP is installed but pdo_mysql is missing"
    fi
fi

formulas=()
command -v git >/dev/null 2>&1 || formulas+=(git)
command -v cmake >/dev/null 2>&1 || formulas+=(cmake)
command -v ffmpeg >/dev/null 2>&1 || formulas+=(ffmpeg)
command -v pkg-config >/dev/null 2>&1 || formulas+=(pkg-config)
if ! brew list --formula libomp >/dev/null 2>&1; then
    formulas+=(libomp)
fi
if [[ ${#formulas[@]} -gt 0 ]]; then
    brew install "${formulas[@]}"
fi
formula_was_needed() {
    local name="$1"
    local item
    if [[ ${#formulas[@]} -eq 0 ]]; then
        return 1
    fi
    for item in "${formulas[@]}"; do
        if [[ "$item" == "$name" ]]; then
            return 0
        fi
    done
    return 1
}
for formula in git cmake ffmpeg pkg-config libomp; do
    case "$formula" in
        ffmpeg)
            if command -v ffmpeg >/dev/null 2>&1 && command -v ffprobe >/dev/null 2>&1; then
                if formula_was_needed ffmpeg; then
                    fixed "ffmpeg" installed
                else
                    check "ffmpeg"
                fi
            else
                problem "ffmpeg" "missing after the Homebrew install"
            fi
            ;;
        libomp)
            if brew list --formula libomp >/dev/null 2>&1; then
                if formula_was_needed libomp; then
                    fixed "libomp" installed
                else
                    check "libomp"
                fi
            else
                problem "libomp" "missing after the Homebrew install"
            fi
            ;;
        *)
            if command -v "$formula" >/dev/null 2>&1; then
                if formula_was_needed "$formula"; then
                    fixed "$formula" installed
                else
                    check "$formula"
                fi
            else
                problem "$formula" "missing after the Homebrew install"
            fi
            ;;
    esac
done

if [[ -d /Applications/MAMP ]]; then
    check "MAMP"
else
    problem "MAMP" "the dashboard proxy is MAMP Apache, and this script does not install it"
fi

tusd_bin="$repo/var/tusd/tusd"
if [[ -x "$tusd_bin" ]] && "$tusd_bin" -version 2>/dev/null | grep -q "$tusd_version"; then
    check "tusd $tusd_version"
else
    bash "$repo/bin/install-tusd.sh"
    fixed "tusd $tusd_version" installed
fi

if [[ -s "$repo/public/assets/uppy.min.mjs" && -s "$repo/public/assets/uppy.min.css" ]]; then
    check "uppy"
else
    bash "$repo/bin/install-uppy.sh"
    fixed "uppy" installed
fi

if [[ -s "$repo/public/assets/hls.min.js" ]]; then
    check "hls.js"
else
    bash "$repo/bin/install-hlsjs.sh"
    fixed "hls.js" installed
fi

whisper_src="$repo/var/whisper.cpp"
whisper_built=""
for candidate in "$whisper_src/build/bin/whisper-cli" "$whisper_src/build/bin/main"; do
    if [[ -x "$candidate" ]]; then
        whisper_built="$candidate"
        break
    fi
done

if ! command -v whisper-cli >/dev/null 2>&1 && [[ -z "$whisper_built" ]]; then
    echo "building whisper.cpp"
    if [[ ! -d "$whisper_src/.git" ]]; then
        rm -rf "$whisper_src"
        git clone --depth 1 https://github.com/ggml-org/whisper.cpp.git "$whisper_src"
    fi
    cmake -S "$whisper_src" -B "$whisper_src/build" -DCMAKE_BUILD_TYPE=Release
    cmake --build "$whisper_src/build" -j"$(sysctl -n hw.ncpu)"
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

if command -v whisper-cli >/dev/null 2>&1; then
    check "whisper-cli"
elif [[ -n "$whisper_built" ]]; then
    link_dir="$(brew --prefix)/bin"
    ln -sfn "$whisper_built" "$link_dir/whisper-cli"
    fixed "whisper-cli" linked
fi

model="$repo/models/ggml-base.en.bin"
configured=""
if [[ -n "$php_bin" && -f "$repo/config.php" ]]; then
    configured="$("$php_bin" -r 'require "src/bootstrap.php"; echo pathof("whisper_model");' 2>/dev/null || true)"
fi
model_ready() {
    [[ -n "$1" && -s "$1" ]] && [[ "$(stat -f%z "$1")" -ge 100000000 ]]
}
if model_ready "$configured" || model_ready "$model"; then
    check "whisper model"
elif [[ ! -f "$whisper_src/models/download-ggml-model.sh" && -z "$whisper_built" ]]; then
    if [[ ! -d "$whisper_src/.git" ]]; then
        git clone --depth 1 https://github.com/ggml-org/whisper.cpp.git "$whisper_src"
    fi
fi
if ! model_ready "$configured" && ! model_ready "$model"; then
    if [[ ! -f "$whisper_src/models/download-ggml-model.sh" ]]; then
        problem "whisper model" "whisper.cpp is not available to download base.en"
    else
        mkdir -p "$repo/models"
        (cd "$whisper_src" && sh ./models/download-ggml-model.sh base.en)
        downloaded="$whisper_src/models/ggml-base.en.bin"
        if ! model_ready "$downloaded"; then
            problem "whisper model" "download did not write ggml-base.en.bin"
        else
            cp "$downloaded" "$model"
            if [[ -n "$configured" && "$configured" != "$model" ]]; then
                mkdir -p "$(dirname "$configured")"
                cp "$downloaded" "$configured"
            fi
            fixed "whisper model" installed
        fi
    fi
fi

if [[ -z "$php_bin" ]]; then
    problem "database" "PHP with pdo_mysql is required"
elif [[ ! -f "$repo/config.php" ]]; then
    problem "config.php" "copy config.example.php to config.php and set MySQL"
else
    if "$php_bin" "$repo/bin/install.php" >/dev/null; then
        check "database and storage"
    else
        problem "database" "MySQL is not accepting the config.php connection"
    fi
fi

doctor_status=0
if [[ -n "$php_bin" && -f "$repo/config.php" ]]; then
    "$php_bin" "$repo/bin/doctor.php" || doctor_status=$?
fi
if [[ "$doctor_status" -ne 0 ]]; then
    problems=$((problems + 1))
fi

if [[ "$problems" -eq 0 ]]; then
    start_tusd
fi

if [[ "$problems" -eq 0 ]]; then
    echo "macos - check"
    exit 0
fi
echo "macos - ${problems} still need attention" >&2
exit 1
