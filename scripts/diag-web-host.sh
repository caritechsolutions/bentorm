#!/usr/bin/env bash
# Read-only look at a web server before a new site is added to it: what serves pages here, which sites it
# already has and where their files live, what ports are open, and where a domain points today.
# It changes nothing.   Usage:  curl -fsSL <raw url> | sudo bash -s -- caritech.net
set -u
DOMAIN="${1:-caritech.net}"
have() { command -v "$1" >/dev/null 2>&1; }
sec() { printf '\n--- %s ---\n' "$1"; }

echo "===== WEBDIAG start ====="
sec "system"
( . /etc/os-release 2>/dev/null && echo "os: ${PRETTY_NAME:-unknown}" ) || echo "os: unknown"
echo "host: $(hostname)"
echo "addresses: $(hostname -I 2>/dev/null || echo unknown)"
echo "disk /: $(df -h / 2>/dev/null | awk 'NR==2{print $4" free of "$2}')"
[ -d /var/www ] && echo "disk /var/www: $(df -h /var/www | awk 'NR==2{print $4" free of "$2}')"

sec "web servers"
for s in nginx apache2 httpd caddy; do
  if have "$s"; then echo "$s: installed, $(systemctl is-active "$s" 2>/dev/null || echo 'state unknown')"; fi
done
have nginx && nginx -v 2>&1 | sed 's/^/  /'
have php && echo "php: $(php -r 'echo PHP_VERSION;' 2>/dev/null)"
ls /run/php/*.sock 2>/dev/null | sed 's/^/php-fpm socket: /'
if have docker; then
  echo "docker containers:"; docker ps --format '  {{.Names}}  [{{.Image}}]  {{.Ports}}' 2>/dev/null || echo "  (cannot list)"
fi

sec "listening ports (web)"
if have ss; then ss -ltnpH 2>/dev/null | awk '{print $4"  "$NF}' | grep -E ':(80|81|443|8080|8081|8082|8443)\b' | sed 's/users://' | sort -u; else echo "ss not found"; fi

sec "nginx sites (names, ports, folders only)"
if have nginx; then
  ls -1 /etc/nginx/sites-enabled /etc/nginx/conf.d 2>/dev/null | sed 's/^/  /'
  # Only these line kinds are printed, so no keys or passwords from the config can appear.
  nginx -T 2>/dev/null | grep -E '^\s*(# configuration file|server_name|listen|root|proxy_pass|fastcgi_pass)\b' | sed 's/^\s*/  /' | awk '!seen[$0]++' | head -150
else echo "  nginx not installed"; fi
if have apache2ctl; then echo "apache sites:"; apache2ctl -S 2>/dev/null | sed 's/^/  /' | head -40; fi

sec "site folders"
for d in /var/www /srv /opt; do [ -d "$d" ] && { echo "$d:"; ls -1 "$d" 2>/dev/null | head -30 | sed 's/^/  /'; }; done

sec "$DOMAIN today"
if have dig; then
  echo "A:   $(dig +short A "$DOMAIN" | tr '\n' ' ')"
  echo "www: $(dig +short A "www.$DOMAIN" | tr '\n' ' ')"
  echo "NS:  $(dig +short NS "$DOMAIN" | tr '\n' ' ')"
elif have getent; then echo "A: $(getent ahostsv4 "$DOMAIN" | awk '{print $1}' | sort -u | tr '\n' ' ')"; echo "(dig not installed, so no name-server lookup)"
else echo "no lookup tool found"; fi
echo "===== WEBDIAG end ====="
