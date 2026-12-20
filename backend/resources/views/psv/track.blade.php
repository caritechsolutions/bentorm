<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
@include('partials.favicon')
<title>{{ $title }} · Ride Coop</title>
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}">
<script src="{{ asset('vendor/leaflet/leaflet.js') }}"></script>
<style>
  :root { --bg:#fff; --ink:#1f2328; --muted:#6b7280; --line:#e5e7eb; --route:#0e7bb6; --trail:#1f2328; --bad:#dc2626; }
  @media (prefers-color-scheme: dark) { :root { --bg:#141a22; --ink:#e5e7eb; --muted:#9ca3af; --line:#2a3340; --trail:#e5e7eb; } }
  html, body { margin:0; height:100%; font:15px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color:var(--ink); background:var(--bg); }
  .wrap { display:grid; grid-template-columns: 340px 1fr; height:100%; }
  .side { padding:18px; overflow:auto; border-right:1px solid var(--line); box-sizing:border-box; }
  #map { height:100%; min-height:320px; }
  h1 { font-size:20px; margin:0 0 2px; } .muted { color:var(--muted); font-size:13px; }
  dl { margin:14px 0 0; } dt { color:var(--muted); font-size:12px; margin-top:10px; } dd { margin:0; font-weight:600; }
  .key { margin-top:18px; font-size:13px; } .key div { margin-top:6px; display:flex; align-items:center; gap:8px; }
  .sw { display:inline-block; width:26px; height:0; border-top:4px solid; border-radius:2px; }
  .none { margin-top:16px; padding:10px 12px; border:1px solid var(--line); border-radius:10px; font-size:13px; }
  @media (max-width: 760px) { .wrap { grid-template-columns: 1fr; grid-template-rows: auto 1fr; } .side { border-right:0; border-bottom:1px solid var(--line); } }
</style>
</head>
<body>
<div class="wrap">
  <div class="side">
    <h1>{{ $title }}</h1>
    <div class="muted">{{ $subtitle }}</div>
    <dl>
      @foreach ($facts as $label => $value)
        <dt>{{ $label }}</dt><dd>{{ $value }}</dd>
      @endforeach
    </dl>
    <div class="key">
      <div><span class="sw" style="border-color:var(--route)"></span> The van's route</div>
      <div><span class="sw" style="border-color:var(--trail)"></span> Where the van went</div>
      @if ($highlight)
        <div><span class="sw" style="border-color:var(--bad)"></span> {{ $highlightLabel }}</div>
      @endif
    </div>
    @if (count($points) < 2)
      <div class="none">There is no trail for this {{ $highlight ? 'alert' : 'duty' }}: it is older than trail recording, or the trail has passed the days set in App features.{{ $highlight ? ' The red marker shows where the alert began.' : '' }}</div>
    @endif
    <div class="muted" style="margin-top:16px">Times are Barbados time. Tap the trail to see the time and speed at a point.</div>
  </div>
  <div id="map"></div>
</div>
<script>
const routes = @json($routes), points = @json($points), highlight = @json($highlight), at = @json($at);
const dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
const map = L.map('map').setView(at || [13.17, -59.55], at ? 15 : 11);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(map);
const time = (t) => new Date(t * 1000).toLocaleTimeString('en-BB', { timeZone: 'America/Barbados', hour: 'numeric', minute: '2-digit', second: '2-digit' });
const bounds = [];
routes.forEach(r => { if (r.length > 1) L.polyline(r, { color: '#0e7bb6', weight: 5, opacity: 0.55 }).addTo(map); });
if (points.length > 1) {
  L.polyline(points.map(p => [p[0], p[1]]), { color: dark ? '#e5e7eb' : '#1f2328', weight: 3, opacity: 0.9 }).addTo(map);
  if (highlight) {
    const bad = points.filter(p => p[2] >= highlight[0] && p[2] <= highlight[1]);
    if (bad.length > 1) L.polyline(bad.map(p => [p[0], p[1]]), { color: '#dc2626', weight: 6, opacity: 0.95 }).addTo(map);
    (bad.length ? bad : points).forEach(p => bounds.push([p[0], p[1]]));
  } else {
    points.forEach(p => bounds.push([p[0], p[1]]));
  }
  // A dot at each point: tap for the time and speed there.
  points.forEach((p, i) => {
    const inBad = highlight && p[2] >= highlight[0] && p[2] <= highlight[1];
    L.circleMarker([p[0], p[1]], { radius: inBad ? 4 : 3, color: inBad ? '#dc2626' : (dark ? '#e5e7eb' : '#1f2328'), weight: 1, fillOpacity: 0.9 })
      .bindPopup(time(p[2]) + (p[3] === null ? '' : ' · ' + Math.round(p[3]) + ' km/h')).addTo(map);
  });
  const first = points[0], last = points[points.length - 1];
  L.marker([first[0], first[1]]).bindTooltip('Start ' + time(first[2])).addTo(map);
  L.marker([last[0], last[1]]).bindTooltip('End ' + time(last[2])).addTo(map);
}
if (at) { L.circleMarker(at, { radius: 9, color: '#fff', weight: 3, fillColor: '#dc2626', fillOpacity: 1 }).bindTooltip('Alert began here').addTo(map); bounds.push(at); }
if (bounds.length > 1) map.fitBounds(bounds, { padding: [40, 40], maxZoom: 17 });
</script>
</body>
</html>
