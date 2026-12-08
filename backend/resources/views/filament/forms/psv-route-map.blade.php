{{-- PSV route editor: one line (the route, in travel order) and its stops. State: { path: [[lat, lng], …], stops: [{name, lat, lng}, …], raw: [[lat, lng], …] } --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        wire:ignore
        x-data="bentormPsvRouteMap({ state: $wire.$entangle(@js($getStatePath())) })"
        x-init="boot($refs.map)"
        class="rounded-xl overflow-hidden border border-gray-200 dark:border-white/10"
    >
        <div x-ref="map" style="height: 560px; width: 100%; position: relative; z-index: 0; isolation: isolate;"></div>
        {{-- Styled inline: the admin theme's stylesheet doesn't include utility classes added here. --}}
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 12px;border-top:1px solid rgba(128,128,128,.25);font-size:13px;">
            <button type="button" x-on:click="continueLine()" x-show="hasLine && !continuing"
                style="background:#2563eb;color:#fff;border:1px solid #2563eb;border-radius:8px;padding:7px 12px;font-weight:600;cursor:pointer;">＋ Continue the line</button>
            <span x-show="continuing" style="background:#dbeafe;color:#1e3a8a;border-radius:8px;padding:7px 12px;font-weight:600;">Continuing from the end — click to add points, click the last point again to finish.</span>
            <button type="button" x-on:click="reverse()" x-show="hasLine" style="background:transparent;border:1px solid rgba(128,128,128,.5);border-radius:8px;padding:7px 12px;cursor:pointer;">⇄ Reverse direction</button>
            <button type="button" x-on:click="tidy()" x-show="hasLine" style="background:transparent;border:1px solid rgba(128,128,128,.5);border-radius:8px;padding:7px 12px;cursor:pointer;">Tidy the line (fewer points)</button>
            <button type="button" x-on:click="fit()" style="background:transparent;border:1px solid rgba(128,128,128,.5);border-radius:8px;padding:7px 12px;cursor:pointer;">Show whole route</button>
            <span style="margin-left:auto;opacity:.8;"><strong x-text="km"></strong> km · <strong x-text="stopCount"></strong> stops · <span style="color:#16a34a">●</span> start → <span style="color:#dc2626">●</span> end</span>
            <span x-show="ready === false" style="color:#b45309;font-weight:600;">Map library didn't load — check your connection.</span>
        </div>
        <div style="padding:0 12px 10px;font-size:12px;line-height:1.5;opacity:.75;">
            <strong>While drawing: drag to move the map, scroll to zoom, click to add a point, click the last point again to finish.</strong>
            The line tool on the map starts a new line, which replaces the old one; "Continue the line" adds to the end of the line you have.
            Edit tool: drag points to follow the road. Marker tool: add a stop, then click it to name it. Eraser: remove a stop.
            A grey line, when shown, is the drive as it was recorded.
        </div>
    </div>
</x-dynamic-component>

@once
<script>
window.bentormPsvRouteMap = window.bentormPsvRouteMap || function ({ state }) {
    return {
        state, ready: null, map: null, line: null, stops: null, ends: null, km: '0.0', stopCount: 0, hasLine: false, continuing: false,
        boot(el) {
            const start = () => {
                if (!window.L || !window.L.PM) { this.ready = false; return; }
                this.ready = true;
                const s = this.state || {};
                const map = this.map = L.map(el, { zoomControl: true }).setView([13.17, -59.55], 11);
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
                if (Array.isArray(s.raw) && s.raw.length > 1) {
                    L.polyline(s.raw, { color: '#9ca3af', weight: 3, opacity: 0.8, dashArray: '2 6', pmIgnore: true, interactive: false }).addTo(map);
                }
                this.ends = L.layerGroup().addTo(map);
                this.stops = L.featureGroup().addTo(map);
                if (Array.isArray(s.path) && s.path.length > 1) this.setLine(L.polyline(s.path, this.lineStyle()));
                (Array.isArray(s.stops) ? s.stops : []).forEach(p => this.addStop(L.marker([p.lat, p.lng]), p.name || ''));
                map.pm.setGlobalOptions({ pathOptions: this.lineStyle(), snappable: false });
                map.pm.addControls({ position: 'topleft', drawMarker: true, drawCircleMarker: false, drawPolyline: true, drawRectangle: false, drawPolygon: false,
                    drawCircle: false, drawText: false, cutPolygon: false, rotateMode: false, editMode: true, dragMode: false, removalMode: true });
                map.on('pm:create', e => {
                    if (e.shape === 'Line') {
                        map.removeLayer(e.layer);
                        let pts = e.layer.getLatLngs().map(p => [p.lat, p.lng]);
                        if (this.continuing && this.line) {
                            // Add to the end of the line already there (dropping the point they share).
                            const old = this.points(), last = old[old.length - 1];
                            if (pts.length && map.distance(last, pts[0]) < 1) pts = pts.slice(1);
                            pts = old.concat(pts);
                        }
                        this.setLine(L.polyline(pts, this.lineStyle()));
                    }
                    if (e.shape === 'Marker') { map.removeLayer(e.layer); this.addStop(L.marker(e.layer.getLatLng()), ''); }
                    this.sync();
                });
                map.on('pm:drawend', () => { this.continuing = false; });
                map.on('pm:remove', e => {
                    if (e.layer === this.line) this.line = null;
                    this.stops.removeLayer(e.layer);
                    this.sync();
                });
                this.fit();
                this.refresh();
                setTimeout(() => map.invalidateSize(), 200);
            };
            let tries = 0;
            const wait = () => (window.L && window.L.PM) || tries++ > 40 ? start() : setTimeout(wait, 100);
            wait();
        },
        lineStyle() { return { color: '#2563eb', weight: 4 }; },
        setLine(layer) {
            if (this.line) this.map.removeLayer(this.line);
            this.line = layer.addTo(this.map);
            layer.on('pm:edit pm:vertexadded pm:vertexremoved pm:markerdragend', () => this.sync());
        },
        addStop(marker, name) {
            marker.options.draggable = false;
            marker.psvName = name;
            const input = document.createElement('input');
            input.type = 'text'; input.value = name; input.placeholder = 'Stop name'; input.maxLength = 120;
            input.style.cssText = 'border:1px solid #d1d5db;border-radius:6px;padding:4px 6px;font-size:13px;width:180px;color:#111';
            input.addEventListener('input', () => { marker.psvName = input.value; marker.setTooltipContent(input.value || 'Unnamed stop'); this.sync(); });
            input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); marker.closePopup(); } });
            marker.bindPopup(input).bindTooltip(name || 'Unnamed stop');
            marker.on('pm:edit pm:dragend', () => this.sync());
            this.stops.addLayer(marker);
            if (!name) setTimeout(() => { marker.openPopup(); input.focus(); }, 50);
        },
        points() { return this.line ? this.line.getLatLngs().map(p => [+p.lat.toFixed(6), +p.lng.toFixed(6)]) : []; },
        // Carry on drawing from the last point of the line, so a long route can be drawn in several goes.
        continueLine() {
            if (!this.line) return;
            const pts = this.points(), last = pts[pts.length - 1];
            this.map.pm.disableGlobalEditMode();
            this.map.pm.enableDraw('Line');
            this.continuing = true;
            if (!this.map.getBounds().pad(-0.15).contains(last)) this.map.panTo(last);
            // Start the new stretch at the end of the old one.
            const draw = this.map.pm.Draw.Line;
            if (draw && typeof draw._createVertex === 'function') {
                try { draw._createVertex({ latlng: L.latLng(last[0], last[1]) }); } catch (e) { /* they click the end themselves */ }
            }
        },
        reverse() {
            if (!this.line) return;
            this.setLine(L.polyline(this.points().reverse(), this.lineStyle()));
            this.sync();
        },
        // Douglas–Peucker with a 6 m tolerance: same shape, fewer points to drag around.
        tidy() {
            const pts = this.points();
            if (pts.length < 3) return;
            const kx = 111320 * Math.cos(pts[0][0] * Math.PI / 180), ky = 111320, keep = new Array(pts.length).fill(false), stack = [[0, pts.length - 1]];
            keep[0] = keep[pts.length - 1] = true;
            while (stack.length) {
                const [a, b] = stack.pop();
                const bx = (pts[b][1] - pts[a][1]) * kx, by = (pts[b][0] - pts[a][0]) * ky, len2 = bx * bx + by * by;
                let max = 0, idx = -1;
                for (let i = a + 1; i < b; i++) {
                    const px = (pts[i][1] - pts[a][1]) * kx, py = (pts[i][0] - pts[a][0]) * ky;
                    const t = len2 > 0 ? Math.max(0, Math.min(1, (px * bx + py * by) / len2)) : 0;
                    const d = Math.hypot(px - t * bx, py - t * by);
                    if (d > max) { max = d; idx = i; }
                }
                if (idx !== -1 && max > 6) { keep[idx] = true; stack.push([a, idx], [idx, b]); }
            }
            this.setLine(L.polyline(pts.filter((_, i) => keep[i]), this.lineStyle()));
            this.sync();
        },
        fit() {
            const b = L.latLngBounds([]);
            if (this.line) b.extend(this.line.getBounds());
            this.stops.eachLayer(m => b.extend(m.getLatLng()));
            if (b.isValid()) this.map.fitBounds(b, { padding: [30, 30], maxZoom: 16 });
        },
        refresh() {
            const pts = this.points();
            let m = 0;
            for (let i = 1; i < pts.length; i++) m += this.map.distance(pts[i - 1], pts[i]);
            this.km = (m / 1000).toFixed(1);
            this.hasLine = pts.length > 1;
            this.stopCount = this.stops.getLayers().length;
            this.ends.clearLayers();
            if (pts.length > 1) {
                L.circleMarker(pts[0], { radius: 7, color: '#fff', weight: 2, fillColor: '#16a34a', fillOpacity: 1, pmIgnore: true, interactive: false }).addTo(this.ends);
                L.circleMarker(pts[pts.length - 1], { radius: 7, color: '#fff', weight: 2, fillColor: '#dc2626', fillOpacity: 1, pmIgnore: true, interactive: false }).addTo(this.ends);
            }
        },
        sync() {
            const stops = [];
            this.stops.eachLayer(m => { const p = m.getLatLng(); stops.push({ name: (m.psvName || '').trim(), lat: +p.lat.toFixed(6), lng: +p.lng.toFixed(6) }); });
            this.state = { path: this.points(), stops, raw: (this.state && this.state.raw) || null };
            this.refresh();
        },
    };
};
</script>
@endonce
