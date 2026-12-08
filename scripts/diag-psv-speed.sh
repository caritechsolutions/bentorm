#!/usr/bin/env bash
# Read-only: times the two PSV lookups riders use (the route list and "how do I get there") so slow parts can be fixed
# from measurements. Changes nothing.   curl -fsSL ".../scripts/diag-psv-speed.sh?$(date +%s)" | sudo bash
set -euo pipefail
cd "${INSTALL_DIR:-/opt/bentorm}/backend"
sudo -u www-data HOME=/tmp php artisan tinker --execute='
use App\Models\PsvRoute; use App\Services\Psv\PsvPlanner; use App\Support\PsvGeometry;
$ms = fn ($t) => round((microtime(true) - $t) * 1000);
echo "PSVSPEED-BEGIN\n";
echo "routes: ".PsvRoute::query()->count()." (published ".PsvRoute::query()->published()->count().")  stops: ".\App\Models\PsvStop::query()->count()."\n";
echo "php ".PHP_VERSION."  opcache ".(function_exists("opcache_get_status") && (opcache_get_status(false)["opcache_enabled"] ?? false) ? "on" : "off (cli)")."  cache store: ".config("cache.default")."\n";
$t = microtime(true); $rows = PsvRoute::query()->published()->with("stops")->get(); $load = $ms($t);
$pts = 0; $bytes = 0; foreach ($rows as $r) { $pts += count($r->path ?? []); $bytes += strlen(json_encode($r->path)); }
echo "load all published routes with stops: {$load} ms   line points: {$pts}   line data: ".round($bytes / 1024)." KB\n";
$t = microtime(true); $out = $rows->map(fn ($r) => PsvPlanner::routeSummary($r) + ["path" => PsvGeometry::simplify($r->path ?? [], 20.0), "stops" => $r->stops->count()])->all(); $build = $ms($t);
echo "route list: build {$build} ms   size ".round(strlen(json_encode($out)) / 1024)." KB\n";
$t = microtime(true); $idx = \App\Services\Psv\PsvIndex::get(); echo "index: first read ".$ms($t)." ms"; $t = microtime(true); \App\Services\Psv\PsvIndex::get(); echo ", read again ".$ms($t)." ms, routes ".count($idx["routes"]).", cells ".count($idx["grid"])."\n";
$trips = ["Bridgetown to Oistins" => [13.0970, -59.6150, 13.0660, -59.5330], "Oistins to Speightstown" => [13.0660, -59.5330, 13.2510, -59.6420],
    "Pegwell to Warrens" => [13.0640, -59.5300, 13.1400, -59.6090], "Six Roads to Holetown" => [13.1200, -59.4800, 13.1870, -59.6380], "Bathsheba to Airport" => [13.2130, -59.5230, 13.0750, -59.4920]];
foreach ($trips as $name => $p) {
    $planner = app(PsvPlanner::class); $t = microtime(true); $plan = $planner->plan($p[0], $p[1], $p[2], $p[3]); $took = $ms($t);
    echo str_pad($name, 26)." {$took} ms ".json_encode($planner->timings ?? [])."  options ".count($plan["options"])."  ".implode(" | ", array_map(fn ($o) => $o["summary"]." ".$o["minutes"]."min".($o["running"] ? "" : " (not running)"), $plan["options"]))."\n";
}
echo "PSVSPEED-END\n";
'
