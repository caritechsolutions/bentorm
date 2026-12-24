#!/usr/bin/env bash
# Shows WHICH Google API keys this server is set up with, by their last 4 characters only, so they can be
# matched against the list in Google Cloud without the keys being shown. Read-only.
# Usage:  curl -fsSL <raw url> | sudo bash
set -u
ENV_FILE="${INSTALL_DIR:-/opt/bentorm}/backend/.env"
echo "===== GOOGLEKEYS start ====="
if [ ! -r "$ENV_FILE" ]; then echo "cannot read $ENV_FILE"; echo "===== GOOGLEKEYS end ====="; exit 0; fi
found=0
while IFS= read -r line; do
  name="${line%%=*}"; val="${line#*=}"
  val="${val%%#*}"; val="$(printf '%s' "$val" | tr -d " \"'\r\t")"
  found=1
  if [ -z "$val" ]; then echo "$name: (not set)"
  elif [ "${#val}" -lt 20 ]; then echo "$name: set, but too short to be a Google key (${#val} characters)"
  else echo "$name: ends in ${val: -4}  (${#val} characters)"; fi
done < <(grep -E '^[A-Z0-9_]*(GOOGLE|MAPS|FIREBASE|FCM)[A-Z0-9_]*(KEY|TOKEN)[A-Z0-9_]*=' "$ENV_FILE")
[ "$found" = 1 ] || echo "no Google key settings found in the server settings file"
echo "===== GOOGLEKEYS end ====="
