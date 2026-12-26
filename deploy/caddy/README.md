# Caddy + PHP-FPM

Caddy + PHP-FPM is supported; Apache with `.htaccess` and Nginx with
`deploy/nginx/micro-cms.nginx` are also supported. Your Caddy site block owns
the host, TLS, `root`, access logs and reloads. This directory supplies the
request contract imported into the site block.

## Interface

| Value | Owner | Meaning |
| --- | --- | --- |
| `root` | site block | The site directory, e.g. `/srv/micro-cms/current` |
| `PHP_FPM_SOCKET` | Caddy environment | Full socket path, e.g. `/run/php/php8.3-fpm.sock` |

Set `PHP_FPM_SOCKET` in the Caddy service environment, not in the site file.
The fragment uses `unix/{$PHP_FPM_SOCKET}`, which produces the usual
`unix//run/php/...` address for an absolute socket path.

Example site block:

```caddyfile
example.com {
    root * /srv/micro-cms/current
    import /etc/caddy/micro-cms.caddy
}
```

If `current` is a symlink, the fragment's `resolve_root_symlink` makes PHP-FPM
resolve the symlink target. Swap the symlink before a reload; the CMS never
reloads Caddy or PHP-FPM.

## PHP-FPM contract

* Caddy's user must be in the FPM socket's group (or use a socket both can read).
* Set `UMask = 0002` in the FPM pool. The site's `storage/` and its
  `cache/`, `sessions/`, `media/`, `logs/` and `imports/` directories are setgid
  (for example `2775`) with the site group. The installer chmods the
  database to `0664`; Health reports the database, WAL and SHM group-write
  state, and the journal mode.
* The fragment sets `env HTTPS on`. The CMS therefore issues `Secure` session
  cookies and `https` canonical URLs. Do not terminate TLS somewhere else
  without arranging an equivalent HTTPS signal.
* `REMOTE_ADDR` is passed by Caddy from the client. The CMS's throttling and
  analytics use it; do not replace it with a header from an untrusted proxy.
* If OPcache has `validate_timestamps=0`, reload FPM after changing
  `config.php`. The CMS cannot make FPM see a new config otherwise.
* The SSO POST token is in the body; keep form/response bodies and `/admin/sso`
  query strings out of access logs.

## Validate

`site.caddy` is a fragment, so validate a complete test Caddyfile that imports
it:

```bash
PHP_FPM_SOCKET=/run/php/php8.3-fpm.sock
export PHP_FPM_SOCKET

cat >/tmp/micro-cms-Caddyfile <<'EOF'
{
    admin off
}
:8080 {
    root * /tmp/micro-cms-site
    import /path/to/deploy/caddy/site.caddy
}
EOF

caddy validate --config /tmp/micro-cms-Caddyfile
```

The import path is your installed copy. `caddy fmt --diff` can format the
complete test file.

## Manual matrix

Use a site with the theme demo (or another published home page). `BASE` is the
site's HTTPS origin.

```bash
BASE=https://example.com
for p in \
    / /admin/login /core/bootstrap/setup.php /storage/ \
    /config.php /bin/install.php /deploy/caddy/site.caddy \
    /.git/config /theme/assets/style.css /admin/assets/style.css \
    /theme/assets/missing.css /unknown-path; do
    printf '%-36s ' "$p"
    curl -sS -o /dev/null -w '%{http_code}\n' "$BASE$p"
done
```

Expected:

| Path | Expected |
| --- | --- |
| `/` | 200 |
| `/admin/login` | 200 |
| `/core/...`, `/storage/...` | 404 |
| `/config.php`, `/config.example.php` | 404 |
| `/bin/install.php`, `/deploy/caddy/site.caddy` | 404 |
| `/.git/config`, other dotfiles | 404 |
| `.php` under `theme/assets/` or `admin/assets/` | 404 |
| `/theme/assets/...`, `/admin/assets/...` | 200 |
| `/theme/assets/` (directory) | not a listing (404/403) |
| unknown path | reaches PHP; the CMS usually answers 404 |

`/admin/sso` is POST-only. A GET must reach PHP and return the handler's 404,
not a Caddy 404:

```bash
curl -sS -o /dev/null -w '%{http_code}\n' "$BASE/admin/sso"
```

A valid POST returns 302 to the dashboard; a wrong HMAC returns 400/403. Put the
token in the request body, never the URL.

## Apache parity

Apache uses `/.htaccess`, not this fragment. Its blocked paths return 403
instead of 404; assets and PHP routing must match. `/.well-known/` is allowed
for Certbot on Apache. The same matrix applies, with 403 for the blocked rows;
if Apache is not available in the development environment, run it as a
deployment check.
`tests/router.php` mirrors the Apache, Caddy and Nginx contracts for `php -S`.
Nginx uses `deploy/nginx/micro-cms.nginx` and answers blocked paths with 404.
