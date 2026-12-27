#!/usr/bin/env bash
# Export the landing design mockup PDF (not the live homepage).
set -euo pipefail

OUT="${1:-/var/www/sendra/public/design/Sendra-Landing-Design.pdf}"
URL="${LANDING_MOCKUP_URL:-https://usesendra.com/design/landing-mockup.html}"
STAGE="${HOME}/Sendra-Landing-Design.staging.pdf"

CHROME=""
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
  >/tmp/sendra-landing-design-export.log 2>&1 || {
    echo "error: chromium export failed; see /tmp/sendra-landing-design-export.log" >&2
    cat /tmp/sendra-landing-design-export.log >&2 || true
    rm -f "$STAGE"
    exit 1
  }

if [[ ! -s "$STAGE" ]]; then
  echo "error: PDF empty" >&2
  exit 1
fi

mv -f "$STAGE" "$OUT"
chmod 644 "$OUT"
pages="$(pdfinfo "$OUT" 2>/dev/null | awk -F: '/^Pages/{gsub(/ /,"",$2); print $2}')" || pages=""
size="$(wc -c < "$OUT" | tr -d ' ')"
echo "Wrote $OUT (${size} bytes${pages:+, ${pages} pages})"
