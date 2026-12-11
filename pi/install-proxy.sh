#!/bin/bash
# install-proxy.sh — installs the Pi's LOCAL PROXY (nginx) that adds the device
# secret X-Kiosk-Key to every API request (safetyInstructions item 1).
#
# RUN ON THE PI, from the repository folder:
#     cd ~/pi            (or ~/selfCheckout, wherever pi/ was copied)
#     sudo bash ./pi/install-proxy.sh
# "sudo" because it installs a package and writes to /etc.
#
# Safe to run again: it never replaces an existing secret. Run it again after
# changing KIOSK_UPSTREAM in /etc/selfcheckout/kiosk.conf (new server address).
#
# What it does, step by step:
#   1. reads KIOSK_UPSTREAM (the server the proxy forwards to) from kiosk.conf
#   2. installs nginx and openssl
#   3. creates the device secret ONCE, in a root-only file, and prints the
#      SHA-256 hash of it: that hash line goes into the SERVER's db.env
#   4. installs the nginx site (loopback only), removes nginx's default site
#   5. makes nginx restart by itself if it ever fails to start (see below)

set -euo pipefail
# -e  stop at the first failing command
# -u  unset variable = error
# -o pipefail  a pipeline fails if any command in it fails

HERE=$(cd "$(dirname "$0")" && pwd)     # absolute path of the pi/ folder
FILES="$HERE/files"
CONF=/etc/selfcheckout/kiosk.conf
KEYFILE=/etc/nginx/selfcheckout-key.conf
step() { printf '\n== %s\n' "$*"; }

if [ "$(id -u)" -ne 0 ]; then
  echo "Run with sudo:  sudo bash ./pi/install-proxy.sh" >&2
  exit 1
fi

# ── 1. Settings ──────────────────────────────────────────────────────────────
step "1/5 KIOSK_UPSTREAM from $CONF"
[ -r "$CONF" ] || { echo "$CONF not found: run install-kiosk.sh first." >&2; exit 1; }
KIOSK_UPSTREAM=""
# shellcheck source=/dev/null
. "$CONF"        # "." = run the file in this shell: its NAME=value lines become variables
if [ -z "$KIOSK_UPSTREAM" ]; then
  echo "KIOSK_UPSTREAM is not set in $CONF." >&2
  echo "Add a line like:  KIOSK_UPSTREAM=http://192.168.1.10:8000/" >&2
  exit 1
fi
# Only plain URL characters, and a trailing "/" (the template appends main/ and
# app/api/ to it). The strict pattern also keeps odd characters out of the nginx file.
if ! [[ "$KIOSK_UPSTREAM" =~ ^https?://[A-Za-z0-9._-]+(:[0-9]+)?(/[A-Za-z0-9._~-]+)*/$ ]]; then
  echo "KIOSK_UPSTREAM='$KIOSK_UPSTREAM' is not valid." >&2
  echo "Form: http(s)://host[:port]/[path/]  and it MUST end with '/'." >&2
  exit 1
fi
echo "upstream: $KIOSK_UPSTREAM"

# ── 2. Packages ──────────────────────────────────────────────────────────────
step "2/5 packages"
# Skip apt when both are already installed: the firewall (install-firewall.sh) blocks the
# ports apt needs, so a re-run to change KIOSK_UPSTREAM must not depend on the network.
if dpkg -s nginx openssl >/dev/null 2>&1; then
  echo "nginx and openssl are already installed: nothing to download"
else
  apt-get update
  apt-get install -y nginx openssl
fi

# The full local server of install-server.sh (Option B) uses the same port: not both.
if [ -e /etc/nginx/sites-enabled/selfcheckout ]; then
  echo "install-server.sh (Option B) is installed here; it conflicts with the proxy." >&2
  echo "Remove it first:  sudo rm /etc/nginx/sites-enabled/selfcheckout" >&2
  exit 1
fi

# ── 3. Device secret ─────────────────────────────────────────────────────────
# 32 random bytes from the system's secure generator = 64 hex characters.
# It is created only if the file does not exist yet, so a re-run never changes
# the secret the server already knows. To rotate it: delete the file, run again,
# and put the NEW hash line into the server's db.env.
# umask 077 = the new file is created readable by its owner (root) only.
step "3/5 device secret in $KEYFILE"
if [ ! -f "$KEYFILE" ]; then
  SECRET=$(openssl rand -hex 32)
  ( umask 077; printf 'proxy_set_header X-Kiosk-Key "%s";\n' "$SECRET" > "$KEYFILE" )
  echo "created a new secret"
else
  echo "exists, left unchanged"
fi
chown root:root "$KEYFILE"
chmod 600 "$KEYFILE"

# Read the secret back out of the file and hash it exactly as the server does
# (auth.php: hash('sha256', $secret) over the 64 hex characters). Only the HASH
# is printed; the secret is never shown.
SECRET=$(sed -n 's/^proxy_set_header X-Kiosk-Key "\([0-9a-f]\{64\}\)";$/\1/p' "$KEYFILE")
[ -n "$SECRET" ] || { echo "$KEYFILE has an unexpected format; delete it and run again." >&2; exit 1; }
HASH=$(printf '%s' "$SECRET" | sha256sum | cut -d' ' -f1)
SECRET=""

# ── 4. nginx site ────────────────────────────────────────────────────────────
step "4/5 nginx site"
# Split KIOSK_UPSTREAM (already validated above) into the parts the template needs:
#   https://kiosk.example.com/SelfCheckout/  ->  scheme https, host kiosk.example.com,
#   port 443 (default for the scheme), path /SelfCheckout/
# BASH_REMATCH holds the pieces matched by the groups of the last [[ =~ ]].
[[ "$KIOSK_UPSTREAM" =~ ^(https?)://([A-Za-z0-9._-]+)(:([0-9]+))?(/.*)$ ]]
UP_SCHEME=${BASH_REMATCH[1]}
UP_HOST=${BASH_REMATCH[2]}
UP_PORT=${BASH_REMATCH[4]}
UP_PATH=${BASH_REMATCH[5]}
if [ -z "$UP_PORT" ]; then
  if [ "$UP_SCHEME" = https ]; then UP_PORT=443; else UP_PORT=80; fi
  UP_HOSTHDR=$UP_HOST                 # default port: the Host header carries no port
else
  UP_HOSTHDR=$UP_HOST:$UP_PORT
fi
echo "forwarding to $UP_SCHEME://$UP_HOST:$UP_PORT$UP_PATH"

SITE=$(cat "$FILES/nginx-kiosk-proxy.conf")
SITE=${SITE//@UP_SCHEME@/"$UP_SCHEME"}          # quotes: "&" and "|" stay literal
SITE=${SITE//@UP_HOSTHDR@/"$UP_HOSTHDR"}
SITE=${SITE//@UP_HOST@/"$UP_HOST"}
SITE=${SITE//@UP_PORT@/"$UP_PORT"}
SITE=${SITE//@UP_PATH@/"$UP_PATH"}
printf '%s\n' "$SITE" > /etc/nginx/sites-available/selfcheckout-proxy

# Folder for the local copy of the static pages (proxy_cache_path in the site file). nginx
# creates only the LAST folder of that path, so the parent must exist, and the folder must
# belong to the user the nginx workers run as (the "user" line of nginx.conf; www-data on
# Debian), otherwise they cannot write to it and every request would skip the copy.
NGINX_USER=$(awk '/^user[ \t]/ { gsub(";", "", $2); print $2; exit }' /etc/nginx/nginx.conf)
NGINX_USER=${NGINX_USER:-www-data}
install -d -m 755 /var/cache/nginx
install -d -o "$NGINX_USER" -g "$NGINX_USER" -m 700 /var/cache/nginx/selfcheckout
echo "cache folder: /var/cache/nginx/selfcheckout (owner $NGINX_USER)"
ln -sf /etc/nginx/sites-available/selfcheckout-proxy /etc/nginx/sites-enabled/selfcheckout-proxy
# The default site listens on every network interface: remove it.
rm -f /etc/nginx/sites-enabled/default
nginx -t                      # syntax check; with set -e a typo stops here

# ── 5. Restart policy ────────────────────────────────────────────────────────
# With an upstream given as a NAME (the hosting), nginx looks the name up when it
# starts; with no internet at that moment it refuses to start, and by default
# systemd does not try again. This drop-in makes systemd retry every 5 s.
step "5/5 start and keep running"
install -d -m 755 /etc/systemd/system/nginx.service.d
printf '[Service]\nRestart=on-failure\nRestartSec=5\n' > /etc/systemd/system/nginx.service.d/restart.conf
systemctl daemon-reload
systemctl enable nginx
# restart, not reload: apt starts nginx right after installing it, with its DEFAULT
# settings (listening on every address). A reload kept those sockets open on the
# Pi (seen 2026-11-27: 0.0.0.0:80 although the config says 127.0.0.1:80); a
# restart makes the running nginx match the files. A few seconds without a
# proxy is harmless: the launcher and waiting.html retry.
systemctl restart nginx

printf '\nDone.\n\n'
printf 'Put this line into db.env on the SERVER (it is a hash: not secret):\n'
printf '  KIOSK_SECRET_HASH=%s\n\n' "$HASH"
printf 'Also on the server, in db.env:  ALLOWED_ORIGINS=http://localhost\n'
printf 'and remove KIOSK_AUTH_MODE=off (otherwise the secret is never checked).\n'
