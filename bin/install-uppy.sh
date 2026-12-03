#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
# MIT Uppy, pinned. The dashboard loads this from the application server and
# does not contact a CDN. https://github.com/transloadit/uppy
version='4.18.1'
base="https://releases.transloadit.com/uppy/v${version}"
curl --fail --location --show-error --retry 2 "${base}/uppy.min.mjs" -o "$root/public/assets/uppy.min.mjs"
curl --fail --location --show-error --retry 2 "${base}/uppy.min.css" -o "$root/public/assets/uppy.min.css"
echo "Installed Uppy ${version} locally. License: https://github.com/transloadit/uppy/blob/main/LICENSE"
