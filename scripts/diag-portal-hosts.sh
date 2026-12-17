#!/usr/bin/env bash
# Read-only check of which hostname opens which portal (admin, fleet, store). Changes nothing.
#   curl -fsSL ".../scripts/diag-portal-hosts.sh?$(date +%s)" | sudo bash
set -uo pipefail
DIR="${BENTORM_DIR:-/opt/bentorm}"; ENV_FILE="$DIR/backend/.env"
val() { grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d '"'; }
hop() { # hop <label> <curl args...>: status and where it sends you
  local label="$1"; shift
  local out; out=$(curl -s -o /dev/null -m 10 -w '%{http_code} %{redirect_url}' "$@" 2>/dev/null) || out="failed"
  printf '  %-58s %s\n' "$label" "$out"
}
echo "PORTALDIAG-BEGIN"
echo "version: $(git -C "$DIR" rev-parse --short HEAD 2>/dev/null)"
echo ".env:"
for k in APP_URL ADMIN_HOST FLEET_HOST STORE_HOST SUPPORT_HOST; do printf '  %-13s %s\n' "$k" "$(val $k)"; done
echo "what the app is using (cached config):"
( cd "$DIR/backend" && sudo -u www-data HOME=/tmp php artisan tinker --execute='foreach (["admin_host","fleet_host","store_host","support_host"] as $k) { echo "  ".str_pad($k,13)." ".var_export(config("bentorm.".$k), true)."\n"; } echo "  app.url       ".config("app.url")."\n";' 2>&1 | grep -v '^$' )
A=$(val ADMIN_HOST); F=$(val FLEET_HOST)
echo "asking the app directly (port 8082), as each hostname:"
for h in "$F" "$A"; do
  [ -n "$h" ] || continue
  for p in / /fleet /fleet/login /admin/login; do hop "Host $h  $p" -H "Host: $h" -H "X-Forwarded-Proto: https" "http://127.0.0.1:8082$p"; done
done
echo "through the public address (what a browser gets):"
for u in "https://$F/" "https://$F/fleet" "https://$F/fleet/login" "https://$A/fleet/login"; do
  case "$u" in https:///*) continue;; esac
  hop "$u" "$u"
done
echo "PORTALDIAG-END"
