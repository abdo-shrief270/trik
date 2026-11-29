#!/usr/bin/env bash
# Renders each plan document (docs/plan/hq/*.html) to docs/plan/hq/pdf/<name>.pdf with headless Chrome.
# Needs a Chrome or chrome-headless-shell binary (CHROME=..., or Playwright's in ~/.cache/ms-playwright) and network
# access for the web fonts.
set -euo pipefail
cd "$(dirname "$0")"
CHROME="${CHROME:-$(ls -d ~/.cache/ms-playwright/chromium_headless_shell-*/chrome-headless-shell-linux64/chrome-headless-shell 2>/dev/null | tail -1)}"
[ -x "$CHROME" ] || { echo "No Chrome found: set CHROME=/path/to/chrome" >&2; exit 1; }
mkdir -p pdf
for doc in ${1:-*.html}; do
  name="${doc%.html}"
  "$CHROME" --headless --no-sandbox --disable-gpu --hide-scrollbars --no-pdf-header-footer \
    --virtual-time-budget=15000 --run-all-compositor-stages-before-draw \
    --print-to-pdf="pdf/${name}.pdf" "file://$PWD/${doc}" 2>/dev/null
  echo "pdf/${name}.pdf"
done
