#!/usr/bin/env bash
# Read-only, second look: the detail of the Transport Board's public route data (route list, timetable layout, day
# patterns, stops). Saves nothing and changes nothing; the data holds no vehicle positions.
#   curl -fsSL ".../scripts/diag-tb-routes2.sh?$(date +%s)" | sudo bash
set -uo pipefail
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
curl -sS -L -m 60 -A 'Mozilla/5.0 (X11; Linux x86_64) Chrome/126.0 Safari/537.36' -o "$T/d.json" \
  "https://nimbus.wialon.com/api/locator/${TB_HASH:-7e1577e50406418aa22aaa89cb5ea76a}/data" || { echo "could not fetch"; exit 1; }
echo "TBDIAG2-BEGIN"
php -r '
$j = json_decode(file_get_contents($argv[1]), true);
if (! is_array($j)) { echo "not JSON\n"; exit; }
$short = function ($v) use (&$short) {
    if (is_string($v)) { return strlen($v) > 70 ? substr($v, 0, 70)."…(".strlen($v).")" : $v; }
    if (is_array($v)) { $o = []; $n = 0; foreach ($v as $k => $x) { if (array_is_list($v) && $n++ >= 40) { $o[] = "…(".count($v).")"; break; } $o[$k] = $short($x); } return $o; }
    return $v;
};
$J = fn ($v) => json_encode($short($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
echo "top: tm=".$J($j["tm"] ?? null)." tz=".$J($j["tz"] ?? null)." ut=".$J($j["ut"] ?? null)."\n";
echo "tp: ".$J($j["tp"] ?? null)."\n";
echo "patterns: ".$J($j["patterns"] ?? null)."\n";
$stops = $j["stops"] ?? []; $routes = $j["routes"] ?? [];
$cnt = function (array $rows, callable $f) { $c = []; foreach ($rows as $r) { $k = json_encode($f($r)); $c[$k] = ($c[$k] ?? 0) + 1; } arsort($c); return array_slice($c, 0, 12, true); };
echo "stops: ".count($stops)."  tp=".json_encode($cnt($stops, fn ($s) => $s["tp"] ?? null))."  sh=".json_encode($cnt($stops, fn ($s) => $s["sh"] ?? null))."  points per stop=".json_encode($cnt($stops, fn ($s) => count($s["p"] ?? [])))."\n";
echo "stop samples: ".$J(array_slice($stops, 0, 3))."\n";
echo "routes: ".count($routes)."  a=".json_encode($cnt($routes, fn ($r) => $r["a"] ?? null))."  tp=".json_encode($cnt($routes, fn ($r) => $r["tp"] ?? null))
    ."  timetables per route=".json_encode($cnt($routes, fn ($r) => count($r["tt"] ?? [])))."  has path=".json_encode($cnt($routes, fn ($r) => strlen($r["path"] ?? "") > 10))."\n";
$tts = []; foreach ($routes as $r) { foreach ($r["tt"] ?? [] as $t) { $tts[] = $t + ["_stops" => count($r["s"] ?? [])]; } }
echo "timetables: ".count($tts)."  ptrn=".json_encode($cnt($tts, fn ($t) => $t["ptrn"] ?? null))."  bid=".json_encode($cnt($tts, fn ($t) => gettype($t["bid"] ?? null)))."  u=".json_encode($cnt($tts, fn ($t) => gettype($t["u"] ?? null)))
    ."  t-length equals stop count=".json_encode($cnt($tts, fn ($t) => count($t["t"] ?? []) === $t["_stops"]))."  type of t[0]=".json_encode($cnt($tts, fn ($t) => gettype(($t["t"] ?? [null])[0])))."\n";
echo "other keys seen on a timetable: ".json_encode(array_keys(array_merge(...array_map(fn ($t) => $t, array_slice($tts, 0, 400)) ?: [[]])))."\n";
$show = function (array $r) use ($J, $stops) {
    $names = []; foreach ($stops as $s) { $names[$s["id"]] = $s["n"]; }
    $x = $r; $x["s_names"] = array_map(fn ($id) => $names[$id] ?? "?", array_slice($r["s"] ?? [], 0, 40));
    echo $J($x)."\n";
};
echo "-- route 54945 (the one on the route-finder page):\n"; foreach ($routes as $r) { if (($r["id"] ?? 0) == 54945) { $show($r); } }
echo "-- first route:\n"; $show($routes[0]);
usort($routes, fn ($a, $b) => count($b["tt"] ?? []) <=> count($a["tt"] ?? []));
echo "-- route with the most timetables:\n"; $show($routes[0]);
echo "-- all routes: id | number | description | active | stops | timetables | first time of each timetable (pattern)\n";
usort($routes, fn ($a, $b) => strnatcmp((string) $a["n"], (string) $b["n"]) ?: ($a["id"] <=> $b["id"]));
foreach ($routes as $r) {
    $f = array_map(fn ($t) => (($t["t"] ?? [null])[0] ?? "-").(isset($t["ptrn"]) ? "(".json_encode($t["ptrn"]).")" : ""), $r["tt"] ?? []);
    echo ($r["id"] ?? "?")." | ".($r["n"] ?? "")." | ".preg_replace("/\s+/", " ", (string) ($r["d"] ?? ""))." | ".json_encode($r["a"] ?? null)." | ".count($r["s"] ?? [])." | ".count($r["tt"] ?? [])." | ".substr(implode(" ", $f), 0, 150)."\n";
}
' "$T/d.json" 2>&1 | cut -c1-6000
echo "TBDIAG2-END"
