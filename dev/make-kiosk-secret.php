<?php
/**
 * Generates a kiosk device secret and the line the server needs.
 *
 *   php dev/make-kiosk-secret.php
 *
 * Prints TWO things:
 *   1. the SECRET (64 hex characters = 256 random bits). It goes ONLY on the Pi
 *      (a root-only file read by the local nginx). Never in the repo, never in
 *      chat, never in db.env.
 *   2. the line KIOSK_SECRET_HASH=... for db.env on the server. It is the
 *      SHA-256 hash of the secret: useless to an attacker on its own.
 *
 * random_bytes() uses the operating system's cryptographically secure
 * generator; unlike rand() or mt_rand() its output cannot be predicted.
 */
declare(strict_types=1);

$secret = bin2hex(random_bytes(32));

echo "SECRET (for the Pi only, keep it private):\n  $secret\n\n";
echo "Add this line to db.env on the server:\n  KIOSK_SECRET_HASH=" . hash('sha256', $secret) . "\n";
