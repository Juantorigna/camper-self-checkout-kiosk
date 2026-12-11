#!/bin/bash
# install-server.sh — OPTIONAL: runs the PHP back end on the Pi itself.
#
# Use it when the Pi should be self-contained (Chromium talks to
# http://localhost). Skip it if the back end runs on another machine
# (your PC or the IIS server); then set KIOSK_URL in kiosk.conf to that machine.
#
# RUN ON THE PI, from the repository folder:
#     sudo ./pi/install-server.sh
# Run it again after every `git pull` to publish the new version.
#
# What it does:
#   1. installs nginx (web server) and PHP-FPM with the MySQL and cURL modules
#   2. copies main/ and app/ to /var/www/selfcheckout (the repo itself, with
#      dev/, .git and the docs, is never served)
#   3. creates /etc/selfcheckout/db.env from dev/db.env.example if missing,
#      readable only by root and the web server (it holds DB password + Shelly key)
#   4. installs the nginx site (loopback only) and removes the default site
#
# What it does NOT do: install a database. The kiosk uses the real management-app
# MySQL/MariaDB over the network; DB_HOST in db.env points to it.

set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(dirname "$HERE")
step() { printf '\n== %s\n' "$*"; }

if [ "$(id -u)" -ne 0 ]; then
  echo "Run with sudo:  sudo ./pi/install-server.sh" >&2
  exit 1
fi

# ── 1. Packages ──────────────────────────────────────────────────────────────
# nginx       serves files and passes .php requests to PHP-FPM
# php-fpm     long-running PHP process pool ("FastCGI Process Manager")
# php-mysql   the pdo_mysql driver used by backendGate.php
# php-curl    used by shelly.php to call Shelly Cloud
# rsync       copies the files in step 2
step "1/4 packages"
apt-get update
apt-get install -y nginx php-fpm php-mysql php-curl rsync

# ── 2. Publish the code ──────────────────────────────────────────────────────
# rsync --delete makes the target an exact copy (files removed from the repo
# disappear from the server too). Owner root, readable by everyone: the web
# server (user www-data) can read the code but cannot modify it.
step "2/4 copy main/ and app/ to /var/www/selfcheckout"
install -d -m 755 /var/www/selfcheckout
rsync -a --delete --chown=root:root --chmod=D755,F644 \
  "$REPO/main" "$REPO/app" /var/www/selfcheckout/

# ── 3. Secrets file ──────────────────────────────────────────────────────────
# Mode 640, owner root, group www-data: root can edit, PHP (www-data) can read,
# any other user on the Pi (including the kiosk user running Chromium) cannot.
step "3/4 /etc/selfcheckout/db.env"
install -d -m 755 /etc/selfcheckout
if [ ! -f /etc/selfcheckout/db.env ]; then
  install -m 640 -o root -g www-data "$REPO/dev/db.env.example" /etc/selfcheckout/db.env
  echo "created from dev/db.env.example: EDIT IT NOW with  sudo nano /etc/selfcheckout/db.env"
else
  chown root:www-data /etc/selfcheckout/db.env
  chmod 640 /etc/selfcheckout/db.env
  echo "exists, left unchanged"
fi

# ── 4. nginx site ────────────────────────────────────────────────────────────
# PHP-FPM's socket file name contains the PHP version (php8.4-fpm.sock, ...),
# so find it instead of hard-coding it.
step "4/4 nginx site"
FPM_SOCK=$(find /run/php -maxdepth 1 -name 'php*-fpm.sock' | sort | tail -n 1)
if [ -z "$FPM_SOCK" ]; then
  systemctl restart 'php*-fpm' || true
  FPM_SOCK=$(find /run/php -maxdepth 1 -name 'php*-fpm.sock' | sort | tail -n 1)
fi
[ -n "$FPM_SOCK" ] || { echo "PHP-FPM socket not found in /run/php" >&2; exit 1; }
echo "PHP-FPM socket: $FPM_SOCK"

sed "s|@FPM_SOCK@|$FPM_SOCK|" "$HERE/files/nginx-selfcheckout.conf" \
  > /etc/nginx/sites-available/selfcheckout
ln -sf /etc/nginx/sites-available/selfcheckout /etc/nginx/sites-enabled/selfcheckout
# The default site listens on every network interface: remove it.
rm -f /etc/nginx/sites-enabled/default

nginx -t                      # syntax check; with set -e a typo stops here
systemctl enable --now nginx
systemctl reload nginx

printf '\nDone. Test from the Pi:\n'
printf '  curl -s -X POST -H "Content-Type: application/json" -d %s http://localhost/app/api/lookup.php\n' \
  "'{\"plate\":\"AB123CD\",\"key_number\":\"17\"}'"
