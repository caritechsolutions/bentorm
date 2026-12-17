import 'package:flutter/material.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart' show BitmapDescriptor;

import '../../api/api_client.dart';
import '../../api/models.dart';
import '../../api/psv_models.dart';
import '../../brand.dart';
import '../../state/scope.dart';
import '../../widgets/psv_map.dart';
import '../search_screen.dart';
import 'psv_routes_screen.dart';
import 'psv_vans.dart';

/// Bus & van: "how do I get there?" — the rider picks a destination and gets the routes to take, with the walk at
/// each end, the fare, and what a taxi would cost for the same trip. Pops with a [Place] when the rider chooses
/// the taxi instead, so the home screen can book it.
class PsvScreen extends StatefulWidget {
  const PsvScreen({super.key, this.from, this.me, this.saved = const []});

  /// Where the rider is starting (their pickup on the home screen).
  final Place? from;
  final LatLngPoint? me;
  final List<SavedPlace> saved;

  @override
  State<PsvScreen> createState() => _PsvScreenState();
}

class _PsvScreenState extends State<PsvScreen> {
  Place? _from;
  Place? _to;
  PsvPlan? _plan;
  bool _loading = false;
  String? _error;
  double? _taxi;
  String _taxiCurrency = 'BBD';
  int _seq = 0;

  @override
  void initState() {
    super.initState();
    _from = widget.from;
  }

  LatLngPoint? get _near => widget.me ?? (_from == null ? null : LatLngPoint(_from!.lat, _from!.lng));

  Future<void> _choose({required bool from}) async {
    final place = await Navigator.of(context).push<Place>(MaterialPageRoute(
      builder: (_) => SearchScreen(title: from ? 'Starting from' : 'Where to?', near: _near, saved: widget.saved, currentLocation: from ? widget.from : null),
    ));
    if (place == null || !mounted) return;
    setState(() {
      if (from) {
        _from = place;
      } else {
        _to = place;
      }
    });
    _search();
  }

  Future<void> _search() async {
    final from = _from, to = _to;
    if (from == null || to == null) return;
    final seq = ++_seq;
    final api = AppScope.of(context).api;
    setState(() {
      _loading = true;
      _error = null;
      _plan = null;
      _taxi = null;
    });
    try {
      final plan = await api.psvPlan(from, to);
      if (!mounted || seq != _seq) return;
      setState(() => _plan = plan);
    } on ApiException catch (e) {
      if (!mounted || seq != _seq) return;
      setState(() => _error = e.status == 0 ? 'No connection. Check your internet and try again.' : e.message);
    } finally {
      if (mounted && seq == _seq) setState(() => _loading = false);
    }
    // What a taxi would cost for the same trip (shown beside the suggestions; fine if it can't be priced).
    try {
      final est = await api.estimate(from, to);
      if (!mounted || seq != _seq || est.quotes.isEmpty) return;
      final cheapest = est.quotes.reduce((a, b) => a.afterDiscount <= b.afterDiscount ? a : b);
      setState(() {
        _taxi = cheapest.afterDiscount;
        _taxiCurrency = cheapest.currency;
      });
    } on ApiException {
      // No taxi price: the suggestions still stand.
    }
  }

  void _taxiInstead() => Navigator.of(context).pop(_to);

  Future<void> _open(PsvOption o) async {
    final taxi = await Navigator.of(context).push<bool>(MaterialPageRoute(
      builder: (_) => PsvTripScreen(option: o, from: _from!, to: _to!, taxiFare: _taxi, taxiCurrency: _taxiCurrency),
    ));
    if (taxi == true && mounted) _taxiInstead();
  }

  @override
  Widget build(BuildContext context) {
    final plan = _plan;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Bus & van'),
        actions: [
          TextButton(
            key: const Key('psv-routes'),
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => const PsvRoutesScreen())),
            child: const Text('All routes'),
          ),
        ],
      ),
      body: ListView(padding: const EdgeInsets.all(16), children: [
        _PlaceRow(key: const Key('psv-from'), caption: 'From', icon: Icons.my_location, color: Brand.blue, label: _from?.label ?? 'Where are you starting?', hint: _from == null, onTap: () => _choose(from: true)),
        const Divider(height: 1),
        _PlaceRow(key: const Key('psv-to'), caption: 'To', icon: Icons.place, color: Brand.red, label: _to?.label ?? 'Where to?', hint: _to == null, onTap: () => _choose(from: false)),
        const SizedBox(height: 16),
        if (_to == null)
          const Text('Tell us where you\'re going and we\'ll show which bus or van to catch.', style: TextStyle(color: Colors.black54)),
        if (_to == null && AppScope.of(context).config.on('psv.vans'))
          Card(
            margin: const EdgeInsets.only(top: 16),
            child: ListTile(
              key: const Key('psv-rate-van'),
              leading: const Icon(Icons.star_outline, color: Brand.charcoal),
              title: const Text('In a van now? Rate it'),
              subtitle: const Text('For vans that are on Ride Coop.'),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => rateVanNearMe(context),
            ),
          ),
        if (_loading) const Padding(padding: EdgeInsets.all(32), child: Center(child: CircularProgressIndicator())),
        if (_error != null) ...[
          Text(_error!, key: const Key('psv-error'), style: const TextStyle(color: Brand.red)),
          TextButton(onPressed: _search, child: const Text('Try again')),
        ],
        if (plan != null) ...[
          for (var i = 0; i < plan.options.length; i++)
            Padding(
              padding: const EdgeInsets.only(bottom: 10),
              child: _OptionCard(key: Key('psv-option-$i'), option: plan.options[i], onTap: () => _open(plan.options[i])),
            ),
          if (plan.options.isEmpty)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 12),
              child: Text(plan.message ?? 'We couldn\'t find a bus or van route for this trip yet.', key: const Key('psv-none')),
            ),
          if (plan.walkMinutes != null)
            ListTile(
              key: const Key('psv-walk'),
              contentPadding: EdgeInsets.zero,
              leading: const Icon(Icons.directions_walk),
              title: Text('Or walk it: about ${plan.walkMinutes} min'),
              subtitle: Text('${plan.walkM} m'),
            ),
        ],
        if (_taxi != null && plan != null)
          Card(
            margin: const EdgeInsets.only(top: 6),
            child: ListTile(
              key: const Key('psv-taxi'),
              leading: const Icon(Icons.local_taxi, color: Brand.charcoal),
              title: Text('Taxi from ${money(_taxi, _taxiCurrency)}'),
              subtitle: const Text('Door to door. Tap to book a ride instead.'),
              trailing: const Icon(Icons.chevron_right),
              onTap: _taxiInstead,
            ),
          ),
      ]),
    );
  }
}

class _PlaceRow extends StatelessWidget {
  const _PlaceRow({super.key, required this.caption, required this.icon, required this.color, required this.label, required this.onTap, this.hint = false});

  /// "From" or "To".
  final String caption;
  final IconData icon;
  final Color color;
  final String label;
  final VoidCallback onTap;
  final bool hint;

  @override
  Widget build(BuildContext context) => InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Row(children: [
            Icon(icon, color: color, size: 22),
            const SizedBox(width: 12),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, mainAxisSize: MainAxisSize.min, children: [
                Text(caption, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: Colors.black54, letterSpacing: 0.3)),
                Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 16, fontWeight: hint ? FontWeight.bold : FontWeight.normal)),
              ]),
            ),
            const Icon(Icons.chevron_right, color: Colors.black38),
          ]),
        ),
      );
}

/// A route number in its colour, e.g. [ZR 11].
class PsvRouteBadge extends StatelessWidget {
  const PsvRouteBadge(this.route, {super.key});
  final PsvRouteInfo route;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
        decoration: BoxDecoration(color: route.color, borderRadius: BorderRadius.circular(8)),
        child: Row(mainAxisSize: MainAxisSize.min, children: [
          Icon(route.isBus ? Icons.directions_bus : Icons.airport_shuttle, size: 16, color: Colors.white),
          const SizedBox(width: 5),
          Text(route.number, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.bold, fontSize: 15)),
        ]),
      );
}

class _OptionCard extends StatelessWidget {
  const _OptionCard({super.key, required this.option, required this.onTap});
  final PsvOption option;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final rides = option.rides;
    return Card(
      margin: EdgeInsets.zero,
      child: InkWell(
        borderRadius: BorderRadius.circular(12),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Expanded(
                child: Wrap(spacing: 6, runSpacing: 6, crossAxisAlignment: WrapCrossAlignment.center, children: [
                  for (var i = 0; i < rides.length; i++) ...[
                    if (i > 0) const Icon(Icons.arrow_forward, size: 16, color: Colors.black45),
                    PsvRouteBadge(rides[i].route!),
                  ],
                ]),
              ),
              Text('${option.minutes} min', style: const TextStyle(fontSize: 18, fontWeight: FontWeight.bold)),
            ]),
            const SizedBox(height: 8),
            Text(rides.map((r) => r.route!.name).join(', then '), maxLines: 2, overflow: TextOverflow.ellipsis),
            const SizedBox(height: 4),
            Text(
              '${money(option.fare, option.currency)} · walk ${option.walkM} m${option.transfers > 0 ? ' · 1 change' : ''}',
              style: const TextStyle(color: Colors.black54),
            ),
            if (rides.first.live != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Row(children: [
                  const Icon(Icons.airport_shuttle, size: 18, color: Brand.blue),
                  const SizedBox(width: 6),
                  Expanded(
                    child: Text('${rides.first.live!.van.plate} is on its way · about ${rides.first.live!.etaMinutes} min',
                        style: const TextStyle(fontWeight: FontWeight.w600, color: Brand.blue)),
                  ),
                ]),
              )
            else if (option.running && rides.first.departsAt != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text('Due at ${rides.first.departsAt} · in about ${rides.first.waitMinutes} min',
                    style: const TextStyle(fontWeight: FontWeight.w600)),
              ),
            if (!option.running)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(
                  rides.any((r) => r.departsAt != null)
                      ? 'Not running right now · next at ${rides.firstWhere((r) => r.departsAt != null).departsAt}'
                      : 'Not running right now${rides.first.route!.hours == null ? '' : ' (${rides.first.route!.hours})'}',
                  style: const TextStyle(color: Brand.red, fontWeight: FontWeight.w600),
                ),
              ),
          ]),
        ),
      ),
    );
  }
}

/// One suggestion in full: the map and the steps. Pops with true when the rider chooses the taxi instead.
class PsvTripScreen extends StatefulWidget {
  const PsvTripScreen({super.key, required this.option, required this.from, required this.to, this.taxiFare, this.taxiCurrency = 'BBD'});

  final PsvOption option;
  final Place from;
  final Place to;
  final double? taxiFare;
  final String taxiCurrency;

  @override
  State<PsvTripScreen> createState() => _PsvTripScreenState();
}

class _PsvTripScreenState extends State<PsvTripScreen> {
  static const _walkGrey = Color(0xFF6B7280);

  PsvOption get option => widget.option;
  Place get to => widget.to;
  double? get taxiFare => widget.taxiFare;
  String get taxiCurrency => widget.taxiCurrency;

  VanPoller? _vans;

  @override
  void initState() {
    super.initState();
    // Vans on the road on the first route to take, moving on the map while the screen is open.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      final scope = AppScope.of(context);
      final first = option.rides.isEmpty ? null : option.rides.first.route;
      if (first != null && first.operator != 'transport_board' && scope.config.on('psv.vans')) {
        _vans = VanPoller(scope.api, first.id, () {
          if (mounted) setState(() {});
        })
          ..start();
      }
    });
  }

  @override
  void dispose() {
    _vans?.stop();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    // Only vans going the rider's way.
    final firstRoute = option.rides.isEmpty ? null : option.rides.first.route?.id;
    final vans = (_vans?.vans ?? const <PsvVan>[]).where((v) => v.routeId == null || v.routeId == firstRoute).toList();
    final lines = <PsvMapLine>[for (final l in option.legs) (points: l.path, color: l.isRide ? l.route!.color : _walkGrey, dashed: !l.isRide)];
    final pins = <PsvMapPin>[
      for (final l in option.rides) ...[
        (at: l.board!.at, title: 'Get on ${l.route!.number}', hue: BitmapDescriptor.hueGreen),
        (at: l.alight!.at, title: 'Get off ${l.route!.number}', hue: BitmapDescriptor.hueOrange),
      ],
      (at: LatLngPoint(to.lat, to.lng), title: to.name, hue: BitmapDescriptor.hueRed),
    ];
    return Scaffold(
      appBar: AppBar(title: Text('${option.minutes} min · ${money(option.fare, option.currency)}')),
      body: Column(children: [
        SizedBox(height: MediaQuery.of(context).size.height * 0.36, child: PsvMap(lines: lines, pins: pins, vans: vanPins(vans))),
        Expanded(
          child: ListView(padding: const EdgeInsets.fromLTRB(16, 12, 16, 16), children: [
            if (!option.running)
              const Padding(
                padding: EdgeInsets.only(bottom: 8),
                child: Text('This route isn\'t running right now.', style: TextStyle(color: Brand.red, fontWeight: FontWeight.w600)),
              ),
            for (var i = 0; i < option.legs.length; i++) _step(option.legs[i], i),
            const SizedBox(height: 4),
            const Text('Times are estimates. Pay the fare on board.', style: TextStyle(color: Colors.black54, fontSize: 13)),
          ]),
        ),
        // Always in view, whatever the length of the steps.
        if (taxiFare != null)
          SafeArea(
            top: false,
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 12),
              child: SizedBox(
                width: double.infinity,
                child: OutlinedButton.icon(
                  key: const Key('psv-taxi-instead'),
                  onPressed: () => Navigator.of(context).pop(true),
                  icon: const Icon(Icons.local_taxi),
                  label: Text('Taxi instead · from ${money(taxiFare, taxiCurrency)}', overflow: TextOverflow.ellipsis),
                ),
              ),
            ),
          ),
      ]),
    );
  }

  Widget _step(PsvLeg l, int i) {
    if (!l.isRide) {
      final where = switch (l.purpose) {
        'to_route' => l.to?.name == null ? 'to the route' : 'to ${l.to!.name}',
        'change' => l.to?.name == null ? 'to the next route' : 'to ${l.to!.name}',
        _ => 'to ${to.name}',
      };
      // A few metres isn't worth a step of its own.
      if (l.distanceM < 30) return const SizedBox.shrink();
      return ListTile(
        key: Key('psv-step-$i'),
        contentPadding: EdgeInsets.zero,
        leading: const Icon(Icons.directions_walk, color: _walkGrey),
        title: Text('Walk ${l.distanceM} m $where'),
        subtitle: Text('About ${l.minutes} min'),
      );
    }
    final r = l.route!;
    final board = l.board?.name != null
        ? (r.hailAnywhere ? 'Get on near ${l.board!.name}' : 'Get on at ${l.board!.name}')
        : 'Wait by the road and flag it down';
    final off = l.alight?.name != null ? 'Get off at ${l.alight!.name}' : 'Get off near your destination — tell the driver';
    final often = l.live != null
        ? '${l.live!.van.plate} is on its way: about ${l.live!.etaMinutes} min (${l.live!.van.ratingLabel})'
        : l.departsAt != null
        ? (option.running ? 'Due at ${l.departsAt} (wait about ${l.waitMinutes} min)' : 'Next one due at ${l.departsAt}')
        : r.headwayMinutes != null
            ? 'About one every ${r.headwayMinutes} min'
            : 'Wait about ${l.waitMinutes} min';
    return ListTile(
      key: Key('psv-step-$i'),
      contentPadding: EdgeInsets.zero,
      leading: PsvRouteBadge(r),
      title: Text('Take ${r.operatorLabel} ${r.number}${r.direction == null ? '' : ' · ${r.direction}'}'),
      subtitle: Text('${r.name}\n$board\n$off\n$often · ${l.minutes} min ride · ${money(r.fare, r.currency)}'),
      isThreeLine: true,
    );
  }
}
