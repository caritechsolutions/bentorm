import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:ridecoop_core/ridecoop_core.dart';

import '../api/driver_api.dart';
import '../api/psv_models.dart';
import 'location.dart';

/// On duty in a fleet's van: reports where the van is every few seconds, so riders see it on its route and the
/// owner sees it on the fleet map. Readings that couldn't be sent wait on the phone until the connection returns.
class VanDuty extends ChangeNotifier {
  VanDuty(this.api, this.location);

  final DriverApi api;
  final LocationService location;

  static const sendEvery = Duration(seconds: 5);

  /// Readings worse than this aren't sent (tunnels, just after switching GPS on).
  static const maxAccuracyM = 80.0;

  /// The most readings kept while there is no connection; older ones are dropped (the van's latest place matters).
  static const maxWaiting = 120;

  VanDutyInfo? duty;
  TimedFix? lastFix;
  String? error;
  bool busy = false;

  final List<Map<String, dynamic>> _pending = [];
  bool _sending = false;
  bool _startedStream = false;
  StreamSubscription<TimedFix>? _sub;
  Timer? _timer;

  bool get active => duty != null;
  int get waiting => _pending.length;

  /// Is the GPS good enough right now?
  bool get gpsGood => lastFix != null && lastFix!.accuracy <= maxAccuracyM && DateTime.now().difference(lastFix!.at).inSeconds < 20;

  /// Speed to show the driver: the phone's own reading when it has one, otherwise the server's.
  double? get speedKmh {
    final s = lastFix?.speed;
    return s != null && s >= 0 ? s * 3.6 : duty?.speedKmh;
  }

  /// Set by the screen: true while the driver is online for rides, so the location stream must stay on.
  bool Function()? keepStream;

  Future<bool> start(String vanId) => _guard(() async {
        duty = await api.startVanDuty(vanId);
        _listen();
      });

  /// Carries on a duty the server still has open (the app was closed while on the road).
  void resume(VanDutyInfo d) {
    duty = d;
    _listen();
    notifyListeners();
  }

  Future<bool> end() async {
    await flush();
    return _guard(() async {
      await api.endVanDuty();
      _off();
    });
  }

  void _listen() {
    _sub ??= location.fixes.listen(_onFix);
    _timer ??= Timer.periodic(sendEvery, (_) {
      // Going offline for rides stops the location stream; duty needs it back.
      if (active && !location.running) _startStream();
      flush();
    });
    if (!location.running) _startStream();
  }

  void _startStream() {
    _startedStream = true;
    location.startBackground(title: 'On duty', text: 'Ride Coop Driver is sharing where your van is.');
  }

  void _onFix(TimedFix f) {
    lastFix = f;
    if (active && f.accuracy <= maxAccuracyM) {
      _pending.add({
        'lat': f.lat,
        'lng': f.lng,
        't': f.at.millisecondsSinceEpoch ~/ 1000,
        'accuracy': double.parse(f.accuracy.toStringAsFixed(1)),
        if (f.speed != null && f.speed! >= 0) 'speed': double.parse(f.speed!.toStringAsFixed(1)),
        if (f.heading != null && f.heading! >= 0) 'heading': f.heading!.round(),
      });
      if (_pending.length > maxWaiting) _pending.removeRange(0, _pending.length - maxWaiting);
    }
    notifyListeners();
  }

  /// Sends what is waiting. Safe to call at any time; a failure leaves the readings for the next try.
  Future<void> flush() async {
    if (!active || _sending || _pending.isEmpty) return;
    _sending = true;
    final batch = List.of(_pending);
    try {
      final updated = await api.sendVanDutyPoints(batch);
      _pending.removeRange(0, batch.length.clamp(0, _pending.length));
      if (active) duty = updated;
      error = null;
    } on ApiException catch (e) {
      if (e.status == 409 || e.status == 403 || e.status == 404) {
        // Taken off duty elsewhere: the owner took the van back, or the phone was quiet too long.
        _off();
        error = 'You have been taken off duty. Go on duty again when you are ready.';
      } else if (e.status == 422) {
        _pending.clear();
      } else {
        error = e.status == 0 ? 'No connection — your position is sent when it returns.' : e.message;
      }
    } finally {
      _sending = false;
      notifyListeners();
    }
  }

  Future<bool> _guard(Future<void> Function() run) async {
    busy = true;
    error = null;
    notifyListeners();
    try {
      await run();
      return true;
    } on ApiException catch (e) {
      error = e.status == 0 ? 'No connection. Please try again.' : e.message;
      return false;
    } finally {
      busy = false;
      notifyListeners();
    }
  }

  void _off() {
    duty = null;
    _pending.clear();
    _timer?.cancel();
    _timer = null;
    _sub?.cancel();
    _sub = null;
    // Leave the stream alone if the driver app is using it (online for rides).
    if (_startedStream && keepStream?.call() != true) location.stopBackground();
    _startedStream = false;
  }

  @override
  void dispose() {
    _timer?.cancel();
    _sub?.cancel();
    if (_startedStream && keepStream?.call() != true) location.stopBackground();
    super.dispose();
  }
}
