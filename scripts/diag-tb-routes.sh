#!/usr/bin/env bash
# Read-only look at how the Transport Board publishes its ROUTE information (route list, descriptions, timetables and
# the route line on its public route map), so an importer can be written from facts. It saves nothing, changes nothing
# and does not ask for vehicle positions.
#   curl -fsSL ".../scripts/diag-tb-routes.sh?$(date +%s)" | sudo bash
set -uo pipefail
UA='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36'
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
get() { curl -sS -L -m 30 -A "$UA" -o "$2" -w '%{http_code} %{content_type} %{size_download}b' "$1" 2>&1; }
show() { tr '\r\n\t' '   ' < "$1" | sed 's/  */ /g'; }

echo "TBDIAG-BEGIN"
echo "== 1. route finder page"
echo "status: $(get 'https://www.transportboard.com/route-finder/?tab=results&busid=544' "$T/tb.html")"
show "$T/tb.html" > "$T/tb.txt"
echo "busid links: $(grep -o 'busid=[0-9]*' "$T/tb.txt" | sort -u | wc -l)   distinct nimbus links: $(grep -o 'nimbus\.wialon\.com/[^"'"'"' <]*' "$T/tb.txt" | sort -u | tr '\n' ' ')"
echo "-- first route links (raw html):"
grep -o '<a[^>]*busid=[0-9]*[^>]*>.\{0,300\}' "$T/tb.txt" | head -4 | cut -c1-520
echo "-- last route link:"
grep -o '<a[^>]*busid=[0-9]*[^>]*>.\{0,300\}' "$T/tb.txt" | tail -1 | cut -c1-520
echo "-- html around the route details (from 'Description'):"
grep -o '.\{0,1500\}Special Notes.\{0,2500\}' "$T/tb.txt" | head -1
echo "-- html around the timetable ('Mon - Fri'):"
grep -o '.\{0,300\}Mon - Fri.\{0,1800\}' "$T/tb.txt" | head -1
echo "-- html around the map link:"
grep -o '.\{0,500\}nimbus\.wialon\.com.\{0,300\}' "$T/tb.txt" | head -1

echo "== 2. second route page (busid of the 2nd link), details only"
B2=$(grep -o 'busid=[0-9]*' "$T/tb.txt" | awk '!s[$0]++' | sed -n 2p)
echo "$B2 status: $(get "https://www.transportboard.com/route-finder/?tab=results&$B2" "$T/tb2.html")"
show "$T/tb2.html" | grep -o 'nimbus\.wialon\.com/[^"'"'"' <]*' | sort -u | tr '\n' ' '; echo

echo "== 3. public route map page"
H=7e1577e50406418aa22aaa89cb5ea76a
echo "status: $(get "https://nimbus.wialon.com/locator/$H/route/54945" "$T/n.html")"
show "$T/n.html" | cut -c1-1500
echo "-- scripts:"
grep -o '<script[^>]*src="[^"]*"' "$T/n.html" | sed 's/.*src="//;s/"$//' | head -12 > "$T/js.txt"; cat "$T/js.txt"
echo "-- addresses named in the page scripts (names only, nothing is called):"
: > "$T/api.txt"
while read -r src; do
  case "$src" in http*) u="$src";; //*) u="https:$src";; /*) u="https://nimbus.wialon.com$src";; *) u="https://nimbus.wialon.com/locator/$H/$src";; esac
  curl -sS -L -m 40 -A "$UA" "$u" 2>/dev/null | grep -o '["'"'"'`][^"'"'"'` ]*\(api\|locator\)/[^"'"'"'` ]\{0,80\}["'"'"'`]' >> "$T/api.txt"
done < "$T/js.txt"
sort -u "$T/api.txt" | head -60

echo "== 4. route data (structure only; no vehicle positions are requested)"
for path in "api/locator/$H/data" "api/locator/$H/routes" "api/locator/$H/route/54945" "api/locator/$H/stops" "locator/$H/data"; do
  echo "-- /$path : $(get "https://nimbus.wialon.com/$path" "$T/d.json")"
  php -r '
    $j = json_decode(file_get_contents($argv[1]), true);
    if (! is_array($j)) { echo "   not JSON: ".substr(preg_replace("/\s+/", " ", file_get_contents($argv[1])), 0, 200)."\n"; exit; }
    $walk = function ($v, $depth, $pad) use (&$walk) {
        if (! is_array($v)) { echo $pad.gettype($v).": ".substr(json_encode($v), 0, 90)."\n"; return; }
        $list = array_is_list($v);
        echo $pad.($list ? "list of ".count($v) : "object {".implode(",", array_slice(array_keys($v), 0, 40))."}")."\n";
        if ($depth >= 5) { return; }
        if ($list) { if ($v) { $walk($v[0], $depth + 1, $pad."  [0] "); } return; }
        foreach (array_slice($v, 0, 40, true) as $k => $x) {
            if (preg_match("/^(units?|online|pos|positions?|vehicles?)$/i", (string) $k)) { echo $pad."  $k: (skipped)\n"; continue; }
            $walk($x, $depth + 1, $pad."  $k: ");
        }
    };
    $walk($j, 0, "   ");
  ' "$T/d.json" 2>&1 | cut -c1-260 | head -90
done
echo "TBDIAG-END"
