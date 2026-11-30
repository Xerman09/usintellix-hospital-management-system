<?php

namespace App\Core;

class Cors
{
    /**
     * Cross-origin access is granted only to origins this deployment trusts.
     *
     * This used to echo back whatever Origin the request carried, together with
     * Access-Control-Allow-Credentials: true. With the session cookie set to
     * SameSite=None, that let ANY web page a signed-in member of staff happened
     * to open read the API as them (patient lists, prescriptions) and write to
     * it. An origin is trusted when it is:
     *
     *   - the API's own origin (the HMS frontend is served from the same host,
     *     and browsers still send Origin on same-origin POSTs);
     *   - the origin of APP_URL;
     *   - listed in CORS_ALLOWED_ORIGINS (comma-separated, exact origins);
     *   - in development only (APP_ENV local/development): a localhost or
     *     private-LAN origin on any port, for Expo web and other dev servers.
     *
     * Any other origin gets no Access-Control-Allow-* headers at all, so the
     * browser refuses to hand it the response. Native clients (the tablet, the
     * patient app) send no Origin and are unaffected.
     */
    public static function handle(): void
    {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? trim((string) $_SERVER['HTTP_ORIGIN']) : '';

        if ($origin !== '' && self::isAllowed($origin)) {
            header("Access-Control-Allow-Origin: $origin");
            header("Access-Control-Allow-Credentials: true");
            header("Vary: Origin");

            // X-Display-Key: the TV displays' device key (module 9).
            // X-Client-Channel: which client is calling (the pharmacy tablet
            // sends 'tablet' on every request; App\Core\Channel). Without it
            // here a browser build of the tablet failed every preflight.
            header("Access-Control-Allow-Headers: Content-Type, X-Display-Key, X-Client-Channel");

            header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
        }

        // HIPAA Technical Safeguards: Security Headers (§ 164.312(e)(1))
        header("X-Content-Type-Options: nosniff");
        header("X-Frame-Options: SAMEORIGIN");
        header("X-XSS-Protection: 1; mode=block");
        header("Referrer-Policy: strict-origin-when-cross-origin");
        header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
        header("Pragma: no-cache");


        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {

            http_response_code(200);

            exit;

        }
    }

    /** Is this Origin header one the API may answer with credentials? */
    public static function isAllowed(string $origin): bool
    {
        $origin = self::normalise($origin);
        if ($origin === null) {
            return false;
        }

        if ($origin === self::ownOrigin()) {
            return true;
        }

        $appUrl = self::normalise((string) Env::get('APP_URL', ''));
        if ($appUrl !== null && $origin === $appUrl) {
            return true;
        }

        foreach (explode(',', (string) Env::get('CORS_ALLOWED_ORIGINS', '')) as $listed) {
            $listed = self::normalise(trim($listed));
            if ($listed !== null && $origin === $listed) {
                return true;
            }
        }

        $env = strtolower((string) Env::get('APP_ENV', 'production'));
        if (in_array($env, ['local', 'development', 'dev'], true)) {
            $host = (string) parse_url($origin, PHP_URL_HOST);
            return self::isLocalHost($host);
        }

        return false;
    }

    /** scheme://host[:port], lower-cased, or null when it is not an http(s) origin. */
    private static function normalise(string $url): ?string
    {
        if ($url === '' || $url === 'null') {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme . '://' . $host . ($port ? ':' . $port : '');
    }

    /** The origin this request was addressed to. */
    private static function ownOrigin(): ?string
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') {
            return null;
        }

        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        return self::normalise(($https ? 'https' : 'http') . '://' . $host);
    }

    /** localhost, loopback, *.localhost / *.test / *.local, or a private LAN address. */
    private static function isLocalHost(string $host): bool
    {
        $h = strtolower(trim($host, '[]'));

        if ($h === 'localhost' || $h === '127.0.0.1' || $h === '::1') {
            return true;
        }

        if (preg_match('/\.(localhost|test|local)$/', $h)) {
            return true;
        }

        return (bool) preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $h);
    }
}
