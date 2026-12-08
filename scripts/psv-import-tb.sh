#!/usr/bin/env bash
# Imports the Transport Board's bus routes (number, direction, line, stops, timetable) from its public route map.
# Route information only: no vehicle positions are read.
#
#   Check only (saves nothing):   curl -fsSL ".../scripts/psv-import-tb.sh?$(date +%s)" | sudo bash
#   Create and publish:           curl -fsSL ".../scripts/psv-import-tb.sh?$(date +%s)" | sudo bash -s -- --publish --fare=3.50
#
# Other options are passed on: --save (drafts only)  --refresh (update routes imported before)  --schools  --route=27  --limit=5
set -euo pipefail
cd "${INSTALL_DIR:-/opt/bentorm}/backend"
sudo -u www-data HOME=/tmp php artisan bentorm:psv-import-tb "$@"
