#!/bin/bash
# install-firewall.sh — the Pi's firewall with a built-in safety net.
#
# RUN ON THE PI, from the folder that holds pi/ (usually your home folder):
#     sudo bash ./pi/install-firewall.sh apply      load the rules, auto-undo in 5 minutes
#     sudo bash ./pi/install-firewall.sh confirm    keep them: cancel the undo, load them at every boot
#     sudo bash ./pi/install-firewall.sh check      only validate the file, change nothing
#
# WHY TWO STEPS (apply, then confirm)
#   A wrong firewall rule can cut your SSH access. "apply" loads the rules and
#   starts a 5-minute timer that deletes them again. You then open a SECOND SSH
#   window: if it works (and the kiosk works), run "confirm" in the first window.
#   If anything is wrong, do nothing: after 5 minutes the rules vanish by
#   themselves and you are back where you started. (The window you already have
#   open keeps working while the rules load: its connection is "established".)
#
# What "apply" does:
#   1. reads KIOSK_UPSTREAM from /etc/selfcheckout/kiosk.conf (the server)
#   2. builds /etc/nftables.conf from files/nftables-kiosk.conf (the old file is
#      saved once as /etc/nftables.conf.original)
#   3. checks the file (nft -c), loads it, starts the 5-minute undo timer

set -euo pipefail
# -e  stop at the first failing command
# -u  unset variable = error
# -o pipefail  a pipeline fails if any command in it fails

HERE=$(cd "$(dirname "$0")" && pwd)
FILES="$HERE/files"
CONF=/etc/selfcheckout/kiosk.conf
RULES=/etc/nftables.conf
TIMER=kiosk-fw-revert
NFT=$(command -v nft || echo /usr/sbin/nft)
step() { printf '\n== %s\n' "$*"; }

if [ "$(id -u)" -ne 0 ]; then
  echo "Run with sudo:  sudo bash ./pi/install-firewall.sh apply|confirm|check" >&2
  exit 1
fi
MODE=${1:-}

# ── Build the rules file (used by "apply" and "check") ───────────────────────
build_rules() {
  [ -r "$CONF" ] || { echo "$CONF not found." >&2; exit 1; }
  KIOSK_UPSTREAM=""
  # shellcheck source=/dev/null
  . "$CONF"
  [ -n "$KIOSK_UPSTREAM" ] || { echo "KIOSK_UPSTREAM is not set in $CONF." >&2; exit 1; }
  # scheme://host[:port]/...   (same strict form install-proxy.sh enforces)
  if ! [[ "$KIOSK_UPSTREAM" =~ ^(https?)://([A-Za-z0-9._-]+)(:([0-9]+))?(/.*)?$ ]]; then
    echo "KIOSK_UPSTREAM='$KIOSK_UPSTREAM' is not valid." >&2
    exit 1
  fi
  local scheme=${BASH_REMATCH[1]} host=${BASH_REMATCH[2]} port=${BASH_REMATCH[4]}
  if [ -z "$port" ]; then
    if [ "$scheme" = https ]; then port=443; else port=80; fi
  fi
  if [[ "$host" =~ ^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    SERVER_RULES="ip daddr $host tcp dport $port accept"
    echo "server rule: only $host port $port"
  else
    SERVER_RULES="tcp dport $port accept"
    echo "server rule: port $port to any address (upstream is the name '$host')"
  fi
  # Fill the placeholder with bash's ${var//pattern/replacement} (quoted: literal).
  local text
  text=$(cat "$FILES/nftables-kiosk.conf")
  text=${text//@SERVER_RULES@/"$SERVER_RULES"}
  printf '%s\n' "$text" > "$1"
}

case "$MODE" in
check)
  step "check: build and validate (nothing is loaded)"
  TMP=$(mktemp)
  build_rules "$TMP"
  "$NFT" -c -f "$TMP"        # -c = check only
  rm -f "$TMP"
  echo "rules file is valid"
  ;;

apply)
  step "1/3 build $RULES"
  [ -f "$RULES.original" ] || { [ -f "$RULES" ] && cp -p "$RULES" "$RULES.original"; } || true
  NEW=$(mktemp)
  build_rules "$NEW"
  step "2/3 validate"
  "$NFT" -c -f "$NEW"
  install -m 755 "$NEW" "$RULES"      # nftables.service runs this file at boot
  rm -f "$NEW"
  echo "valid, installed as $RULES"

  step "3/3 load, with an automatic undo in 5 minutes"
  # Stop an earlier undo timer, then start a new one BEFORE loading, so a failure
  # while loading cannot leave you without the net.
  systemctl stop "$TIMER.timer" "$TIMER.service" 2>/dev/null || true
  systemd-run --quiet --unit="$TIMER" --on-active=300 \
    --description="undo the kiosk firewall if not confirmed" "$NFT" flush ruleset
  "$NFT" -f "$RULES"
  echo
  echo "Rules are LOADED. They will be removed automatically in 5 minutes."
  echo "Now, in a SECOND window on the PC:"
  echo "  1. ssh kiosk@kiosk.local          (must still work)"
  echo "  2. the kiosk screen must still work"
  echo "If both work, in THIS window run:  sudo bash ./pi/install-firewall.sh confirm"
  ;;

confirm)
  step "confirm"
  if ! "$NFT" list tables | grep -q 'inet kiosk_fw'; then
    echo "The rules are not loaded (the 5 minutes ran out?). Run 'apply' again." >&2
    exit 1
  fi
  systemctl stop "$TIMER.timer" "$TIMER.service" 2>/dev/null || true
  systemctl enable nftables >/dev/null 2>&1      # load /etc/nftables.conf at every boot
  echo "undo timer cancelled; the firewall is permanent and loads at boot."
  systemctl is-enabled nftables
  ;;

*)
  echo "Usage: sudo bash ./pi/install-firewall.sh apply|confirm|check" >&2
  exit 1
  ;;
esac
