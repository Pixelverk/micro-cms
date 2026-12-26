# Nginx + PHP-FPM

Nginx + PHP-FPM is supported; Apache with `.htaccess` and Caddy with
`deploy/caddy/site.caddy` are also supported. Your Nginx server block owns
`listen`, TLS, `server_name`, `root`, access logs and reloads. This directory
supplies the request contract included inside that server block.

## Interface

| Value | Owner | Meaning |
| --- | --- | --- |
| `root` | server block | The site directory, e.g. `/srv/micro-cms/current` |
| `micro_cms_php` | `http` context upstream | PHP-FPM upstream used by the front controller |
| `fastcgi_params` | Nginx installation | The standard FastCGI parameter include |
| `/.well-known/` | server block | ACME/other host-owned dotfile paths, if needed |

The snippet uses `fastcgi_pass micro_cms_php;`. Define that upstream in the
`http` context and point it at your PHP-FPM socket, for example
`/run/php/php8.3-fpm.sock`. If your host already has an upstream, either reuse
its name or replace that one line in the snippet with a direct
`fastcgi_pass unix:/run/php/php8.3-fpm.sock;`.

## Example server block

```nginx
upstream micro_cms_php {
    server unix:/run/php/php8.3-fpm.sock;
}

server {
    listen 443 ssl;
    server_name example.com;
    root /srv/micro-cms/current;

    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;

    include /etc/nginx/snippets/micro-cms.nginx;
}
```

Copy `micro-cms.nginx` to `/etc/nginx/snippets/micro-cms.nginx` or adjust the
include path. The TLS lines are examples; use the certificate setup your host
already owns.

The snippet is the only PHP handler and the only catch-all `location /` that
the server block should define. If the server block already has a generic
`location ~ \.php$` or another `location /`, remove it or make sure it cannot
match CMS paths before including this contract.

## Nginx assumptions

* TLS is normally terminated at Nginx. The standard `fastcgi_params` passes
  `HTTPS $https`, so the CMS issues secure cookies and HTTPS URLs. If TLS
  terminates before Nginx, uncomment the `fastcgi_param HTTPS on;` line in the
  snippet's `location = /index.php` block.
* The asset locations are plain prefixes, deliberately **not** `^~`. That is
  what lets the PHP-under-assets regex run first and return 404.
* Only `theme/assets/`, `admin/assets/` and `/favicon.ico` are served directly.
  Every other path, including root files such as `VERSION`, goes through
  `index.php`.
* The snippet uses `$realpath_root` in `SCRIPT_FILENAME`, so a `current`
  symlink resolves to its target, mirroring Caddy's
  `resolve_root_symlink`. Swap the symlink and reload Nginx; the CMS never
  reloads Nginx itself.
* Dotfiles are blocked by the snippet. If you use Certbot HTTP-01, add a more
  specific prefix location in the server block; `^~` makes it win over the
  dotfile regex:

  ```nginx
  location ^~ /.well-known/acme-challenge/ {
      root /var/www/certbot;
  }
  ```

* Nginx's default `client_max_body_size` is 1 MB. Raise it to at least the
  PHP `upload_max_filesize` and `post_max_size` values if the site accepts
  media or form uploads.
* If long backup, update or export requests time out, raise
  `fastcgi_read_timeout` in the server block.
* `/admin/sso` is POST-only and the token travels in the body, never the URL.
  Keep request bodies out of access logs as defence in depth, and keep the
  `/admin/sso` query string out of logs if you log query strings.

## PHP-FPM contract

The PHP-FPM requirements are the same as for the Caddy deployment:

* The Nginx worker must be able to reach the PHP-FPM socket (usually through
  the socket's group). Nginx must be able to read the site files; the
  PHP-FPM user must be able to write `storage/` and the paths the CMS updates
  (including `config.php` during setup and updates).
* Set `UMask = 0002` in the FPM pool. The site's `storage/` and its `cache/`,
  `sessions/`, `media/`, `logs/` and `imports/` directories are setgid (for
  example `2775`) with the site group. The installer marks the database `0664`;
  Health reports the database, WAL and SHM group-write state and the journal
  mode.
* `REMOTE_ADDR` is passed to PHP by FastCGI. The CMS's throttling and analytics
  use it; do not replace it with a header from an untrusted proxy.
* If OPcache has `validate_timestamps=0`, reload FPM after changing
  `config.php`.

## Validate

After including the snippet in your real server block, check the complete
configuration and reload:

```bash
sudo nginx -t
sudo systemctl reload nginx
```

The CMS never reloads Nginx or PHP-FPM itself.

## Manual matrix

Use a site with the theme demo (or another published home page). `BASE` is the
site's HTTPS origin.

```bash
BASE=https://example.com
for p in \
    / /admin/login /core/bootstrap/setup.php /storage/ \
    /config.php /bin/install.php /deploy/nginx/micro-cms.nginx \
    /.git/config /theme/assets/style.css /admin/assets/style.css \
    /theme/assets/missing.css /unknown-path; do
    printf '%-40s ' "$p"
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
| `/bin/install.php`, `/deploy/nginx/micro-cms.nginx` | 404 |
| `/.git/config`, other dotfiles | 404 |
| `.php` under `theme/assets/` or `admin/assets/` | 404 |
| `/theme/assets/...`, `/admin/assets/...` | 200 |
| `/theme/assets/` (directory) | not a listing (403/404) |
| unknown path | reaches PHP; the CMS usually answers 404 |

`/admin/sso` is POST-only. A GET should reach PHP and get the handler's 404,
not be answered by a generic location block. A valid POST returns 302 to the
dashboard; a wrong HMAC returns 400/403. Put the token in the request body,
never the URL.

Apache answers blocked paths with 403; Caddy and this Nginx contract answer
with 404. Apache allows `/.well-known/` for Certbot; Caddy's TLS is configured
in its site block, and Nginx uses the host-level location shown above.
