import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart' show BitmapDescriptor;

import '../../api/api_client.dart';
import '../../api/psv_models.dart';
import '../../brand.dart';
import '../../state/scope.dart';
import '../../widgets/psv_map.dart';
import 'psv_screen.dart' show PsvRouteBadge;
import 'psv_vans.dart';

/// Every published bus and van route. Tap one to see where it goes.
class PsvRoutesScreen extends StatefulWidget {
  const PsvRoutesScreen({super.key});

  @override
  State<PsvRoutesScreen> createState() => _PsvRoutesScreenState();
}

class _PsvRoutesScreenState extends State<PsvRoutesScreen> {
  List<PsvRouteInfo>? _routes;
  String? _error;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    try {
      final routes = await AppScope.of(context).api.psvRoutes();
      if (mounted) setState(() => _routes = routes);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.status == 0 ? 'No connection. Check your internet and try again.' : e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    final routes = _routes;
    return Scaffold(
      appBar: AppBar(title: const Text('Bus & van routes')),
      body: _error != null
          ? Center(child: Padding(padding: const EdgeInsets.all(24), child: Text(_error!, textAlign: TextAlign.center)))
          : routes == null
              ? const Center(child: CircularProgressIndicator())
              : routes.isEmpty
                  ? const Center(child: Padding(padding: EdgeInsets.all(24), child: Text('Routes are still being added. Please check again soon.', textAlign: TextAlign.center)))
                  : ListView.separated(
                      itemCount: routes.length,
                      separatorBuilder: (_, __) => const Divider(height: 1),
                      itemBuilder: (context, i) {
                        final r = routes[i];
                        return ListTile(
                          key: Key('psv-route-${r.id}'),
                          leading: PsvRouteBadge(r),
                          title: Text(r.name),
                          subtitle: Text([r.operatorLabel, if (r.direction != null) r.direction!, money(r.fare, r.currency)].join(' · ')),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => PsvRouteScreen(route: r))),
                        );
                      },
                    ),
    );
  }
}

/// One route on the map, with its stops and details.
class PsvRouteScreen extends StatefulWidget {
  const PsvRouteScreen({super.key, required this.route});
  final PsvRouteInfo route;

  @override
  State<PsvRouteScreen> createState() => _PsvRouteScreenState();
}

class _PsvRouteScreenState extends State<PsvRouteScreen> {
  late PsvRouteInfo _route = widget.route;
  VanPoller? _vans;

  @override
  void initState() {
    super.initState();
    // The list carries a lighter line; fetch the full one with its stops.
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      final scope = AppScope.of(context);
      // Vans on the road on this route, kept up to date while the screen is open.
      if (scope.config.on('psv.vans') && widget.route.operator != 'transport_board') {
        _vans = VanPoller(scope.api, widget.route.id, () {
          if (mounted) setState(() {});
        })
          ..start();
      }
      try {
        final full = await AppScope.of(context).api.psvRoute(widget.route.id);
        if (mounted) setState(() => _route = full);
      } on ApiException {
        // Keep showing what the list gave us.
      }
    });
  }

  @override
  void dispose() {
    _vans?.stop();
    super.dispose();
  }

  void _showTimetable(BuildContext context, PsvRouteInfo r) {
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => DraggableScrollableSheet(
        expand: false,
        initialChildSize: 0.6,
        maxChildSize: 0.9,
        builder: (_, controller) => ListView(
          controller: controller,
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 24),
          children: [
            Text('${r.operatorLabel} ${r.number} timetable', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
            const SizedBox(height: 2),
            Text('Departures from the first stop${r.direction == null ? '' : ' · ${r.direction}'}', style: const TextStyle(color: Colors.black54)),
            for (final d in r.timetable) ...[
              const SizedBox(height: 14),
              Text(d.days, style: const TextStyle(fontWeight: FontWeight.bold)),
              const SizedBox(height: 6),
              Wrap(spacing: 14, runSpacing: 6, children: [for (final t in d.times) Text(t)]),
            ],
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final r = _route;
    final vans = _vans?.vans ?? const <PsvVan>[];
    return Scaffold(
      appBar: AppBar(title: Text('${r.operatorLabel} ${r.number}')),
      body: Column(children: [
        Expanded(
          child: PsvMap(
            lines: [(points: r.path, color: r.color, dashed: false)],
            pins: [
              if (r.path.isNotEmpty) (at: r.path.first, title: 'Start', hue: BitmapDescriptor.hueGreen),
              if (r.path.length > 1) (at: r.path.last, title: 'End', hue: BitmapDescriptor.hueRed),
              for (final s in r.stops) (at: s.at, title: s.name ?? 'Stop', hue: BitmapDescriptor.hueAzure),
            ],
            vans: vanPins(vans),
          ),
        ),
        Material(
          elevation: 8,
          child: SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
                Text(r.name, style: const TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
                if (r.direction != null) Text(r.direction!, style: const TextStyle(color: Colors.black54)),
                const SizedBox(height: 8),
                Text([
                  'Fare ${money(r.fare, r.currency)}',
                  '${(r.lengthM / 1000).toStringAsFixed(1)} km',
                  if (r.headwayMinutes != null) 'about one every ${r.headwayMinutes} min',
                  if (r.hours != null) r.hours!,
                ].join(' · ')),
                const SizedBox(height: 4),
                Text(r.hailAnywhere ? 'Flag it down anywhere along the route.' : 'Stops only: ${r.stops.isEmpty ? r.stopCount : r.stops.length} stops.',
                    style: const TextStyle(color: Colors.black54)),
                if ((r.notes ?? '').isNotEmpty) Padding(padding: const EdgeInsets.only(top: 6), child: Text(r.notes!)),
                if (vans.isNotEmpty) ...[
                  const SizedBox(height: 8),
                  Text(vans.length == 1 ? '1 van on the road now' : '${vans.length} vans on the road now', key: const Key('psv-vans-count'), style: const TextStyle(fontWeight: FontWeight.w600)),
                  const SizedBox(height: 4),
                  Wrap(spacing: 8, runSpacing: 4, children: [
                    for (final v in vans.take(8))
                      ActionChip(
                        key: Key('psv-van-${v.plate}'),
                        avatar: const Icon(Icons.airport_shuttle, size: 18),
                        label: Text('${v.plate} · ${v.ratingLabel}'),
                        tooltip: 'Rate this van (you need to be at or in it)',
                        onPressed: () => showRateVan(context, v),
                      ),
                  ]),
                ],
                if (r.timetable.isNotEmpty)
                  Align(
                    alignment: Alignment.centerLeft,
                    child: TextButton.icon(
                      key: const Key('psv-timetable'),
                      style: TextButton.styleFrom(padding: EdgeInsets.zero),
                      onPressed: () => _showTimetable(context, r),
                      icon: const Icon(Icons.schedule),
                      label: const Text('Timetable'),
                    ),
                  ),
              ]),
            ),
          ),
        ),
      ]),
    );
  }
}
