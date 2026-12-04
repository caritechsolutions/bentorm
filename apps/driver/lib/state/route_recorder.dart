import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/foundation.dart';
import 'package:ridecoop_core/ridecoop_core.dart';

import '../api/driver_api.dart';
import '../api/models.dart';
import '../api/psv_models.dart';
import 'location.dart';

/// Records a drive for the route learner: keeps the GPS readings worth keeping and uploads them in batches, so a
/// dropped connection only delays the upload. The server holds the recording; this holds what hasn't arrived yet.
class RouteRecorder extends ChangeNotifier {
  RouteRecorder(this.api, this.location);

  final DriverApi api;
  final LocationService location;

  /// Readings worse than this aren't kept (tunnels, just after switching GPS on).
  static const maxAccuracyM = 50.0;

  /// A reading is kept when the vehicle has moved at least this far since the last one kept.
  static const minMoveM = 5.0;
  static const batchSize = 200;
  static const uploadEvery = Duration(seconds: 8);

  RouteRecording? recording;

  /// The line so far, for the map.
  final List<LatLngPoint> line = [];

  /// Metres driven in this recording.
  double distanceM = 0;
  TimedFix? lastFix;
  String? error;
  bool busy = false;

  final List<Map<String, dynamic>> _pending = [];
  int _acked = 0;
  bool _uploading = false;
  bool _startedStream = false;
  StreamSubscription<TimedFix>? _sub;
  Timer? _timer;

  bool get active => recording?.isOpen ?? false;
  int get waiting => _pending.length;
  int get points => _acked + _pending.length;

  /// Is the GPS good enough to record right now?
  bool get gpsGood => lastFix != null && lastFix!.accuracy <= maxAccuracyM && DateTime.now().difference(lastFix!.at).inSeconds < 20;

  Future<void> start({String? operator, String? number, String? name, String? direction}) async {
    await _guard(() async {
      final r = await api.startRecording(operator: operator, number: number, name: name, direction: direction);
      _begin(r);
    });
  }

  /// Carries on a recording the server still has open (the app was closed part-way).
  void resume(RouteRecording r) {
    _begin(r);
    notifyListeners();
  }

  void _begin(RouteRecording r) {
    recording = r;
    _acked = r.pointCount;
    distanceM = r.distanceM.toDouble();
    line.clear();
    _pending.clear();
    _listen();
  }

  void _listen() {
    _sub ??= location.fixes.listen(_onFix);
    _timer ??= Timer.periodic(uploadEvery, (_) {
      // Going offline in the driver app stops the location stream; a recording needs it back.
      if (active && !location.running) _startStream();
      flush();
    });
    if (!location.running) _startStream();
  }

  void _startStream() {
    _startedStream = true;
    location.startBackground(title: 'Recording a route', text: 'Ride Coop Driver is recording this drive for the route learner.');
  }

  void _onFix(TimedFix f) {
    lastFix = f;
    if (active && f.accuracy <= maxAccuracyM) {
      final here = LatLngPoint(f.lat, f.lng);
      final moved = line.isEmpty ? double.infinity : metresBetween(line.last, here);
      if (moved >= minMoveM) {
        if (line.isNotEmpty) distanceM += moved;
        line.add(here);
        _pending.add({'lat': f.lat, 'lng': f.lng, 't': f.at.millisecondsSinceEpoch ~/ 1000, 'accuracy': double.parse(f.accuracy.toStringAsFixed(1))});
      }
    }
    notifyListeners();
  }

  /// Sends what is waiting. Safe to call at any time; a failure leaves the readings for the next try.
  Future<bool> flush() async {
    final r = recording;
    if (r == null || !r.isOpen || _uploading || _pending.isEmpty) return _pending.isEmpty;
    _uploading = true;
    try {
      while (_pending.isNotEmpty) {
        final batch = _pending.take(batchSize).toList();
        final updated = await api.sendRecordingPoints(r.id, _acked, batch);
        _pending.removeRange(0, batch.length);
        _acked += batch.length;
        recording = updated;
        error = null;
        if (updated.full) {
          _pending.clear();
          error = 'This recording is full. Finish it and start another for the rest of the route.';
          break;
        }
      }
      return true;
    } on ApiException catch (e) {
      // 409: the recording was closed elsewhere; nothing more can be added.
      if (e.status == 409 || e.status == 404) {
        _pending.clear();
        recording = null;
        _stop();
        error = 'This recording has ended.';
      } else {
        error = e.status == 0 ? 'No connection — the drive is kept on this phone and sent when it returns.' : e.message;
      }
      return false;
    } finally {
      _uploading = false;
      notifyListeners();
    }
  }

  /// Marks a stop where the vehicle is now.
  Future<bool> markStop({String? name}) async {
    final r = recording;
    final at = lastFix;
    if (r == null || at == null) {
      error = 'Waiting for GPS — try again in a moment.';
      notifyListeners();
      return false;
    }
    return _guard(() async => recording = await api.markRecordingStop(r.id, at.lat, at.lng, name: name));
  }

  Future<bool> undoStop() async {
    final r = recording;
    if (r == null) return false;
    return _guard(() async => recording = await api.undoRecordingStop(r.id));
  }

  /// Uploads the rest and closes the recording. False (and it stays open) when the last readings couldn't be sent.
  Future<bool> finish() async {
    final r = recording;
    if (r == null) return false;
    if (!await flush() && _pending.isNotEmpty) return false;

    return _guard(() async {
      recording = await api.finishRecording(r.id);
      _stop();
    });
  }

  Future<bool> discard() async {
    final r = recording;
    if (r == null) return false;
    return _guard(() async {
      recording = await api.discardRecording(r.id);
      _pending.clear();
      _stop();
    });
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

  void _stop() {
    _timer?.cancel();
    _timer = null;
    _sub?.cancel();
    _sub = null;
    // Leave the stream alone if the driver app is using it (online for rides).
    if (_startedStream && keepStream?.call() != true) location.stopBackground();
    _startedStream = false;
  }

  /// Set by the screen: true while the driver is online for rides, so the location stream must stay on.
  bool Function()? keepStream;

  @override
  void dispose() {
    _stop();
    super.dispose();
  }

  /// Metres between two points (flat approximation, fine at this scale).
  static double metresBetween(LatLngPoint a, LatLngPoint b) {
    final x = (b.lng - a.lng) * 111320 * math.cos((a.lat + b.lat) / 2 * math.pi / 180);
    final y = (b.lat - a.lat) * 111320;
    return math.sqrt(x * x + y * y);
  }
}
