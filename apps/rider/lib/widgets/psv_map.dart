import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

import '../api/models.dart';
import '../config.dart';
import 'ride_map.dart';

/// A line on a [PsvMap].
typedef PsvMapLine = ({List<LatLngPoint> points, Color color, bool dashed});

/// A pin on a [PsvMap].
typedef PsvMapPin = ({LatLngPoint at, String title, double hue});

/// Map for bus and van journeys: route lines (walks dashed), boarding and getting-off pins. Fits everything in view.
class PsvMap extends StatefulWidget {
  const PsvMap({super.key, this.lines = const [], this.pins = const [], this.vans = const [], this.bottomPadding = 0});

  final List<PsvMapLine> lines;
  final List<PsvMapPin> pins;

  /// Vans on the road now. They move, so the map is not re-framed around them.
  final List<PsvMapPin> vans;
  final double bottomPadding;

  @override
  State<PsvMap> createState() => _PsvMapState();
}

class _PsvMapState extends State<PsvMap> {
  GoogleMapController? _controller;

  List<LatLngPoint> get _all => [for (final l in widget.lines) ...l.points, for (final p in widget.pins) p.at];

  @override
  void didUpdateWidget(PsvMap old) {
    super.didUpdateWidget(old);
    if (old.lines.length != widget.lines.length || old.pins.length != widget.pins.length) _fit();
  }

  Future<void> _fit() async {
    final c = _controller;
    final pts = _all;
    if (c == null || pts.isEmpty) return;
    try {
      if (pts.length == 1) {
        await c.animateCamera(CameraUpdate.newLatLngZoom(LatLng(pts.first.lat, pts.first.lng), 15));
        return;
      }
      final lats = pts.map((p) => p.lat);
      final lngs = pts.map((p) => p.lng);
      await c.animateCamera(CameraUpdate.newLatLngBounds(
        LatLngBounds(southwest: LatLng(lats.reduce(math.min), lngs.reduce(math.min)), northeast: LatLng(lats.reduce(math.max), lngs.reduce(math.max))),
        60,
      ));
    } catch (_) {
      // The map may still be laying out; the next change refits.
    }
  }

  @override
  Widget build(BuildContext context) {
    // Tests switch maps off: Google Maps needs a real platform view.
    if (!RideMap.enabled) {
      return Container(color: const Color(0xFFE8EEF2), alignment: Alignment.center, child: const Icon(Icons.map_outlined, size: 64, color: Colors.black26));
    }
    final pts = _all;
    final start = pts.isEmpty ? const LatLng(AppConfig.defaultLat, AppConfig.defaultLng) : LatLng(pts.first.lat, pts.first.lng);
    return GoogleMap(
      initialCameraPosition: CameraPosition(target: start, zoom: 13),
      polylines: {
        for (var i = 0; i < widget.lines.length; i++)
          if (widget.lines[i].points.length >= 2)
            Polyline(
              polylineId: PolylineId('line$i'),
              points: [for (final p in widget.lines[i].points) LatLng(p.lat, p.lng)],
              color: widget.lines[i].color,
              width: widget.lines[i].dashed ? 4 : 6,
              patterns: widget.lines[i].dashed ? [PatternItem.dash(14), PatternItem.gap(10)] : const [],
            ),
      },
      markers: {
        for (var i = 0; i < widget.pins.length; i++)
          Marker(
            markerId: MarkerId('pin$i'),
            position: LatLng(widget.pins[i].at.lat, widget.pins[i].at.lng),
            icon: BitmapDescriptor.defaultMarkerWithHue(widget.pins[i].hue),
            infoWindow: InfoWindow(title: widget.pins[i].title),
          ),
        for (var i = 0; i < widget.vans.length; i++)
          Marker(
            markerId: MarkerId('van$i'),
            position: LatLng(widget.vans[i].at.lat, widget.vans[i].at.lng),
            icon: BitmapDescriptor.defaultMarkerWithHue(widget.vans[i].hue),
            infoWindow: InfoWindow(title: widget.vans[i].title),
            zIndex: 5.0,
          ),
      },
      style: mapStyle,
      myLocationEnabled: true,
      myLocationButtonEnabled: false,
      zoomControlsEnabled: false,
      mapToolbarEnabled: false,
      compassEnabled: false,
      padding: EdgeInsets.only(bottom: widget.bottomPadding),
      onMapCreated: (c) {
        _controller = c;
        _fit();
      },
    );
  }
}
