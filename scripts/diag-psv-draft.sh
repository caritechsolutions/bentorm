#!/usr/bin/env bash
# Shows what "Draw line from the description" worked from for the route most recently drafted: each place named, where
# Google put it, and the line that came out. Read-only. Usage:  curl -fsSL ".../scripts/diag-psv-draft.sh?$(date +%s)" | sudo bash
set -euo pipefail
cd "${INSTALL_DIR:-/opt/bentorm}/backend"
sudo -u www-data HOME=/tmp php artisan tinker --execute='
$r = \App\Models\PsvRoute::query()->whereNotNull("source_description")->latest("updated_at")->first();
if (! $r) { echo "No route has a description yet.\n"; return; }
$parsed = \App\Services\Psv\PsvRouteDrafter::parse($r->source_description);
$out = ["route" => $r->number." ".$r->name, "length_m" => $r->length_m, "description" => $r->source_description, "places" => [], "path" => $r->path];
foreach (["outbound", "return"] as $dir) {
    foreach ($parsed[$dir] as $name) {
        $hit = \Illuminate\Support\Facades\Cache::get("psv:geocode:".md5(mb_strtolower($name)."|BB"));
        $out["places"][] = [$dir, $name, is_array($hit) ? [$hit["lat"], $hit["lng"]] : null, is_array($hit) ? $hit["box"] : null, is_array($hit) ? $hit["matched"] : ($hit === false ? "NOT FOUND" : "not looked up")];
    }
}
echo "PSVDRAFT-BEGIN\n".json_encode($out)."\nPSVDRAFT-END\n";
'
