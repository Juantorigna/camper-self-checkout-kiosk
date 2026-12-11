# Raspberry Pi kiosk

Runs the self-checkout on a **Raspberry Pi 4** with a **Waveshare 15.6" HDMI touchscreen**
(1920x1080, USB touch) in portrait. It replaces the Android tablet of the original plan
(README work-plan item 6): no app to write, the Pi shows the same `main/html/*.html` pages in
Chromium.

## 1. How it works

### Boot chain

```
power on
 └─ Raspberry Pi OS Lite boots (no desktop installed)
     └─ getty auto-logs the kiosk user in on tty1 (the physical screen)
         └─ ~/.profile:  exec labwc                       ← graphical session, restarts if it crashes
             └─ ~/.config/labwc/autostart
                 └─ /usr/local/bin/kiosk-browser           ← reads /etc/selfcheckout/kiosk.conf
                     ├─ wlr-randr: rotate HDMI output to portrait
                     ├─ wait up to 20 s for KIOSK_URL to answer
                     └─ loop forever: chromium --kiosk <start page>
                          start page = KIOSK_URL if the server answered,
                          otherwise the local waiting.html (five-language
                          "contact reception" card), which retries every 3 s
                          and switches to KIOSK_URL by itself
```

| Piece | What it is | Why this one |
|---|---|---|
| Raspberry Pi OS **Lite** | OS without desktop | Smaller (fits easily on 16 GB), boots faster, less to attack and update |
| **labwc** | Wayland *compositor*: the program that puts windows on the screen and routes touches to them | Same compositor Raspberry Pi OS uses on its desktop; supports rotating the touch panel together with the screen |
| **wlr-randr** | Command that changes an output (rotation) | Scriptable, works with labwc |
| **Chromium** `--kiosk` | Browser, full screen, no address bar | Same engine as the Android WebView the pages were built for |
| Chromium **policy** | JSON in `/etc/chromium/policies/managed/` | Only the kiosk server can be opened, DevTools/downloads/printing off (part of safetyInstructions item 12) |

### Where the PHP back end runs (choose one)

```
Option A  (first test)                 Option B  (self-contained Pi)
┌────────── Pi ──────────┐             ┌──────────────── Pi ─────────────────┐
│ Chromium               │             │ Chromium ──▶ nginx + PHP (127.0.0.1)│
└────┬───────────────────┘             └──────────────────┬───────┬──────────┘
     │ http://<pc-ip>:8000                                │       │ HTTPS
┌────▼──── your PC ──────┐                    MySQL :3306 │       ▼
│ php -S + Docker MariaDB│             ┌──────────────────▼──┐  Shelly Cloud
└────────────────────────┘             │ management-app database │
                                       └─────────────────────┘
```

- **A** needs nothing on the Pi except `install-kiosk.sh`. Good for checking screen, rotation and
  touch with the seed data you already use.
- **B** (`install-server.sh`) runs nginx + PHP on the Pi, listening **only on 127.0.0.1**: no other
  device on the network can call the still-unauthenticated API. The Pi then needs network access to
  the management-app MySQL server, and `db.env` (DB password, Shelly key) lives on the Pi's SD card.
- The IIS server of the original plan is a third option: set `KIOSK_URL` to its address.

### Files in this folder

```
pi/
  README.md                    this guide
  install-kiosk.sh             step 5: browser, compositor, rotation, touch, auto-start
  install-server.sh            step 4B (optional): nginx + PHP on the Pi
  install-proxy.sh             step 4C (target setup): local nginx proxy that adds the device secret
  kiosk.conf.example           settings template → /etc/selfcheckout/kiosk.conf
  files/kiosk-browser.sh       launcher → /usr/local/bin/kiosk-browser
  files/waiting.html           page shown while the server is unreachable → /usr/local/share/selfcheckout/
  files/labwc-autostart        → ~/.config/labwc/autostart
  files/labwc-rc.xml           template → ~/.config/labwc/rc.xml (touch ↔ screen mapping)
  files/chromium-policy.json   template → /etc/chromium/policies/managed/selfcheckout.json
  files/nginx-selfcheckout.conf  template → /etc/nginx/sites-available/selfcheckout (Option B)
  files/nginx-kiosk-proxy.conf   template → /etc/nginx/sites-available/selfcheckout-proxy (Option C)
```

Each script is commented line by line. Read it before running it: that is the fastest way to learn
what changes on the Pi.

## 2. Hardware

| Part | Notes |
|---|---|
| Raspberry Pi 4 Model B, 3 GB | Confirmed from the box label. `free -h` after step 2 should report about 2.9 GiB. 3 GB is ample for one Chromium page plus nginx and PHP (Option B). |
| Pi power supply | Official 5.1 V / 3 A USB-C. Weaker phone chargers cause random reboots and a lightning-bolt icon (`vcgencmd get_throttled` ≠ `0x0`). |
| Waveshare 15.6" HDMI LCD | 1920x1080, capacitive touch over USB. Models differ: check the labels on its ports and the Waveshare wiki page for **your** model. |
| Screen power | The panel needs its own supply (the Pi's USB ports give max 1.2 A in total, not enough for a 15.6" backlight). Use the power port/adapter Waveshare specifies. |
| Video cable | **micro-HDMI** (Pi side) to HDMI (screen side). Plug it into **HDMI0**, the micro-HDMI port next to the USB-C power socket. |
| Touch cable | USB-A (Pi) to the screen's port labelled **Touch**. This carries the touch data. |
| microSD 16 GB | Enough: Lite + Chromium ≈ 4 GB. Use a branded card (A1/A2 class); cheap cards are the most common kiosk failure. |
| Network | Ethernet cable preferred over Wi-Fi for a fixed kiosk (no dropouts, no Wi-Fi password on the SD card). |
| Heat sink (later) | The Pi 4 slows itself down above ~80 °C. One Chromium page is a light load, but a closed enclosure in the sun is not. Until the heat sink is fitted, check `vcgencmd measure_temp` (see section 8). |

## 3. Step 1 — Prepare the SD card (on your PC)

**What:** write the operating system to the card, with your settings pre-filled.
**Where:** Windows PC, program *Raspberry Pi Imager* (download from raspberrypi.com/software).

1. *Choose Device*: Raspberry Pi 4.
2. *Choose OS*: **Raspberry Pi OS (other) → Raspberry Pi OS Lite (64-bit)**.
3. *Choose Storage*: the SD card (double-check the drive letter: it will be erased).
4. *Next → Edit settings* (OS customisation):
   - Hostname: `kiosk` (the Pi will be reachable as `kiosk.local`)
   - Username `kiosk` + a strong password (write it down in your password manager)
   - Wi-Fi only if you have no Ethernet cable
   - Locale: time zone `Europe/Rome`, keyboard `it`
   - *Services* tab: **Enable SSH**, password authentication
5. *Save → Yes* and wait for write + verify.

**Why SSH:** the screen will be taken over by the kiosk, so all maintenance happens from your PC over
the network with SSH (a remote terminal).

## 4. Step 2 — First boot and SSH

1. Card into the Pi. Connect: HDMI0 → screen, USB → screen *Touch* port, Ethernet, screen power.
   Pi power **last**.
2. First boot takes 1–2 minutes (it resizes the file system and reboots once). The screen shows text
   and ends at a login prompt: that is expected, there is no desktop.
3. On the PC, PowerShell:

```powershell
ssh kiosk@kiosk.local
```

Answer `yes` to the fingerprint question the first time, then type the password. The prompt becomes
`kiosk@kiosk:~ $`: every following command runs **on the Pi** until you type `exit`.
If `kiosk.local` is not found, read the Pi's IP from your router's device list and use `ssh kiosk@<ip>`.

4. Update the system and check the hardware (on the Pi):

```bash
sudo apt update && sudo apt full-upgrade -y
```

```bash
free -h
```

```bash
vcgencmd measure_temp
```

## 5. Step 3 — Copy the project to the Pi

**What:** clone the repository, so the install scripts and the web pages are on the Pi.

```bash
sudo apt install -y git
```

```bash
git clone https://github.com/<your-user>/selfCheckout.git ~/selfCheckout
```

If the repository is private, Git asks for a user name and a password: the password is a GitHub
**personal access token** (GitHub → Settings → Developer settings → Fine-grained tokens, read-only
access to this repository only), not your GitHub password.

```bash
cd ~/selfCheckout
```

## 6. Step 4 — Back end

### Option A: the PHP server on your PC (first test)

On the **PC**, PowerShell, repo folder (same as `dev/README.md`), with `SHELLY_MODE=fake` in your `db.env`:

```powershell
docker compose -f dev/docker-compose.yml up -d
```

```powershell
$env:DB_ENV_PATH="C:\kiosk-secrets\db.env"
```

```powershell
php -S 0.0.0.0:8000 -t .
```

`0.0.0.0` = listen on every network card, so the Pi can connect (`127.0.0.1` would accept only the PC
itself). Windows Firewall blocks this by default; allow it once from an **administrator** PowerShell:

```powershell
New-NetFirewallRule -DisplayName "Kiosk dev 8000" -Direction Inbound -Protocol TCP -LocalPort 8000 -Action Allow -Profile Private
```

Find the PC's IP with `ipconfig` (line *IPv4 Address*). Remember: `php -S -t .` serves the whole repo
folder to the LAN, which is why `db.env` must stay outside it (`C:\kiosk-secrets\`). Use this only on
the trusted network and only for testing.

### Option B: the PHP server on the Pi

```bash
sudo ./pi/install-server.sh
```

Then fill in the secrets (database of the management-app, Shelly):

```bash
sudo nano /etc/selfcheckout/db.env
```

`nano` basics: arrows to move, type to edit, `Ctrl+O` `Enter` to save, `Ctrl+X` to exit. Start with
`SHELLY_MODE=fake`. `DB_HOST` = IP of the machine running the management-app MySQL, `DB_PORT=3306`.
That MySQL must accept the Pi: a user created for the Pi's IP (`'kiosk'@'192.168.1.50'`, with only
the grants in `dev/README.md`), `bind-address` not limited to 127.0.0.1, port 3306 open in that
machine's firewall for the Pi's IP only. Give the Pi a fixed IP (DHCP reservation in the router) so
that rule stays valid.

Test from the Pi (the script prints this command at the end):

```bash
curl -s -X POST -H "Content-Type: application/json" -d '{"plate":"AB123CD","key_number":"17"}' http://localhost/app/api/lookup.php
```

`{"found":true,...}` or `{"found":false}` = the chain Pi → PHP → database works.
`{"error":"Server configuration error"}` = `db.env` missing/unreadable or DB unreachable; the real
cause is in the log (PHP messages go to nginx's error log):

```bash
sudo tail -n 20 /var/log/nginx/error.log
```

Verified on a Debian-family system (Ubuntu 24.04, nginx 1.24, PHP 8.3, MariaDB): `/main/...` → 200,
`/app/lib/*`, `/app/cacert.pem`, `/dev/*` → 404, lookup + checkout with `SHELLY_MODE=fake` moved the
seed guest to `usciti`.

### Option C: server elsewhere, through the local proxy (target setup)

The server rejects every request that lacks the secret header `X-Kiosk-Key`, and Chromium cannot add headers.
So Chromium talks to an nginx on the Pi, and that nginx forwards to the real server and adds the header:

```
Chromium ──http://localhost──▶ nginx on the Pi ──▶ server (PC now, hosting at go-live)
                               adds X-Kiosk-Key on /app/api/ only
```

- nginx listens on `127.0.0.1:80` only. It forwards `/main/` and `/app/api/` to `KIOSK_UPSTREAM` (set in
  `/etc/selfcheckout/kiosk.conf`, must end with `/`); everything else is 404.
- `sudo bash ./pi/install-proxy.sh` installs it. The device secret (64 hex characters) is created on the Pi, ONCE, in
  `/etc/nginx/selfcheckout-key.conf` (owner root, mode 600). The script prints only the hash line to paste into the
  SERVER's `db.env`: `KIOSK_SECRET_HASH=...`. The secret itself is never printed and never leaves the Pi.
- On the server's `db.env` also set `ALLOWED_ORIGINS=http://localhost` (the browser's origin is the proxy's, and nginx
  passes `Origin` through) and remove `KIOSK_AUTH_MODE=off`.
- With an `https://` upstream nginx verifies the server's certificate against the Pi's trusted authorities
  (`ca-certificates`, kept current by `apt full-upgrade`) and refuses the connection if it does not verify.
- When the upstream is down nginx closes the connection without sending a page (status 444), so the launcher's check
  and `waiting.html` still see "server down". Do not replace this with a normal 502 page: both treat any HTTP answer
  as "up".
- **Speed.** Measured from the Pi, every file cost 0.4 to 0.55 s when fetched from the hosting (new
  TCP + TLS connection each time), so a screen with a chain of dependent files took about 5 s. The proxy therefore
  (1) keeps a local copy of `/main/` (HTML, CSS, JS, fonts, images, language files) in `/var/cache/nginx/selfcheckout`,
  fresh for 5 minutes, then revalidated with a conditional request (about 0.4 s, answered `304` when unchanged): a file
  you upload to the host shows on the kiosk within about 5 minutes; and (2) keeps connections to the host open for the
  API (`upstream` with `keepalive`, one pool per nginx worker, closed after 30 s idle). `/app/api/` is NEVER cached and
  the secret is added only there. Stale copies are deliberately NOT served when the host is down (no
  `proxy_cache_background_update`, `use_stale` only `updating`): the launcher and `waiting.html` must still see "server
  down" (status 444). Cost: the first visit of each file after a reboot (the cache is RAM with the overlay on) is as
  slow as before; the install script creates the cache folder owned by the nginx worker user.
- **Weak Wi-Fi.** After a power cut a page can come up WITHOUT its stylesheet: the HTML arrives but the CSS request
  times out (`upstream timed out (110: Connection timed out) while connecting` in `/var/log/nginx/error.log`, in bursts).
  Chromium does not retry a failed stylesheet, so the page stays plain until the inactivity reload. A healthy link to the
  router answers in 2-5 ms; if `ping` shows 100 ms or more with packet loss, the link itself is poor. **Ideal cure:
  Ethernet** (the firewall rules name no interface). Otherwise improve the Wi-Fi: check the band (`iw dev wlan0 link` shows
  the frequency; 5 GHz is usually calmer than 2.4 GHz), the place of the Pi (not behind a metal frame or the screen), and if
  needed an access point close to the kiosk or a USB Wi-Fi adapter with an external antenna. Software mitigations: the
  launcher fetches the first screen's css/js/png before opening Chromium (`server_up` in `kiosk-browser.sh`; it also warms
  the local copy), Wi-Fi power saving is off (`/etc/NetworkManager/conf.d/wifi-powersave-off.conf`, written by
  `install-kiosk.sh`), the proxy connect limit is 6 s, and `proxy_next_upstream error timeout` allows 3 tries over the same
  server listed twice (`max_fails=0`). A request that never connected is retried; a request the server already received is
  NEVER repeated (tested: a POST that got no answer reached the server once), so the checkout cannot run twice.
  `waiting.html` switches to screen 1 as soon as the HTML answers and cannot prefetch the css like the launcher does, so
  `repairStylesheets()` in `main/js/utils.js` re-requests any stylesheet that failed (5 tries, 2 s apart, no page
  reload). If the router is down at power-on, NetworkManager may give up joining after 4 failed tries:
  `install-kiosk.sh` writes `/etc/NetworkManager/conf.d/wifi-retry-forever.conf` (`[main]`
  `autoconnect-retries-default=0`, retry forever). Quick checks on a Pi: `ping -c 10 -i 0.5 <router> | tail -n 3` and
  `nmcli -f IN-USE,SSID,SIGNAL,RATE device wifi list`.
- Rotate the secret: `sudo rm /etc/nginx/selfcheckout-key.conf`, run the script again, put the NEW hash line into
  the server's `db.env`.
- Hosting upstream: nginx resolves the host name when it starts. If the internet is down at that moment nginx fails
  to start; the script adds a systemd setting that retries every 5 s.
- Verified on a Pi against a development server: API through the proxy 200, foreign `Origin` 403,
  server stopped = connection closed, full guest flow with fake Shelly, and "server down at boot" (waiting card, then
  screen 1 by itself when the server starts). Check after every edit of `kiosk.conf` with
  `grep -v '^#' /etc/selfcheckout/kiosk.conf | grep -v '^$'`.
- Go-live: set `KIOSK_UPSTREAM=https://kiosk.example.com/SelfCheckout/`, re-run `sudo bash ./pi/install-proxy.sh`
  (the secret is kept and the same hash line is printed again), put that hash and `ALLOWED_ORIGINS=http://localhost`
  into the hosting's `db.env`.

**Security note for B:** the SD card holds the DB password and the Shelly key. Anyone who takes the
card can read them. Mitigations: lockable enclosure, a DB user with minimum rights (safetyInstructions
item 8), and rotate both secrets if the Pi or the card is ever lost.

## 7. Step 5 — Install the kiosk

Plug in the touch USB cable **before** running this: the script asks the system for the touch panel's
name and writes it into the labwc configuration.

```bash
sudo ./pi/install-kiosk.sh
```

Set the page to open (Option A: your PC's IP and port 8000; Option B: leave `localhost`) and check the
other values; every line is explained in the file:

```bash
sudo nano /etc/selfcheckout/kiosk.conf
```

If you changed the host in `KIOSK_URL`, run `sudo ./pi/install-kiosk.sh` again (it rewrites the
browser allowlist for the new host), then:

```bash
sudo reboot
```

After ~30 s the language screen appears in portrait. Your SSH session closes on reboot: reconnect with
`ssh kiosk@kiosk.local`.

## 8. Step 6 — Acceptance checks (at the screen)

| Check | Expected | If not |
|---|---|---|
| Orientation | Portrait, logo at the top | Upside down: `KIOSK_ROTATION` 90 ↔ 270, reboot |
| Touch position | Tap a flag: that language opens | Touch lands elsewhere: section 10, "touch is offset" |
| Size | Language buttons fill the width with margins, nothing cut | `KIOSK_SCALE` (1.35 = designed size; lower = smaller) |
| On-screen keyboard (screen 3) | Keys type into plate/key fields | No system keyboard should appear: the page has its own |
| Swipe / pinch | No zoom, no "back" navigation | Check `kiosk-browser` flags in the log |
| Full flow, fake Shelly | Gate countdown runs, guest moved to `usciti` | `sudo tail /var/log/nginx/error.log` (B) or the PHP window (A) |
| Inactivity | After 60 s of no touch, back to screen 1 | — |
| Power cut | Unplug + replug the Pi: kiosk returns by itself | — |
| All 5 languages | Text fits on every screen | — |
| Server down at boot | Blank for about 20 to 25 s (silent grace), then the "connection problem" card in five languages (`waiting.html`); NOT Chromium's grey error page. Log: `server not reachable after N s, showing the waiting page` | Check `/usr/local/share/selfcheckout/waiting.html` exists (root, 644) and the policy allows `file:///usr/local/share/selfcheckout/waiting.html` |
| Server comes back | The card disappears by itself and screen 1 opens, no touch, no reboot. Measured 2026-11-26: about 4 s after the server started (retry every 3 s, each check limited to 3 s) | The page keeps asking `?next=` (the kiosk URL); check `KIOSK_URL` in `/etc/selfcheckout/kiosk.conf` |
| `pkill chromium` while the server is down | Same card again after the grace period (the launcher re-checks the server before every start), never the error page | `journalctl -t kiosk-browser -n 10` |

Only after all of this: `SHELLY_MODE=live` with the real Shelly values in `db.env`, and the on-site
barrier test (safetyInstructions item 13).

## 9. Daily operation and updates

All commands over SSH from the PC. If the overlay file system (section 11) is on, switch it off first,
or the change disappears at the next reboot.

| Task | Command |
|---|---|
| Restart only the browser (the launcher restarts it within 2 s) | `pkill chromium` |
| Launcher log (start-ups, crashes, rotation) | `journalctl -t kiosk-browser -n 50` |
| PHP / API errors (Option B) | `sudo tail -n 50 /var/log/nginx/error.log` |
| Temperature (keep below ~70 °C) | `vcgencmd measure_temp` |
| Throttling: `0x0` = never under-volted or overheated since boot | `vcgencmd get_throttled` |
| Free space on the SD card | `df -h /` |
| System updates (Chromium included) | `sudo apt update && sudo apt full-upgrade -y && sudo reboot` |

**Updating the kiosk to a new version of the repo:**

```bash
cd ~/selfCheckout && git pull
```

```bash
sudo ./pi/install-server.sh
```

```bash
sudo ./pi/install-kiosk.sh
```

```bash
sudo reboot
```

`install-server.sh` is needed only with Option B (it copies the new `main/` and `app/` to
`/var/www/selfcheckout`); both scripts are safe to re-run and keep your `kiosk.conf` and `db.env`.

**Maintenance at the screen:** plug in a USB keyboard and press `Ctrl+Alt+F2` for a text login on
tty2; `Ctrl+Alt+F1` returns to the kiosk.

### SSH access: key only (since 2026-11-26)

Password login over SSH is OFF. Only the key pair made on the PC opens a session.

| Item | Where | Notes |
|---|---|---|
| Private key `id_ed25519` | PC, `C:\Users\<you>\.ssh` (outside OneDrive and outside the repo) | Encrypted with a passphrase. Never copy, paste, commit or e-mail it. One key pair per PC |
| Public key (one line) | Pi, `/home/kiosk/.ssh/authorized_keys` (folder mode 700, file mode 600) | LF line ending; label `pc-kiosk-admin` |
| Server settings | Pi, `/etc/ssh/sshd_config.d/10-kiosk-hardening.conf` | `PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `PermitRootLogin no` |

`sshd` takes the FIRST value it reads for each setting and reads the drop-in files in alphabetical order, so
`10-kiosk-hardening.conf` overrides `50-cloud-init.conf` (which says `PasswordAuthentication yes`).

**Log in** (PC, PowerShell). It asks for the KEY passphrase, not the Pi password; `scp` asks for it too:

```powershell
ssh kiosk@kiosk.local
```

**Check the server settings** (Pi). Expected: `passwordauthentication no`, `kbdinteractiveauthentication no`,
`permitrootlogin no`, `pubkeyauthentication yes`:

```bash
sudo sshd -T | grep -Ei '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin|pubkeyauthentication) '
```

**Prove passwords are refused** (PC, PowerShell). Expected: `Permission denied (publickey).` at once, with no
password prompt:

```powershell
ssh -o PubkeyAuthentication=no kiosk@kiosk.local
```

**Rule for any change to login methods:** switch one off only after its replacement has been proven from a
SECOND window while the first session stays open. Existing sessions survive `sudo systemctl reload ssh`, so the
first window is the way back.

**Adding another PC:** generate a key pair on that PC (`ssh-keygen -t ed25519`, with a passphrase), copy its `.pub`
file to the Pi with `scp`, then on the Pi append it to `authorized_keys`. Windows writes `.pub` files with CR+LF line
endings, which leave a carriage return in the file. Remove it and check:

```bash
sed -i 's/\r$//' ~/.ssh/authorized_keys
```

```bash
cat -A ~/.ssh/authorized_keys
```

`cat -A` must show every line ending in `$` with no `^M`.

**Recovery if the key is lost or the PC dies:** plug a USB keyboard into the Pi, press `Ctrl+Alt+F2`, log in as `kiosk`
with the Pi password. A local login does not use SSH, so the password still works there. Then either append a new
public key to `~/.ssh/authorized_keys`, or delete `/etc/ssh/sshd_config.d/10-kiosk-hardening.conf` and run
`sudo systemctl reload ssh` to allow passwords again. `Ctrl+Alt+F1` returns to the kiosk. Keep a USB keyboard with the kiosk.

**Backup of the private key:** copy `id_ed25519` once to a USB
stick kept in a safe place; never to OneDrive, e-mail or any cloud.

**Overlay file system:** with the overlay on (section 11), edits to `authorized_keys` and `sshd_config.d` are lost at
reboot. The key and the settings above were made before the overlay; disable the overlay first for any later change.

### Firewall (since 2026-11-27)

nftables, table `inet kiosk_fw` in `/etc/nftables.conf` (built from `pi/files/nftables-kiosk.conf`; the previous file is
saved once as `/etc/nftables.conf.original`), loaded at every boot by the `nftables` service. Default policy is DROP in
both directions:

| Direction | Allowed |
|---|---|
| In | replies to connections the Pi started; loopback; SSH (22) from private address ranges only (`10/8`, `172.16/12`, `192.168/16`, IPv6 link-local and unique-local); DHCP answers; ICMP, ICMPv6, IGMP; mDNS (so `kiosk.local` resolves) |
| Out | loopback (Chromium to the proxy); DHCP; DNS to a private resolver (the router); NTP (UDP 123); mDNS; ICMP, ICMPv6, IGMP; **the server**: with `KIOSK_UPSTREAM` an IP address (the PC now) only that address and port, with a name (the hosting) its port 443 to any address (a name has no fixed IP; the proxy checks the certificate) |

No interface names (works on `wlan0` and `eth0`) and no public IP anywhere, so a change of the provider's address or of
the camp's private subnet does not matter. Only the dev rule names your PC's IP: if it changes, edit `KIOSK_UPSTREAM`
and re-run `apply`/`confirm` below.

**Install or change** (Pi). `apply` loads the rules and starts a 5-minute timer that removes them again; open a SECOND
SSH window and check SSH and the kiosk; only then run `confirm` in the first window (cancels the timer and enables the
rules at boot). If the second window fails, do nothing: after 5 minutes the rules vanish.

```bash
sudo bash ./pi/install-firewall.sh check
```

```bash
sudo bash ./pi/install-firewall.sh apply
```

```bash
sudo bash ./pi/install-firewall.sh confirm
```

**Maintenance mode for `apt` (verified 2026-11-27).** Outbound ports 80 and 443 are blocked. Open them in memory only,
update, then reload the file from disk (this removes the temporary rule). With the overlay on, disable it first:

```bash
sudo nft add rule inet kiosk_fw output tcp dport '{ 80, 443 }' accept
```

```bash
sudo apt update && sudo apt full-upgrade -y
```

```bash
sudo systemctl restart nftables
```

Check that it is closed again (`curl exit: 28` = blocked) and that the table is loaded:

```bash
curl -s -o /dev/null --max-time 4 https://example.com; echo "curl exit: $?"
```

```bash
sudo nft list tables
```

**Emergency, at the Pi's keyboard** (`Ctrl+Alt+F2`): `sudo nft flush ruleset` removes every rule until the next reboot;
`sudo systemctl disable nftables` stops it from loading at boot.

**Verified on the Pi 2026-11-27:** a fresh SSH login by the name `kiosk.local` after loading; kiosk path through the
proxy (`200`); `curl https://example.com` times out (exit 28); DNS works; after a reboot the table is loaded, the clock
synchronises (NTP), the kiosk starts and the server log shows `[200]`. Not observed yet: a DHCP lease renewal after
hours (if the Pi ever loses its address, read `journalctl -u NetworkManager` and check that UDP 67/68 are not dropped).

## 10. Troubleshooting

| Symptom | Cause / fix |
|---|---|
| Black screen, Pi LED active | Cable in HDMI1 instead of HDMI0, or screen not powered. If the screen still says "no signal", force the mode: `sudo nano /boot/firmware/cmdline.txt`, append ` video=HDMI-A-1:1920x1080@60D` to the **end of the single existing line** (no new line), reboot. |
| Text login prompt stays, no browser | Auto-login off: `sudo raspi-config` → System Options → Boot / Auto Login → Console Autologin. Or the profile line is missing: `tail ~/.profile`. |
| "Connection problem" card in five languages right after boot | The server did not answer within 20 s; the page retries every 3 s and opens the kiosk by itself. `journalctl -t kiosk-browser -b` says "server not reachable after N s". Start the server, or check `KIOSK_URL`. |
| "This site can't be reached" | Server down or wrong `KIOSK_URL`. From the Pi: `curl -I <KIOSK_URL>`. Option A: PC asleep, `php -S` closed, or firewall rule missing. |
| Chromium shows a "blocked" page | `KIOSK_URL` host differs from the allowlisted one: re-run `install-kiosk.sh`. |
| Connection card on every screen, server log shows `[401]` for every API call | The server's `KIOSK_SECRET_HASH` does not match the Pi's secret (re-run `sudo bash ./pi/install-proxy.sh`: it prints the hash again), or the browser bypasses the proxy (`KIOSK_URL` is not `http://localhost/...`). |
| Server log shows `[403]` for every API call | `ALLOWED_ORIGINS` in the server's `db.env` must contain `http://localhost` (the proxy's origin). |
| `ss -ltn \| grep ':80 '` shows `0.0.0.0:80` | nginx runs with stale settings: `sudo systemctl restart nginx`; it must show only `127.0.0.1:80`. |
| Touch is offset / mirrored | The touch rule did not match. `sudo libinput list-devices` → find the device with `Capabilities: touch`, compare its `Device:` name with `deviceName` in `~/.config/labwc/rc.xml`. Re-run `install-kiosk.sh` with the touch cable connected. |
| Touch does nothing | Touch cable in a power-only port of the screen, or a charge-only USB cable. `sudo libinput list-devices` must list a touch device. |
| Fonts look different from the PC | The font files (`main/fonts/*.woff2`, loaded by `main/css/fonts.css`) were not served: check that they answer 200 and that the pages carry the new `fonts.css` link. Fonts are self-hosted since 2026-11-26 (item 11); no Google host is involved. |
| Mouse pointer visible in the middle | Transparent cursor theme not installed (warning during install). Cosmetic. |
| Random reboots, lightning icon | Power supply too weak: official 5.1 V / 3 A. |

## 11. Power-cut protection (read-only system)

**The problem.** An SD card is damaged when power drops while the Pi is *writing* to it: the file system is
left half-updated and the Pi may no longer boot. A kiosk at a camp site will lose power at some point, so the
setup must survive it. Protection has three layers.

**Layer 1 — little to write (already in place).** With Option A or IIS the Pi stores nothing of value: the
database and the code are on the server. Chromium keeps its profile in `/tmp` (RAM) and the launcher wipes it
at every start. Logs and system files are the only things still written to the card.

**Layer 2 — overlay file system (do this last).** The card is mounted read-only; every change the system makes
while running is kept in RAM and discarded at reboot. A power cut then finds nothing in progress on the card,
so there is nothing to corrupt, and every boot starts from the exact state you tested. The boot partition
(the FAT part, the most fragile) can be write-protected as well.

Enable it only after the acceptance checks (section 8) pass and `kiosk.conf` is final:

1. `sudo raspi-config`
2. *Performance Options* → *Overlay File System*
3. *Would you like the overlay file system to be enabled?* → **Yes**
4. *Would you like the boot partition to be write-protected?* → **Yes**
5. *Finish* → reboot: `sudo reboot`

(Menu wording can differ slightly between versions; the options are the same.)

Verify after the reboot:

```bash
findmnt -no FSTYPE /
```

Expected: `overlay`. Then test it for real:

```bash
touch ~/overlay-test && ls ~/overlay-test
```

```bash
sudo reboot
```

After the reboot `ls ~/overlay-test` must say "No such file": the write lived in RAM only.
Finally pull the Pi's power plug 3 times while the kiosk shows a screen. Each time, after power returns, the
language screen must appear without help.

**Maintenance mode — to change anything.** With the overlay on, *every* change is lost at the next reboot:
edits to `kiosk.conf`, `git pull`, `apt upgrade`, new passwords. To make a lasting change:

1. `sudo raspi-config` → *Performance Options* → *Overlay File System* → **disable** the overlay (and the
   boot-partition protection) → reboot.
2. Make the change (section 9 commands), then `sudo shutdown -h now` or `sudo reboot`.
3. Re-enable the overlay as above and reboot.

**What changes with the overlay on:**

- Logs (`journalctl`) are lost at every reboot. For a fault investigation, read them *before* rebooting.
- RAM holds all writes. Nothing here writes much, but `df -h /` shows the RAM-backed size; if it nears 100 %
  something is writing continuously and must be found.
- The clock and time zone are unaffected.

**As done on a real Pi, with the firewall on.** Three things differ from the plain menu route:

1. `raspi-config` writes `overlayroot=tmpfs` into `/boot/firmware/cmdline.txt` and then tries to `apt install overlayroot`.
   The firewall (section 9) blocks the ports `apt` needs, so the install FAILED silently: the Pi booted with the option
   but `/` stayed `ext4` and `sudo lsinitramfs /boot/firmware/initramfs8 | grep -i overlay` printed nothing, while
   `raspi-config nonint get_overlay_now` still said `0` (it only reads the kernel option). **The real test is
   `findmnt -no FSTYPE /` = `overlay`.** Fix: open maintenance mode (section 9), `sudo apt install -y overlayroot` (it
   rebuilds the boot image), `sudo systemctl restart nftables`, check that `lsinitramfs` now lists
   `scripts/init-bottom/overlayroot`, reboot. Do the `apt install` BEFORE the menu next time.
2. The write-protection of the boot partition was not applied either (it stayed `rw`). With the overlay on, a normal
   edit of `/etc/fstab` lands in RAM, so it was done in the real disk underneath with `overlayroot-chroot`:

```bash
sudo overlayroot-chroot cp /etc/fstab /etc/fstab.before-bootro
```

```bash
sudo overlayroot-chroot sed -i '/\/boot\/firmware/ s/defaults/defaults,ro/' /etc/fstab
```

3. Verified result: `findmnt -no FSTYPE /` = `overlay` (`overlayroot`, 1.4 GB RAM-backed, lower layer
   `/dev/mmcblk0p2` mounted `ro` at `/media/root-ro`), `findmnt -no FSTYPE,OPTIONS /boot/firmware` = `vfat ro,...`, the
   firewall loads at boot, a test file created in `~` was gone after a reboot, the kiosk starts.

**Changing something while the overlay is on (verified for editing files):** `sudo overlayroot-chroot <command>`
runs one command in the REAL root filesystem underneath (writable for that command), so the change persists, for example
`sudo overlayroot-chroot nano /etc/selfcheckout/kiosk.conf`. For anything that needs the network (`apt`) or the boot
partition: open the firewall's maintenance rule (section 9), `sudo mount -o remount,rw /boot/firmware`, and turn the
overlay off by removing the word `overlayroot=tmpfs` from the one line of `/boot/firmware/cmdline.txt` (it is the FIRST word of the
line, written there by `raspi-config`; `sudo sed -i 's/overlayroot=tmpfs *//' /boot/firmware/cmdline.txt`; check with
`tr ' ' '\n' < /boot/firmware/cmdline.txt | grep -c overlay`, expected `0`), reboot, make the change, then put it back
(`sudo mount -o remount,rw /boot/firmware`, `sudo sed -i '1 s/^/overlayroot=tmpfs /' /boot/firmware/cmdline.txt`) and reboot.
Do the NEXT `apt full-upgrade` this way: a kernel update rebuilds the boot image on the boot partition.

**Layer 3 — hardware.**

- Official 5.1 V / 3 A power supply: a weak one browns out the Pi, which looks like a power cut.
- Branded A1/A2 card: counterfeit and cheap cards corrupt far more often.
- Heat sink (planned), and a case that keeps the card slot accessible.
- Optional: a small UPS HAT (battery or supercapacitor with a shutdown signal) turns a cut into a clean
  shutdown. Worth it only if outages are frequent.

Not yet run on the physical Pi: these steps follow the Raspberry Pi documentation and were not exercised on
your hardware. The 3 plug-pull test above is the acceptance test.

## 12. Network safety: Pi and server only (OPEN QUESTION)

**Goal.** The only communication that may exist is *Pi (Chromium) ↔ your server code* (`main/` pages and
`app/api/*`). No other device may call the API, and the Pi may talk to nothing else. Today the API is
unauthenticated (safetyInstructions item 1), so network rules are the only barrier. The server also
controls a physical barrier through Shelly, which is why this matters.

**Layers available** (they stack; none is mandatory by itself):

| # | Layer | Protects against | Cost / catch |
|---|---|---|---|
| 1 | **Pi: browser allowlist** (done: `chromium-policy.json`) | Guest browsing elsewhere from the touch screen | None. Allows only the kiosk origin and the local waiting page (Google Fonts removed 2026-11-26, item 11; re-run `install-kiosk.sh` on the Pi to apply) |
| 2 | **Pi: firewall** (nftables, **done 2026-11-27**, section 9): allow only SSH from private networks in, and DHCP, DNS, NTP, mDNS and the server out; drop the rest | Malware or a mistake on the Pi reaching other hosts; other devices probing the Pi | A few rules; `apt` updates need the temporary maintenance rule |
| 3 | **Server: accept only the Pi's IP** (Windows Firewall `RemoteAddress`, or IIS *IP Address and Domain Restrictions*) | Any other device calling the API | Needs a fixed Pi IP (DHCP reservation). An IP can be forged by someone on the same network segment, so alone it is weak |
| 4 | **HTTPS** (TLS) between Pi and server | Reading or changing traffic in transit | Needs a certificate (public domain, or an internal CA installed on the Pi) |
| 5 | **Pi identity**: (a) device secret header (item 1), injected by a small local proxy on the Pi because Chromium cannot add custom headers itself; or (b) **mutual TLS**, a client certificate that only your Pi holds, selected by the `AutoSelectCertificateForUrls` policy and required by IIS | Anyone who copies the Pi's IP or reaches the server by another path | More setup; the secret or certificate lives on the Pi's card (protect the case, rotate if lost) |
| 6 | **Private path**: VPN tunnel (WireGuard or similar) or a separate VLAN/network, with the server listening only on that interface | Everything on the shared network, including guests on the camp Wi-Fi | Most moving parts; one more thing to keep running |
| 7 | **Pi hardening**: SSH key-only login (**done 2026-11-26**, section 9) or SSH disabled once finished; no inbound ports besides SSH from your PC | Remote takeover of the Pi | Disabling SSH makes later maintenance need a keyboard |

**What decides the answer** (to be answered together):

1. Where will the real server run: on the same LAN as the kiosk, or on the internet (hosting)?
2. Can guests or staff devices reach the network the Pi is on (shared Wi-Fi), or is it a separate wire?
3. Can the Pi get a fixed IP, and is it acceptable to install a certificate on it?
4. How much maintenance can you take on (certificate renewal, VPN, overlay file system disabling for changes)?
5. What is the worst realistic abuse: reading guest data, or opening the barrier without a checkout?

**Candidate combinations:**

- **A. Minimal:** layers 1 + 3 (+ 7). Easy, fits a closed wired LAN.
- **B. Standard:** A + 4 (HTTPS). Fits a server reached over the internet.
- **C. Strong:** B + 5 (device secret or mutual TLS). Closes the "forged IP" hole.
- **D. Isolated:** layers 1 + 2 + 6 + 4. The API is unreachable except through the tunnel.

**DECIDED (2026-11-24), inquiry answers:** server on the internet (hosting); the Pi is on a staff-only
Wi-Fi; worst abuse = reading guest data (guessing plate + key) and opening the barrier for free, data
reading being the more serious; certificate/maintenance appetite left open, resolved as below.

**Decision: do not depend on the camp's public IP.** The server sees only the camp router's public IP,
shared by every staff device and changeable by the provider, so an IP allowlist cannot identify the Pi and
could lock the kiosk out. The protection is:

1. **HTTPS** with a public certificate on the server or hosting (renews itself; nothing to install on the Pi).
2. **Device secret** (layer 5a): a long random value stored on the Pi and added as the `X-Kiosk-Key` header
   to every API request by a small local nginx on the Pi (Chromium cannot add headers itself; `pi/install-proxy.sh`,
   Option C in section 6). The server accepts only requests that carry it (safetyInstructions item 1). Replace it on the server and the Pi if
   the Pi is lost.
3. Server-side **rate limiting** (item 2), **one-time checkout token** (item 4), data minimisation (item 7).
4. Pi: browser allowlist (done), firewall (layer 2, done 2026-11-27), SSH key-only login (layer 7, done 2026-11-26).

**When the real HTTPS server goes live:** set `KIOSK_URL=https://<domain>/...` in `kiosk.conf` and re-run
`sudo ./pi/install-kiosk.sh`, because the Chromium allowlist is scheme + host + port specific and would
otherwise block the HTTPS origin even after the host's redirect.

An IP allowlist at the server stays optional (only if the provider gives a static IP). Mutual TLS is the
upgrade if the hosting can require client certificates. The camp's internet link is now a dependency:
when it drops, the kiosk shows the connection card and reception uses the manual barrier override (item 13).

**Production host:** `https://kiosk.example.com/SelfCheckout` (Windows hosting, IIS), called only by
the Pi. No CORS headers are sent (same-origin only).

**Decided 2026-11-27: no remote access.** SSH works from the camp network only (the firewall accepts SSH from private
address ranges only); the owner declined an overlay VPN for simplicity. Background kept for reference: remote SSH access
to the Pi from outside the camp. Windows hosting cannot run WireGuard or
receive a reverse SSH tunnel, so only an overlay VPN (Tailscale) remains; port forwarding is NOT
recommended. Needs the owner's decision on whether remote access is wanted at all. Key-only SSH is already in place
(section 9) and covers access from the camp network.

## 13. Status and open items

Done and verified on a physical Pi: kiosk install, rotation and touch, waiting page, connection monitor, self-hosted fonts,
key-only SSH (section 9), local proxy with the device secret, local copy of the pages and retries (Option C), firewall
(section 9), read-only overlay with a read-only boot partition and the full maintenance cycle (section 11), repeated hard
power cuts, and a live checkout against a hosted server with a real barrier pulse.

Open or recommended before real guests:
- Place the Pi in its final spot (close to the router) and re-measure the Wi-Fi (`ping -c 10 -i 0.5 <router>`).
- Harden the barrier controller itself: a Shelly device can broadcast its own access point, which needs no password by
  default. Switch the access point off once the device is on the site Wi-Fi, set a device password, then re-scan
  (`nmcli device wifi list`) to confirm the device's network is gone.
- On-site acceptance with the barrier installer (closing time against the "30 s" text, obstacle behaviour, manual override
  for reception).
- A tested restore of the database backup; a backup of the SSH private key on a USB stick.
- `main/css/checkout.css` refers to two images that do not exist (`tree-left.svg`, `tree-right.svg`): two harmless 404s.
