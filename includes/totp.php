<?php
/**
 * Dependency-free TOTP (RFC 6238 / RFC 4226) implementation for staff-
 * account two-factor authentication (migration_tier9.sql,
 * users.totp_secret/totp_enabled, 2fa_setup.php, auth/verify_2fa.php).
 *
 * No Composer package, no external service call -- just PHP's built-in
 * hash_hmac(), consistent with this app's existing preference for
 * dependency-free implementations where the algorithm is small and
 * well-specified (see includes/report_card_render.php's print-CSS-instead-
 * of-a-PDF-library rationale for the same reasoning applied elsewhere).
 * Compatible with any standard authenticator app (Google Authenticator,
 * Authy, 1Password, etc.) since it's the same RFC those apps implement.
 *
 * No QR code is generated (that would need either an external image-
 * generation API call -- a privacy/dependency tradeoff this app avoids on
 * principle -- or a from-scratch QR encoder, unrealistic scope for this
 * feature). Every authenticator app supports typing the secret in
 * manually instead of scanning a code, which is what 2fa_setup.php offers.
 */

/** RFC 4648 base32 alphabet used by every authenticator app. */
const TOTP_BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function totp_base32_encode(string $data): string {
    $bits = '';
    for ($i = 0; $i < strlen($data); $i++) {
        $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
    }
    // Pad to a multiple of 5 bits so the final chunk still maps to a char.
    $remainder = strlen($bits) % 5;
    if ($remainder !== 0) {
        $bits .= str_repeat('0', 5 - $remainder);
    }
    $encoded = '';
    for ($i = 0; $i < strlen($bits); $i += 5) {
        $encoded .= TOTP_BASE32_ALPHABET[bindec(substr($bits, $i, 5))];
    }
    return $encoded;
}

function totp_base32_decode(string $b32): string {
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    for ($i = 0; $i < strlen($b32); $i++) {
        $val = strpos(TOTP_BASE32_ALPHABET, $b32[$i]);
        if ($val === false) {
            continue;
        }
        $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
    }
    $bytes = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
        $bytes .= chr(bindec(substr($bits, $i, 8)));
    }
    return $bytes;
}

/** A fresh random secret for a new 2FA enrollment (16-char base32, 80 bits). */
function totp_generate_secret(): string {
    return totp_base32_encode(random_bytes(10));
}

/** The current (or an offset) 6-digit TOTP code for a base32 secret. */
function totp_code(string $base32Secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string {
    $timestamp = $timestamp ?? time();
    $counter = intdiv($timestamp, $period);
    $binaryCounter = pack('J', $counter); // 8-byte big-endian unsigned counter
    $key = totp_base32_decode($base32Secret);
    $hash = hash_hmac('sha1', $binaryCounter, $key, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
    $truncated =
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF);
    $otp = $truncated % (10 ** $digits);
    return str_pad((string) $otp, $digits, '0', STR_PAD_LEFT);
}

/**
 * Verify a user-entered code against a secret, tolerating +/- $window
 * time-steps (default 1 = +/-30s) of clock drift between server and phone.
 */
function totp_verify(string $base32Secret, string $userCode, int $window = 1, int $period = 30): bool {
    $userCode = preg_replace('/\s+/', '', $userCode);
    if ($userCode === '' || !ctype_digit($userCode)) {
        return false;
    }
    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(totp_code($base32Secret, $now + ($i * $period), $period), $userCode)) {
            return true;
        }
    }
    return false;
}

/**
 * The otpauth:// URI an authenticator app would scan from a QR code. Not
 * rendered as an actual QR image here (see file docblock) -- kept around
 * in case a future pass adds client-side QR rendering (a JS QR library
 * loaded from the same CDN pattern as Chart.js would be the lowest-risk
 * way to do that, without any server-side dependency or external call).
 */
function totp_provisioning_uri(string $base32Secret, string $accountName, string $issuer = 'AES'): string {
    $label = rawurlencode($issuer) . ':' . rawurlencode($accountName);
    return 'otpauth://totp/' . $label . '?secret=' . $base32Secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}
