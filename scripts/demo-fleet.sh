#!/usr/bin/env bash
# Makes (or resets) a demo fleet owner login with an approved fleet, for trying the fleet portal.
# Prints the sign-in address, email and a fresh password on this terminal only.
#
#   curl -fsSL ".../scripts/demo-fleet.sh?$(date +%s)" | sudo bash
#   Your own details:  ... | sudo bash -s -- --email=me@example.com --phone=2465550100 --fleet="Demo Vans"
set -euo pipefail
cd "${INSTALL_DIR:-/opt/bentorm}/backend"
sudo -u www-data HOME=/tmp php artisan bentorm:demo-fleet "$@"
