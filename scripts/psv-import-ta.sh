#!/usr/bin/env bash
# Imports the Transport Authority's ZR and minibus routes (ta.gov.bb) as DRAFT PSV routes.
#
#   Check only (saves nothing):   curl -fsSL ".../scripts/psv-import-ta.sh?$(date +%s)" | sudo bash
#   Create drafts + draw lines:   curl -fsSL ".../scripts/psv-import-ta.sh?$(date +%s)" | sudo bash -s -- --draw
#
# Other options are passed on: --only=zr|minibus  --route=10  --limit=5  --fare=3.50  --redraw  --show
# Safe to run again: nothing is duplicated, and published routes or lines already drawn are left alone.
set -euo pipefail
cd "${INSTALL_DIR:-/opt/bentorm}/backend"
sudo -u www-data HOME=/tmp php artisan bentorm:psv-import-ta "$@"
