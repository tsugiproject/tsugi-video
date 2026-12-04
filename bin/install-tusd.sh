#!/usr/bin/env bash
# Download a prebuilt tusd. No Go compiler and no Docker.
# https://github.com/tus/tusd/releases
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
version='2.10.1'
os="$(uname -s)"
machine="$(uname -m)"
case "${os}-${machine}" in
  Darwin-arm64) asset="tusd_darwin_arm64.zip" ;;
  Darwin-x86_64) asset="tusd_darwin_amd64.zip" ;;
  Linux-x86_64) asset="tusd_linux_amd64.tar.gz" ;;
  Linux-aarch64|Linux-arm64) asset="tusd_linux_arm64.tar.gz" ;;
  *)
    echo "No prebuilt tusd for ${os} ${machine}. See https://github.com/tus/tusd/releases/tag/v${version}" >&2
    exit 1
    ;;
esac
dest="$root/var/tusd"
mkdir -p "$dest"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
url="https://github.com/tus/tusd/releases/download/v${version}/${asset}"
curl --fail --location --show-error --retry 2 "$url" -o "$tmp/$asset"
curl --fail --location --show-error --retry 2 "${url}.sha256" -o "$tmp/${asset}.sha256"
hash="$(awk '{print $1}' "$tmp/${asset}.sha256")"
if command -v sha256sum >/dev/null 2>&1; then
  echo "${hash}  $tmp/$asset" | sha256sum -c -
else
  echo "${hash}  $tmp/$asset" | shasum -a 256 -c -
fi
if [[ "$asset" == *.zip ]]; then
  unzip -q "$tmp/$asset" -d "$tmp/out"
else
  mkdir -p "$tmp/out"
  tar -xzf "$tmp/$asset" -C "$tmp/out"
fi
found="$(find "$tmp/out" -type f -name tusd -print -quit)"
if [[ -z "$found" ]]; then
  echo "The archive did not contain a tusd binary" >&2
  exit 1
fi
install -m 0755 "$found" "$dest/tusd"
echo "Installed tusd ${version} at $dest/tusd"
"$dest/tusd" -version
