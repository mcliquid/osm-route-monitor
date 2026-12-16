<?php

declare(strict_types=1);

/**
 * Creates a password hash for config/config.php (auth.password_hash). Run locally only.
 *
 * Usage: php tools/hash_password.php
 *        (the password is read from standard input; it never appears in the shell history)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

fwrite(STDERR, 'Passwort eingeben (Eingabe wird angezeigt) und mit Enter bestätigen: ');
$password = fgets(STDIN);
if ($password === false) {
    fwrite(STDERR, "Keine Eingabe.\n");
    exit(1);
}
$password = rtrim($password, "\r\n");
if (strlen($password) < 12) {
    fwrite(STDERR, "Das Passwort muss mindestens 12 Zeichen lang sein.\n");
    exit(1);
}

echo password_hash($password, PASSWORD_DEFAULT), "\n";
