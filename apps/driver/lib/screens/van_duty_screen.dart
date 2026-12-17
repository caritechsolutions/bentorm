import 'package:flutter/material.dart';
import 'package:ridecoop_core/ridecoop_core.dart';
import 'package:wakelock_plus/wakelock_plus.dart';

import '../api/models.dart';
import '../api/psv_models.dart';
import '../config.dart';
import '../state/engine.dart';
import '../state/scope.dart';
import '../state/van_duty.dart';
import '../widgets/driver_map.dart';

/// Van duty: a driver a fleet has given a van goes on duty in it. While on duty the phone shares where the van is,
/// so riders see it on its route. Only shown to drivers who have been given a van.
class VanDutyScreen extends StatefulWidget {
  const VanDutyScreen({super.key, required this.status});

  final VanDutyStatus status;

  @override
  State<VanDutyScreen> createState() => _VanDutyScreenState();
}

class _VanDutyScreenState extends State<VanDutyScreen> {
  VanDuty? _duty;
  late List<VanInfo> _vans = widget.status.vans;
  String? _note;

  VanDuty get duty => _duty!;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_duty != null) return;
    final scope = AppScope.of(context);
    _duty = VanDuty(scope.api, scope.location)
      ..keepStream = (() => scope.engine.online || scope.engine.activeTrip != null)
      ..addListener(_changed);
    final open = widget.status.duty;
    if (open != null) {
      duty.resume(open);
      _awake(true);
    }
  }

  @override
  void dispose() {
    _awake(false);
    _duty?.removeListener(_changed);
    _duty?.dispose();
    super.dispose();
  }

  void _changed() {
    if (mounted) setState(() {});
  }

  void _awake(bool on) {
    if (!DriverEngine.keepAwake) return;
    (on ? WakelockPlus.enable() : WakelockPlus.disable()).catchError((Object _) {});
  }

  /// While on duty, messages show in the panel (a pop-up bar would cover the button); otherwise in a pop-up bar.
  void _snack(String message) {
    if (_duty?.active ?? false) {
      setState(() => _note = message);
      return;
    }
    ScaffoldMessenger.of(context)
      ..hideCurrentSnackBar()
      ..showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _reload() async {
    try {
      final s = await AppScope.of(context).api.vanDutyStatus();
      if (mounted) setState(() => _vans = s.vans);
    } on ApiException {
      // Keep the list we have.
    }
  }

  Future<void> _start(VanInfo van) async {
    final allowed = await AppScope.of(context).location.ensurePermission();
    if (!mounted) return;
    if (!allowed) {
      _snack('Turn on location for Ride Coop Driver to go on duty.');
      return;
    }
    final ok = await duty.start(van.id);
    if (!mounted) return;
    if (ok) {
      _awake(true);
    } else {
      _snack(duty.error ?? 'Could not go on duty. Please try again.');
      _reload();
    }
  }

  Future<void> _end() async {
    final sure = await showDialog<bool>(
          context: context,
          builder: (ctx) => AlertDialog(
            title: const Text('Go off duty?'),
            content: const Text('Riders will no longer see this van on the map.'),
            actions: [
              TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('Stay on duty')),
              FilledButton(key: const Key('van-off-confirm'), onPressed: () => Navigator.pop(ctx, true), child: const Text('Go off duty')),
            ],
          ),
        ) ??
        false;
    if (!sure || !mounted) return;
    final ok = await duty.end();
    if (!mounted) return;
    if (ok) {
      _awake(false);
      setState(() => _note = null);
      _reload();
    } else {
      _snack(duty.error ?? 'Could not go off duty. Check your connection and try again.');
    }
  }

  @override
  Widget build(BuildContext context) {
    final on = duty.active;
    return PopScope(
      // Leaving would stop sharing the van's position: go off duty first.
      canPop: !on,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) _snack('Go off duty before leaving this screen. You can lock the phone or switch apps while on duty.');
      },
      child: Scaffold(
        appBar: AppBar(title: Text(on ? 'On duty' : 'Van duty')),
        body: SafeArea(child: on ? _onDuty(duty.duty!) : _choose()),
      ),
    );
  }

  // ---------------------------------------------------------------- off duty: choose a van

  Widget _choose() {
    return RefreshIndicator(
      onRefresh: _reload,
      child: ListView(padding: const EdgeInsets.all(20), children: [
        const Text('Go on duty in a van', style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold)),
        const SizedBox(height: 8),
        const Text(
          'While you are on duty, riders see your van on its route and can rate it. Keep this phone in the van. '
          'You can lock the screen.',
          style: TextStyle(color: Colors.black54),
        ),
        if (duty.error != null)
          Padding(
            padding: const EdgeInsets.only(top: 12),
            child: Text(duty.error!, key: const Key('van-error'), style: const TextStyle(color: Brand.red)),
          ),
        const SizedBox(height: 16),
        if (_vans.isEmpty)
          const Padding(
            padding: EdgeInsets.only(top: 24),
            child: Text('No vans have been given to you yet. Ask the fleet owner to add you.', textAlign: TextAlign.center),
          ),
        for (final v in _vans)
          Card(
            key: Key('van-${v.plate}'),
            margin: const EdgeInsets.only(bottom: 12),
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
                Row(children: [
                  Expanded(child: Text(v.plate, style: const TextStyle(fontSize: 20, fontWeight: FontWeight.bold))),
                  Text(v.line, style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w600)),
                ]),
                if ((v.routeName ?? '').isNotEmpty) Text(v.routeName!, style: const TextStyle(color: Colors.black54)),
                if ((v.fleet ?? '').isNotEmpty || (v.label ?? '').isNotEmpty)
                  Text([if ((v.label ?? '').isNotEmpty) v.label, if ((v.fleet ?? '').isNotEmpty) v.fleet].join(' · '), style: const TextStyle(color: Colors.black54, fontSize: 13)),
                const SizedBox(height: 12),
                if (v.blocked != null)
                  Text(v.blocked!, key: Key('van-blocked-${v.plate}'), style: const TextStyle(color: Brand.red, fontWeight: FontWeight.w600))
                else
                  FilledButton(
                    key: Key('van-start-${v.plate}'),
                    onPressed: duty.busy ? null : () => _start(v),
                    child: Text(duty.busy ? 'Starting…' : 'Go on duty'),
                  ),
              ]),
            ),
          ),
      ]),
    );
  }

  // ---------------------------------------------------------------- on duty

  Widget _onDuty(VanDutyInfo d) {
    final fix = duty.lastFix;
    final me = fix == null ? null : LatLngPoint(fix.lat, fix.lng);
    final speed = duty.speedKmh;
    final over = d.speeding || (speed != null && d.speedLimitKmh > 0 && speed > d.speedLimitKmh);
    return Column(children: [
      Expanded(
        child: DriverMap(me: me, center: me ?? d.path?.first ?? const LatLngPoint(AppConfig.defaultLat, AppConfig.defaultLng), route: d.path),
      ),
      Material(
        elevation: 8,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 12),
          child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, mainAxisSize: MainAxisSize.min, children: [
            Text('${d.line} · ${d.plate}', key: const Key('van-title'), overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 18)),
            Text(d.direction ?? d.routeName ?? 'Start driving your route', key: const Key('van-direction'), style: const TextStyle(color: Colors.black54)),
            if (over)
              _banner(const Key('van-speeding'), Brand.red, Icons.speed, 'Slow down — the limit is ${d.speedLimitKmh} km/h. The fleet owner is told.')
            else if (d.offRoute)
              _banner(const Key('van-off-route'), Colors.orange.shade800, Icons.alt_route, 'You are off your route. The fleet owner is told.'),
            const SizedBox(height: 8),
            Row(children: [
              _stat(speed == null ? '—' : '${speed.round()}', 'km/h', const Key('van-speed'), color: over ? Brand.red : null),
              _stat(d.ratingCount == 0 ? '—' : '${d.rating!.toStringAsFixed(1)} ★', d.ratingCount == 1 ? '1 rating' : '${d.ratingCount} ratings', const Key('van-rating')),
              _stat(duty.gpsGood ? 'Good' : 'Weak', 'GPS', const Key('van-gps'), color: duty.gpsGood ? Colors.green.shade700 : Brand.red),
            ]),
            if (duty.error != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(duty.error!, key: const Key('van-error'), textAlign: TextAlign.center, style: const TextStyle(color: Brand.red, fontSize: 13)),
              )
            else if (_note != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(_note!, key: const Key('van-note'), textAlign: TextAlign.center, style: const TextStyle(fontSize: 13)),
              ),
            const SizedBox(height: 10),
            OutlinedButton(key: const Key('van-off'), onPressed: duty.busy ? null : _end, child: const Text('Go off duty')),
          ]),
        ),
      ),
    ]);
  }

  Widget _banner(Key key, Color color, IconData icon, String text) => Container(
        key: key,
        margin: const EdgeInsets.only(top: 8),
        padding: const EdgeInsets.all(10),
        decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(10)),
        child: Row(children: [
          Icon(icon, color: Colors.white),
          const SizedBox(width: 10),
          Expanded(child: Text(text, style: const TextStyle(color: Colors.white, fontWeight: FontWeight.w600))),
        ]),
      );

  Widget _stat(String value, String label, Key key, {Color? color}) => Expanded(
        child: Column(children: [
          Text(value, key: key, style: TextStyle(fontSize: 22, fontWeight: FontWeight.bold, color: color)),
          Text(label, style: const TextStyle(color: Colors.black54, fontSize: 12)),
        ]),
      );
}
