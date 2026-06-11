<?php
/**
 * Standalone redirect page for pay.ipark-ksa.com short links.
 *
 * A visitor hits  https://pay.ipark-ksa.com/{code}
 * Apache (.htaccess) routes every unknown path here. We resolve {code} against
 * the .NET shortener, then forward the visitor to the real long URL.
 *
 * Why resolve server-side instead of redirecting the browser straight to the
 * shortener box:
 *   - keeps the visitor on HTTPS the whole time (the shortener only speaks HTTP)
 *   - never exposes the backend IP (185.44.66.76) in the browser
 *   - lets us show a branded "redirecting" / "not found" page
 *
 * Requires: PHP with cURL (standard on cPanel).
 */

declare(strict_types=1);

// ---- Config -----------------------------------------------------------------
const SHORTENER_BASE = 'https://api.ipark-ksa.com:4433'; // .NET UrlShortener (GET /{code} -> 302)
const ALLOWED_HOST_SUFFIX = 'ipark-ksa.com';       // only ever redirect within IPark
const RESOLVE_TIMEOUT = 5;                          // seconds, total
const RESOLVE_CONNECT_TIMEOUT = 3;                  // seconds, connect

// ---- Extract the code from the path ----------------------------------------
// "/4c93?foo=1" -> "4c93"
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$code = trim($path, '/');

// Root or a code that can't be one of ours: short-circuit to the not-found page.
if ($code === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $code)) {
    render_not_found();
    exit;
}

// ---- Ask the shortener to resolve the code (without following its redirect) -
$longUrl = resolve_code($code);

if ($longUrl !== null && is_allowed_target($longUrl)) {
    header('Location: ' . $longUrl, true, 302);
    render_redirecting($longUrl); // fallback for clients that ignore the header
    exit;
}

render_not_found();
exit;

// ---- Helpers ---------------------------------------------------------------

/**
 * Calls GET {SHORTENER_BASE}/{code} with redirect-following disabled and reads
 * the Location header (the long URL). Returns null on 404 / expiry / backend error.
 */
function resolve_code(string $code): ?string
{
    $ch = curl_init(SHORTENER_BASE . '/' . rawurlencode($code));
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,        // we want the 302, not its target
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => RESOLVE_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => RESOLVE_CONNECT_TIMEOUT,
        // Forward visitor context so the backend's click analytics stay meaningful.
        CURLOPT_HTTPHEADER     => [
            'User-Agent: '      . ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'Referer: '         . ($_SERVER['HTTP_REFERER'] ?? ''),
            'X-Forwarded-For: ' . ($_SERVER['REMOTE_ADDR'] ?? ''),
        ],
    ]);

    $resp   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($resp === false || $status < 300 || $status >= 400) {
        return null; // network error, 404, 410 (expired), etc.
    }

    if (preg_match('/^location:\s*(.+?)\s*$/im', $resp, $m)) {
        return $m[1];
    }
    return null;
}

/** Defense in depth: never let this page become an open redirect. */
function is_allowed_target(string $url): bool
{
    $host = parse_url($url, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return false;
    }
    $host = strtolower($host);
    return $host === ALLOWED_HOST_SUFFIX || str_ends_with($host, '.' . ALLOWED_HOST_SUFFIX);
}

function render_redirecting(string $url): void
{
    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    http_response_code(302);
    page(
        '<div class="spinner"></div>'
        . '<h1>Redirecting&hellip;</h1>'
        . '<p>Taking you to your IPark payment page.</p>'
        . '<p class="fallback">If nothing happens, <a href="' . $safeUrl . '">tap here</a>.</p>'
        . '<meta http-equiv="refresh" content="0;url=' . $safeUrl . '">'
    );
}

function render_not_found(): void
{
    http_response_code(404);
    page(
        '<div class="icon">&#9888;</div>'
        . '<h1>Link not found</h1>'
        . '<p>This short link is invalid or has expired.</p>'
        . '<p class="fallback"><a href="https://user.ipark-ksa.com">Go to IPark</a></p>'
    );
}

/** Shared branded shell. */
function page(string $inner): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
<!doctype html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>IPark</title>
<style>
  :root { --green:#124b1e; --teal:#097969; }
  * { box-sizing:border-box; }
  body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;
         font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
         background:linear-gradient(160deg,#f6faf7,#e9f3ec); color:#1c2b22; padding:24px; }
  .card { background:#fff; border-radius:18px; padding:40px 32px; max-width:420px; width:100%;
          text-align:center; box-shadow:0 12px 40px rgba(18,75,30,.12); }
  h1 { margin:18px 0 6px; font-size:22px; color:var(--green); }
  p { margin:6px 0; color:#46584d; font-size:15px; line-height:1.5; }
  .fallback { margin-top:18px; font-size:13px; }
  a { color:var(--teal); font-weight:600; text-decoration:none; }
  a:hover { text-decoration:underline; }
  .icon { font-size:44px; line-height:1; }
  .spinner { width:46px; height:46px; margin:0 auto; border-radius:50%;
             border:4px solid #d8ebdd; border-top-color:var(--teal); animation:spin .8s linear infinite; }
  @keyframes spin { to { transform:rotate(360deg); } }
</style>
</head>
<body>
  <div class="card">{$inner}</div>
</body>
</html>
HTML;
}
