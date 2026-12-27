#!/usr/bin/env bash
# Regenerate the Stellar Buildathon pitch deck PDF from the live HTML deck.
# Source of truth: /var/www/sendra/public/pitch/index.html
set -euo pipefail

OUT="${1:-/var/www/sendra/public/pitch/Sendra-Stellar-Buildathon-2026.pdf}"
URL="${PITCH_URL:-https://usesendra.com/pitch/}"

# Snap Chromium cannot write arbitrary paths (e.g. /tmp, /var/www). Export into $HOME first.
STAGE="${HOME}/Sendra-Stellar-Buildathon-2026.staging.pdf"

CHROME=""
# Prefer /snap/bin/chromium over the chromium-browser wrapper (arg forwarding is flaky as root).
for candidate in /snap/bin/chromium chromium google-chrome google-chrome-stable chromium-browser; do
  if [[ -x "$candidate" ]] || command -v "$candidate" >/dev/null 2>&1; then
    CHROME="$(command -v "$candidate" 2>/dev/null || echo "$candidate")"
    break
  fi
done

if [[ -z "$CHROME" ]]; then
  echo "error: chromium/chrome not found" >&2
  exit 1
fi

mkdir -p "$(dirname "$OUT")"
rm -f "$STAGE"

echo "Exporting $URL -> $OUT"
echo "Using: $CHROME"

# Load over HTTPS so logos/fonts resolve. Print CSS makes each .slide one 16:9 page.
# --no-sandbox must precede --headless when running as root on snap Chromium.
"$CHROME" \
  --no-sandbox \
  --headless=new \
  --disable-gpu \
  --disable-dev-shm-usage \
  --no-pdf-header-footer \
  --hide-scrollbars \
  --virtual-time-budget=15000 \
  --run-all-compositor-stages-before-draw \
  --print-to-pdf="$STAGE" \
  "$URL" \
  >/tmp/sendra-pitch-export.log 2>&1 || {
    echo "error: chromium export failed; see /tmp/sendra-pitch-export.log" >&2
    cat /tmp/sendra-pitch-export.log >&2 || true
    rm -f "$STAGE"
    exit 1
  }

if [[ ! -s "$STAGE" ]]; then
  echo "error: PDF was not created or is empty" >&2
  cat /tmp/sendra-pitch-export.log >&2 || true
  rm -f "$STAGE"
  exit 1
fi

mv -f "$STAGE" "$OUT"
chmod 644 "$OUT"
pages="$(pdfinfo "$OUT" 2>/dev/null | awk -F: '/^Pages/{gsub(/ /,"",$2); print $2}')" || pages=""
size="$(wc -c < "$OUT" | tr -d ' ')"
echo "Wrote $OUT (${size} bytes${pages:+, ${pages} pages})"
