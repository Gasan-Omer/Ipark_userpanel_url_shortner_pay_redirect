# IPark Pay Redirect

A lightweight redirect front-end for IPark short links. It lives on the
`pay.ipark-ksa.com` cPanel account and forwards short URLs of the form
`https://pay.ipark-ksa.com/{code}` to their real long URL.

## What it does

IPark short links look like `https://pay.ipark-ksa.com/4c93`. The actual
URL-shortener (a separate .NET service) resolves a code to its long URL and
issues the redirect, but it only speaks HTTP and shouldn't be exposed directly
to visitors.

This project is the public-facing layer on `pay.ipark-ksa.com`. For each incoming
short link it:

1. Extracts the `{code}` from the path.
2. Asks the shortener backend to resolve it (server-side, without following the
   backend's redirect).
3. Reads the resulting long URL and **302-redirects the visitor** to it.
4. Shows a branded "Redirecting…" page as a fallback, or a "Link not found" page
   if the code is invalid/expired.

Doing the lookup server-side means the visitor stays on **HTTPS** the whole time
and the backend's IP is never exposed in the browser.

```
visitor → https://pay.ipark-ksa.com/4c93
        → .htaccess routes the request to redirect.php
        → redirect.php calls the shortener backend (no redirect follow)
        → reads the long URL from the Location header
        → 302s the visitor to the IPark payment page
```

## Tech / language

- **PHP** (with the cURL extension) — the redirect handler.
- **Apache `.htaccess`** (mod_rewrite) — routes all short-link paths to the handler.
- No framework, no build step, no database. Just two files to upload.

Designed for standard **cPanel** hosting (Apache + PHP), which is what
`pay.ipark-ksa.com` runs on.

## Project structure

```
.
├── redirect.php   # resolves {code} → long URL and issues the 302 + branded pages
├── .htaccess      # routes /{code} to redirect.php, protects /.well-known/, etc.
└── README.md
```

## Requirements

- Apache with `mod_rewrite` and `AllowOverride All` (cPanel default).
- PHP with the **cURL** extension enabled (cPanel default).
- The hosting server must be able to reach the shortener backend outbound.
- DNS for `pay.ipark-ksa.com` pointing at the hosting server, with a valid SSL
  cert (AutoSSL). The `.htaccess` already excludes `/.well-known/` so cert
  renewals keep working.

## Configuration

Edit the constants at the top of `redirect.php`:

| Constant              | Description                                                        |
|-----------------------|-------------------------------------------------------------------|
| `SHORTENER_BASE`      | Base URL of the .NET shortener backend, e.g. `http://HOST:PORT`.  |
| `ALLOWED_HOST_SUFFIX` | Only redirect to hosts under this domain (`ipark-ksa.com`).        |
| `RESOLVE_TIMEOUT`     | Total seconds to wait for the backend (default `5`).              |
| `RESOLVE_CONNECT_TIMEOUT` | Connect timeout in seconds (default `3`).                     |

> **Set `SHORTENER_BASE` to the final backend address before deploying.**

## Installation / deploy

1. Upload `redirect.php` and `.htaccess` into the doc root (`public_html`) of the
   `pay.ipark-ksa.com` cPanel account.
2. Confirm PHP (with cURL) is enabled on the account.
3. Confirm `AllowOverride All` is set so the `.htaccess` rewrites apply (cPanel default).
4. Test:
   - `https://pay.ipark-ksa.com/<a real code>` → lands on the IPark payment page.
   - `https://pay.ipark-ksa.com/doesnotexist` → branded "Link not found".

## Notes

- **Open-redirect protection:** `is_allowed_target()` only forwards to
  `*.ipark-ksa.com`, so the page can't be abused to redirect elsewhere.
- **Click analytics:** the backend reads the client IP from the TCP connection,
  so by default clicks show this server's IP. The handler forwards
  `User-Agent` / `Referer` / `X-Forwarded-For`; enable ForwardedHeaders on the
  .NET backend if you want true visitor IPs.

## Simpler alternative (no PHP)

If you'd rather not run PHP, replace both files with a single `.htaccess` that
302s straight to the backend. This is simpler but exposes the backend IP and adds
one HTTP hop:

```apache
RewriteEngine On
RewriteRule ^\.well-known/ - [L]
RewriteRule ^([A-Za-z0-9_-]{1,64})$ http://HOST:PORT/$1 [R=302,L]
```
