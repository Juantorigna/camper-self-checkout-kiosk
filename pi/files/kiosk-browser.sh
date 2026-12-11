#!/bin/bash
# kiosk-browser — rotates the screen, checks the server, then keeps Chromium
# running full-screen forever.
#
# INSTALLED AT:  /usr/local/bin/kiosk-browser   (by pi/install-kiosk.sh)
# STARTED BY:    ~/.config/labwc/autostart, i.e. by the labwc compositor right
#                after the kiosk user is logged in automatically on tty1.
#
# Boot chain, for orientation:
#   power on → Raspberry Pi OS boots → getty logs the kiosk user in on tty1
#   → ~/.bash_profile runs `exec labwc` (the graphical "compositor")
#   → labwc runs ~/.config/labwc/autostart → this script → Chromium.

set -u   # an unset variable is an error (catches typos in kiosk.conf names)

# ── 1. Settings ──────────────────────────────────────────────────────────────
# Defaults first, then kiosk.conf overrides them ("." = source = run the file
# in this shell, so its NAME=value lines become variables here).
KIOSK_URL=http://localhost/main/html/checkout.html
KIOSK_ROTATION=90
KIOSK_OUTPUT=HDMI-A-1
KIOSK_SCALE=1.35
CONF=/etc/selfcheckout/kiosk.conf
if [ -r "$CONF" ]; then
  # shellcheck source=/dev/null
  . "$CONF"
fi

log() { logger -t kiosk-browser "$*"; }   # read with: journalctl -t kiosk-browser

# ── 2. Rotate the screen ─────────────────────────────────────────────────────
# wlr-randr is the Wayland equivalent of xrandr: it asks the compositor to change
# an output (resolution, position, rotation). If the configured connector does
# not exist (screen on the other HDMI port), use the first output listed.
# wlr-randr prints one unindented line per output, starting with its name.
if ! wlr-randr | grep -q "^${KIOSK_OUTPUT} "; then
  found=$(wlr-randr | awk '/^[^ ]/ {print $1; exit}')
  log "output ${KIOSK_OUTPUT} not found, using ${found:-none}"
  KIOSK_OUTPUT=$found
fi
if [ -n "$KIOSK_OUTPUT" ]; then
  wlr-randr --output "$KIOSK_OUTPUT" --transform "$KIOSK_ROTATION" \
    || log "rotation failed (KIOSK_ROTATION=${KIOSK_ROTATION})"
fi

# ── 3. Which page to open: the kiosk, or the local waiting page ──────────────
# At boot the network (Wi-Fi) or the server may not be up yet. Opening the kiosk
# URL anyway would leave Chromium on its own English "This site can't be
# reached" page, which retries less and less often (up to 30 min apart).
#
# So: give the server a short grace period (WAIT_S seconds, silent: no card at
# a normal boot). If it answers, open the kiosk. If not, open the local page
# waiting.html: it shows the "contact reception" card in five languages, keeps
# asking the server every 3 s, and switches to the kiosk by itself.
#
# server_up: one check. --connect-timeout 2 / --max-time 3 bound how long it can
# take: a PC firewall usually DROPS packets to a closed port instead of refusing
# them, so without a limit curl would wait much longer.
WAITING_PAGE=/usr/local/share/selfcheckout/waiting.html
WAIT_S=20
# The check is not just "the page answers": it also fetches the stylesheets, scripts and images that
# the first screen links to (hrefs and srcs starting with "../"). Why: the plug-pull test of
# 2026-12-01 showed a first screen WITHOUT its stylesheet: the HTML got through and the CSS request
# timed out on a weak Wi-Fi link, and Chromium does not retry a failed stylesheet. Fetching those
# files here (a) shows the network really works, with the same retries as the proxy, and (b) puts
# them in the proxy's local copy, so Chromium then gets them at once. A file that simply does not
# exist (HTTP 404) does not block: curl only fails when the connection fails.
server_up() {
  local page base assets asset
  page=$(curl -s --connect-timeout 2 --max-time 3 "$KIOSK_URL") || return 1
  [ -n "$page" ] || return 1
  base=${KIOSK_URL%/html/*}               # http://localhost/main/html/checkout.html -> http://localhost/main
  assets=$(printf '%s' "$page" | grep -oE '(href|src)="\.\./[^"]+"' | sed -E 's/^(href|src)="\.\.\///; s/"$//')
  for asset in $assets; do
    curl -s -o /dev/null --connect-timeout 2 --max-time 3 "$base/$asset" || return 1
  done
  return 0
}

# choose_start_url: sets START_URL. $SECONDS is a bash built-in: seconds since
# this script started, so the deadline is measured, not estimated from sleeps.
choose_start_url() {
  local deadline=$((SECONDS + WAIT_S)) begin=$SECONDS
  until server_up; do
    if [ "$SECONDS" -ge "$deadline" ]; then
      if [ -r "$WAITING_PAGE" ]; then
        # The kiosk URL goes into ?next=. URLs in kiosk.conf contain no spaces
        # or "&", so it needs no extra encoding.
        START_URL="file://${WAITING_PAGE}?next=${KIOSK_URL}"
        log "server not reachable after $((SECONDS - begin)) s, showing the waiting page"
      else
        START_URL=$KIOSK_URL
        log "server not reachable and ${WAITING_PAGE} missing, opening the kiosk URL anyway"
      fi
      return
    fi
    sleep 2
  done
  START_URL=$KIOSK_URL
  log "server reachable after $((SECONDS - begin)) s"
}

# ── 4. Find the browser binary ───────────────────────────────────────────────
# Debian 13 / current Raspberry Pi OS call it "chromium"; older images
# "chromium-browser".
BROWSER=$(command -v chromium || command -v chromium-browser)
if [ -z "$BROWSER" ]; then
  log "chromium not installed"
  exit 1
fi

# ── 5. Run Chromium, restart it whenever it exits ────────────────────────────
# Profile in /tmp (RAM on Debian 13): fewer writes to the SD card, and wiping it
# before every start means no cookies, cache or history survive a restart.
PROFILE=/tmp/kiosk-chromium

# Flag            Why
# --kiosk         full screen, no address bar, no tabs, no way to exit by touch
# --incognito     nothing is stored for the next guest
# --force-device-scale-factor   zoom so the page is 800 CSS px wide (see kiosk.conf)
# --disable-pinch               two-finger zoom off
# --overscroll-history-navigation=0   old switch, ignored by current Chromium; kept as a fallback
# --noerrdialogs --disable-infobars --disable-session-crashed-bubble
#                 no pop-ups or "Chromium didn't shut down correctly" bars
# --no-first-run  skip the welcome page
# --password-store=basic        never ask to unlock a keyring
# --disable-features=...   ONE comma-separated list (a second --disable-features flag would
#                 replace the first, not add to it):
#                   Translate                              no "Translate this page?" bar on it/fr/de/es
#                   OverscrollHistoryNavigation            no swipe-from-the-edge "Back" gesture
#                   TouchpadOverscrollHistoryNavigation    same, for pointer devices
# --check-for-update-interval   a kiosk must not nag about updates (apt updates it)
# --ozone-platform=wayland      draw directly on labwc (no X11 layer)
# Each round re-checks the server, so a Chromium restart while the server is
# down also lands on the waiting page, never on Chromium's error page.
while true; do
  rm -rf "$PROFILE"
  choose_start_url
  log "starting $BROWSER $START_URL"
  "$BROWSER" \
    --user-data-dir="$PROFILE" \
    --kiosk \
    --incognito \
    --force-device-scale-factor="$KIOSK_SCALE" \
    --disable-pinch \
    --overscroll-history-navigation=0 \
    --noerrdialogs \
    --disable-infobars \
    --disable-session-crashed-bubble \
    --no-first-run \
    --password-store=basic \
    --disable-features=Translate,OverscrollHistoryNavigation,TouchpadOverscrollHistoryNavigation \
    --check-for-update-interval=31536000 \
    --ozone-platform=wayland \
    "$START_URL"
  log "chromium exited with code $?, restarting in 2 s"
  sleep 2
done
