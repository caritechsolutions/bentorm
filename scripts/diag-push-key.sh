#!/usr/bin/env bash
# Shows WHICH Firebase service-account key this server uses for push notifications: the key's ID, its service
# account and project. The key ID is not a secret (Google shows it in the console); the private key itself is
# never printed. Read-only.   Usage:  curl -fsSL <raw url> | sudo bash
set -euo pipefail
DIR="${INSTALL_DIR:-/opt/bentorm}/backend"
cd "$DIR"
echo "===== PUSHKEY start ====="
sudo -u www-data HOME=/tmp php artisan tinker --execute='
$rows = App\Models\Gateway::query()->where("plugin", "fcm")->orderBy("id")->get();
if ($rows->isEmpty()) { echo "No Firebase push gateway is set up on this server.\n"; }
foreach ($rows as $g) {
    $j = json_decode((string) (($g->config ?? [])["service_account"] ?? ""), true);
    echo "gateway #{$g->id} \"{$g->name}\" active=".($g->is_active ? "yes" : "no")."\n";
    if (! is_array($j)) { echo "  no readable service-account key stored\n"; continue; }
    echo "  key id:          ".($j["private_key_id"] ?? "(missing)")."\n";
    echo "  service account: ".($j["client_email"] ?? "(missing)")."\n";
    echo "  project:         ".($j["project_id"] ?? "(missing)")."\n";
    echo "  last test:       ".($g->last_tested_at ?? "never")."  ".substr((string) ($g->last_test_result ?? ""), 0, 80)."\n";
}
'
echo "===== PUSHKEY end ====="
