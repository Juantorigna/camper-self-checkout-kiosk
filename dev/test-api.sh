#!/usr/bin/env bash
# Smoke test for lookup.php. Server must be running on $BASE (default localhost:8000).
BASE=${BASE:-http://localhost:8000}
post() { curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" \
  -H 'Content-Type: application/json' -d "$1"; }
echo "match:";        post '{"plate":"ab 123-cd","key_number":"17"}'
echo "wrong key:";    post '{"plate":"AB123CD","key_number":"18"}'
echo "inactive:";     post '{"plate":"ZZ999ZZ","key_number":"99"}'
echo "bad input:";    post '{"plate":"!!!","key_number":"x"}'
echo "sql-ish:";      post '{"plate":"AB123CD'"'"' OR 1=1--","key_number":"17"}'
echo "GET:";          curl -s -w '  [HTTP %{http_code}]\n' "$BASE/app/api/lookup.php"

# ── Kiosk authentication (app/lib/auth.php) ─────────────────────
# Only meaningful when the server runs WITH auth on (no KIOSK_AUTH_MODE=off in db.env).
# Run:  KIOSK_KEY=<the secret> bash dev/test-api.sh   to also test the right key.
echo "auth: no X-Kiosk-Key (expect 401 when auth is on, anything else = auth is OFF):"
curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -d '{"plate":"AB123CD","key_number":"17"}'
echo "auth: wrong X-Kiosk-Key (expect 401 when auth is on):"
curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -H 'X-Kiosk-Key: wrong' -d '{"plate":"AB123CD","key_number":"17"}'
if [ -n "${KIOSK_KEY:-}" ]; then
  echo "auth: right X-Kiosk-Key (expect 200):"
  curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -H "X-Kiosk-Key: $KIOSK_KEY" -d '{"plate":"AB123CD","key_number":"17"}'
fi

# ── Request shape (app/lib/http.php) ────────────────────────────
echo "not JSON, text/plain (expect 415):"
curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: text/plain' -d '{"plate":"AB123CD","key_number":"17"}'
echo "no Content-Type (expect 415):"
curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -d '{"plate":"AB123CD","key_number":"17"}'
echo "body over 1 KB (expect 413):"
curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -d "{\"plate\":\"$(head -c 1200 /dev/zero | tr '\0' 'A')\"}"
echo "foreign Origin (expect 403 only when ALLOWED_ORIGINS is set in db.env):"
curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -H 'Origin: https://evil.example.com' -d '{"plate":"AB123CD","key_number":"17"}'

# ── Checkout token (app/lib/checkoutToken.php) ──────────────────
# Needs the checkout_token table (dev/checkout-token.sql) and the dev guests
# AB123CD / 17 with Amount = 9999 (nothing due) and M AB 1234 / 42 (balance due).
echo "token, nothing due (expect \"checkout_token\":\"<64 hex>\"):"
curl -s -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -d '{"plate":"AB123CD","key_number":"17"}' | grep -o '"checkout_token":[^,}]*'
echo "token, balance due (expect \"checkout_token\":null):"
curl -s -X POST "$BASE/app/api/lookup.php" -H 'Content-Type: application/json' -d '{"plate":"M AB 1234","key_number":"42"}' | grep -o '"checkout_token":[^,}]*'

# ── checkout.php: only cases that never change data ──────────────
# checkout.php takes ONLY {"checkout_token": "<64 hex>"} (item 4). A successful
# checkout moves the guest out of `registrati`; see dev/README.md for that test.
postc() { curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/checkout.php" \
  -H 'Content-Type: application/json' -d "$1"; }
A64=$(printf 'a%.0s' $(seq 1 64))
echo "checkout, empty body (expect 400):";              postc '{}'
echo "checkout, old plate + key body (expect 400):";    postc '{"plate":"AB123CD","key_number":"17"}'
echo "checkout, malformed token (expect 400):";         postc '{"checkout_token":"abc"}'
echo "checkout, unknown token (expect 403):";           postc "{\"checkout_token\":\"$A64\"}"
echo "checkout GET (expect 405):";                      curl -s -w '  [HTTP %{http_code}]\n' "$BASE/app/api/checkout.php"

# ── Security headers and hidden paths (web.config files; item 10) ─────────
# Needs the dev server started WITH the router: php -S 0.0.0.0:8000 -t . dev/router.php
# (the plain server ignores web.config). On the real host use the same checks with curl -I.
echo "page headers (expect 6 lines: nosniff, DENY, no-referrer, Permissions-Policy, HSTS, CSP):"
curl -sI "$BASE/main/html/checkout.html" | grep -i -E '^(x-content-type-options|x-frame-options|referrer-policy|permissions-policy|strict-transport-security|content-security-policy):' | cut -c1-70
echo "hidden paths (expect 404 each):"
for p in /.git/config /dev/schema.sql /pi/README.md /README.md /app/lib/auth.php /app/config/legacy-registrations.php /app/cacert.pem; do
  printf '  %-40s %s\n' "$p" "$(curl -s -o /dev/null -w '%{http_code}' "$BASE$p")"
done

# ── health.php: used by the kiosk's connection monitor ──────────
echo "health (expect 200 {\"ok\":true}):";  curl -s -w '  [HTTP %{http_code}]\n' -X POST "$BASE/app/api/health.php" -H 'Content-Type: application/json' -d '{}'
echo "health GET (expect 405):";             curl -s -w '  [HTTP %{http_code}]\n' "$BASE/app/api/health.php"
