#!/bin/bash
# install-kiosk.sh — turns a fresh Raspberry Pi OS Lite into the self-checkout kiosk.
#
# RUN ON THE PI, from the repository folder, as the user that will run the kiosk:
#     cd ~/selfCheckout
#     sudo ./pi/install-kiosk.sh
# "sudo" because it installs packages and writes to /etc; the script reads
# $SUDO_USER to know which normal user gets the kiosk session.
#
# Safe to run again (it is "idempotent"): every step overwrites its own files
# with the same content, except /etc/selfcheckout/kiosk.conf, which is created
# only if missing so your edits survive.
#
# What it does, step by step:
#   1. checks it runs as root via sudo, on a Debian-based system
#   2. installs labwc, wlr-randr, Chromium, curl, libinput-tools
#   3. creates /etc/selfcheckout/kiosk.conf (settings) if missing
#   4. installs /usr/local/bin/kiosk-browser (the launcher) and its local
#      waiting page /usr/local/share/selfcheckout/waiting.html
#   5. writes the labwc config (autostart, touch mapping, hidden cursor)
#   6. starts labwc automatically on tty1 after auto-login
#   7. installs the Chromium policy (only the kiosk server may be opened)
#   8. sets the time zone to Europe/Rome and console auto-login

set -euo pipefail
# -e  stop at the first failing command
# -u  unset variable = error
# -o pipefail  a pipeline fails if any command in it fails

HERE=$(cd "$(dirname "$0")" && pwd)     # absolute path of the pi/ folder
FILES="$HERE/files"
step() { printf '\n== %s\n' "$*"; }

# ── 1. Pre-flight checks ─────────────────────────────────────────────────────
step "1/8 checks"
if [ "$(id -u)" -ne 0 ] || [ -z "${SUDO_USER:-}" ] || [ "$SUDO_USER" = root ]; then
  echo "Run as your normal user with sudo:  sudo ./pi/install-kiosk.sh" >&2
  exit 1
fi
command -v apt-get >/dev/null || { echo "Needs Raspberry Pi OS / Debian (apt-get)." >&2; exit 1; }
KUSER=$SUDO_USER
KHOME=$(getent passwd "$KUSER" | cut -d: -f6)
echo "kiosk user: $KUSER  home: $KHOME"

# ── 2. Packages ──────────────────────────────────────────────────────────────
# labwc           small Wayland compositor (draws windows on the screen; the
#                 one Raspberry Pi OS itself uses)
# wlr-randr       rotate the output from a script
# chromium        the browser that shows main/html/*.html
# curl            kiosk-browser waits for the server with it
# libinput-tools  "libinput list-devices", used below to find the touch panel
# xcursor-transparent-theme  invisible mouse pointer (touch-only kiosk)
step "2/8 packages (takes several minutes the first time)"
apt-get update
apt-get install -y labwc wlr-randr curl libinput-tools fonts-dejavu-core
# The Chromium package name changed between OS releases; try the current one first.
apt-get install -y chromium || apt-get install -y chromium-browser
# Cosmetic only, so a missing package must not stop the install.
apt-get install -y xcursor-transparent-theme || echo "warning: transparent cursor theme not available"

# ── 3. Settings file ─────────────────────────────────────────────────────────
step "3/8 /etc/selfcheckout/kiosk.conf"
install -d -m 755 /etc/selfcheckout
if [ ! -f /etc/selfcheckout/kiosk.conf ]; then
  install -m 644 "$HERE/kiosk.conf.example" /etc/selfcheckout/kiosk.conf
  echo "created from kiosk.conf.example"
else
  echo "exists, left unchanged"
fi
# Read the settings here too: steps 5 and 7 need the output name and the URL.
KIOSK_URL=http://localhost/main/html/checkout.html
KIOSK_OUTPUT=HDMI-A-1
# shellcheck source=/dev/null
. /etc/selfcheckout/kiosk.conf

# ── 4. Launcher ──────────────────────────────────────────────────────────────
# install -m 755 = copy and make executable (rwx for root, r-x for others).
step "4/8 /usr/local/bin/kiosk-browser + waiting page"
install -m 755 "$FILES/kiosk-browser.sh" /usr/local/bin/kiosk-browser
# The page the launcher opens while the server is unreachable. 644 = readable by
# everyone (Chromium runs as the kiosk user), writable only by root.
# /usr/local/share = data files of locally installed programs (not apt's).
install -d -m 755 /usr/local/share/selfcheckout
install -m 644 "$FILES/waiting.html" /usr/local/share/selfcheckout/waiting.html

# ── 5. labwc configuration (in the kiosk user's home) ────────────────────────
step "5/8 ~/.config/labwc"
LABWC="$KHOME/.config/labwc"
install -d -o "$KUSER" -g "$KUSER" "$KHOME/.config" "$LABWC"
install -m 644 -o "$KUSER" -g "$KUSER" "$FILES/labwc-autostart" "$LABWC/autostart"

# Find the touch panel's name. `libinput list-devices` prints one block per input
# device: a "Device:" line with the name, later a "Capabilities:" line. We keep
# the name of the first device whose capabilities include "touch".
TOUCH_NAME=$(libinput list-devices 2>/dev/null | awk '
  /^Device:/       { sub(/^Device:[ \t]+/, ""); name = $0 }
  /^Capabilities:/ && /touch/ { print name; exit }')
if [ -n "$TOUCH_NAME" ]; then
  echo "touch panel found: $TOUCH_NAME"
  # Escape the characters that are special inside an XML attribute.
  ESC=$(printf '%s' "$TOUCH_NAME" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g' -e 's/"/\&quot;/g')
  TOUCH_ATTR="deviceName=\"$ESC\" "
else
  echo "warning: no touch panel detected (is its USB cable plugged into the Pi?)."
  echo "         The touch rule will apply to any touch device; re-run this script once it is connected."
  TOUCH_ATTR=""
fi
# Fill the two placeholders with bash's ${var//pattern/replacement}. The
# replacement is in double quotes so that "&" (present in &amp;) stays literal.
RC=$(cat "$FILES/labwc-rc.xml")
RC=${RC//@TOUCH_ATTR@/"$TOUCH_ATTR"}
RC=${RC//@OUTPUT@/"$KIOSK_OUTPUT"}
printf '%s\n' "$RC" > "$LABWC/rc.xml"
chown "$KUSER:$KUSER" "$LABWC/rc.xml"

# labwc reads ~/.config/labwc/environment and exports each line to every program
# it starts. XCURSOR_THEME picks the invisible cursor; the theme's folder name
# varies between packagings, so look it up.
CURSOR_DIR=$(find /usr/share/icons -maxdepth 1 -iname '*transparent*' -type d | head -n 1)
{
  echo "# Written by pi/install-kiosk.sh"
  [ -n "$CURSOR_DIR" ] && echo "XCURSOR_THEME=$(basename "$CURSOR_DIR")"
  echo "XKB_DEFAULT_LAYOUT=it"
} > "$LABWC/environment"
chown "$KUSER:$KUSER" "$LABWC/environment"

# ── 6. Start labwc on tty1 after auto-login ──────────────────────────────────
# A login shell runs ~/.bash_profile if it exists, otherwise ~/.profile (which
# Raspberry Pi OS creates). We append to whichever one bash will actually read.
# The test starts labwc only on the physical console tty1 (auto-login), never
# over SSH, and never twice.
# "exec" replaces the shell with labwc: if labwc ever crashes, the login ends,
# getty logs the user in again and labwc restarts (self-healing).
step "6/8 login profile"
if [ -f "$KHOME/.bash_profile" ]; then PROFILE_FILE="$KHOME/.bash_profile"; else PROFILE_FILE="$KHOME/.profile"; fi
MARK="# selfcheckout-kiosk"
touch "$PROFILE_FILE"
if ! grep -q "$MARK" "$PROFILE_FILE"; then
  cat >> "$PROFILE_FILE" <<EOF

$MARK: start the kiosk on the physical screen only
if [ -z "\${WAYLAND_DISPLAY:-}" ] && [ "\$(tty)" = "/dev/tty1" ]; then
  exec labwc
fi
EOF
fi
chown "$KUSER:$KUSER" "$PROFILE_FILE"
echo "updated $PROFILE_FILE"

# ── 7. Chromium policy ───────────────────────────────────────────────────────
# Chromium reads JSON "managed policies" from /etc; the user cannot change them.
#   URLBlocklist ["*"] + URLAllowlist [origin]  only the kiosk server can be opened
#     (plus the one local file waiting.html, see step 4; the fonts are served by
#     the kiosk server itself since safetyInstructions item 11)
#   DeveloperToolsAvailability 2    DevTools disabled
#   Password manager, autofill, translate, spellcheck, sign-in, printing,
#   downloads: all off.
# The "origin" is scheme + host + port of KIOSK_URL, e.g. http://localhost
step "7/8 Chromium policy"
ORIGIN=$(printf '%s' "$KIOSK_URL" | sed -E 's#^(https?://[^/]+).*#\1#')
echo "allowed origin: $ORIGIN"
for dir in /etc/chromium/policies/managed /etc/chromium-browser/policies/managed; do
  install -d -m 755 "$dir"
  sed "s|@ORIGIN@|$ORIGIN|" "$FILES/chromium-policy.json" > "$dir/selfcheckout.json"
  chmod 644 "$dir/selfcheckout.json"
done

# ── 8. System settings ───────────────────────────────────────────────────────
# Time zone: the bill is computed by the server, but the arrival time shown on
# screen is formatted by the browser in local time (safetyInstructions item 14).
# raspi-config "nonint" = non-interactive mode; B2 = console auto-login.
step "8/8 time zone + auto-login"
timedatectl set-timezone Europe/Rome

# Wi-Fi power saving off: the radio otherwise sleeps between packets and the first ones after a
# pause arrive late (a kiosk on Wi-Fi measured 107 ms to its own router). NetworkManager reads
# every file in conf.d; wifi.powersave = 2 means "disable". Harmless on Ethernet.
install -d /etc/NetworkManager/conf.d
printf '[connection]\nwifi.powersave = 2\n' > /etc/NetworkManager/conf.d/wifi-powersave-off.conf

# Wi-Fi: never give up joining. By default NetworkManager stops after 4 failed joins ("autoconnect-
# retries") and then waits until someone reconnects by hand. A failed join happens when the router's
# Wi-Fi answers before its DHCP does, i.e. right after a power cut or router restart, exactly when the
# kiosk boots too. Seen 2026-12-02: the router was down at power-on, the Pi never rejoined and could not
# be reached by SSH until it was power-cycled. The global default lives in the [main] section under the
# name autoconnect-retries-default (NOT as a [connection] key: the Pi's NetworkManager printed "unknown
# key" for that spelling on 2026-12-02). 0 = retry forever. It applies to every connection whose own
# autoconnect-retries is left at -1. Check: `sudo NetworkManager --print-config` must show it WITHOUT a warning.
printf '[main]\nautoconnect-retries-default=0\n' > /etc/NetworkManager/conf.d/wifi-retry-forever.conf
if command -v raspi-config >/dev/null; then
  raspi-config nonint do_boot_behaviour B2
else
  echo "warning: raspi-config missing; enable console auto-login for $KUSER manually."
fi

printf '\nDone. Reboot to start the kiosk:  sudo reboot\n'
