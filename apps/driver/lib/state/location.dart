import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:geolocator/geolocator.dart';

import '../api/models.dart';

typedef Fix = ({double lat, double lng, double? heading, double? speed});

/// One GPS reading from the background stream (route learner, van duty). Speed is in metres a second.
typedef TimedFix = ({double lat, double lng, double accuracy, DateTime at, double? speed, double? heading});

/// Device location. Returns null when unavailable or refused.
class LocationService {
  StreamSubscription<Position>? _stream;
  Position? _last;
  final _fixes = StreamController<TimedFix>.broadcast();

  /// Every reading of the background stream while it runs (see [startBackground]).
  Stream<TimedFix> get fixes => _fixes.stream;

  /// Is the background stream running?
  bool get running => _stream != null;

  /// While online: a continuous location stream run as an Android foreground service (with its own
  /// "You're online" notification), so pings keep going when the driver switches to another app or locks
  /// the screen. Started while the app is in front, it needs only the usual "while using the app" permission.
  Future<void> startBackground({
    String title = 'You\'re online',
    String text = 'Ride Coop Driver is sharing your location to find you rides.',
  }) async {
    if (_stream != null) return;
    try {
      final settings = defaultTargetPlatform == TargetPlatform.android
          ? AndroidSettings(
              accuracy: LocationAccuracy.high,
              distanceFilter: 0,
              intervalDuration: const Duration(seconds: 4),
              foregroundNotificationConfig: ForegroundNotificationConfig(
                notificationTitle: title,
                notificationText: text,
                notificationChannelName: 'Online status',
                enableWakeLock: true,
                setOngoing: true,
              ),
            )
          : const LocationSettings(accuracy: LocationAccuracy.high, distanceFilter: 0);
      _stream = Geolocator.getPositionStream(locationSettings: settings).listen((p) {
        _last = p;
        _fixes.add((
          lat: p.latitude,
          lng: p.longitude,
          accuracy: p.accuracy,
          at: p.timestamp,
          // The phone reports 0 accuracy when it has no speed or heading of its own.
          speed: p.speedAccuracy > 0 || p.speed > 0 ? p.speed : null,
          heading: p.headingAccuracy > 0 || p.heading > 0 ? p.heading : null,
        ));
      }, onError: (Object _) {});
    } catch (_) {
      _stream = null;
    }
  }

  Future<void> stopBackground() async {
    await _stream?.cancel();
    _stream = null;
    _last = null;
  }

  Future<Fix?> current() async {
    final recent = _last;
    if (recent != null && DateTime.now().difference(recent.timestamp).inSeconds < 15) {
      return (lat: recent.latitude, lng: recent.longitude, heading: recent.heading, speed: recent.speed);
    }
    try {
      if (!await Geolocator.isLocationServiceEnabled()) return null;
      var permission = await Geolocator.checkPermission();
      if (permission == LocationPermission.denied) {
        permission = await Geolocator.requestPermission();
      }
      if (permission == LocationPermission.denied || permission == LocationPermission.deniedForever) return null;
      final p = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 10)),
      );
      return (lat: p.latitude, lng: p.longitude, heading: p.heading, speed: p.speed);
    } catch (_) {
      return null;
    }
  }

  /// Is location permission granted (asking if needed)? Online drivers must share location.
  Future<bool> ensurePermission() async => (await current()) != null;
}

/// Fixed location, for tests.
class FixedLocationService extends LocationService {
  FixedLocationService(this.point);
  LatLngPoint? point;
  bool _running = false;

  @override
  bool get running => _running;

  @override
  Future<void> startBackground({String title = '', String text = ''}) async => _running = true;

  @override
  Future<void> stopBackground() async => _running = false;

  /// Feeds a reading into [fixes], as the phone's GPS would.
  void emit(double lat, double lng, {double accuracy = 5, DateTime? at, double? speed, double? heading}) {
    point = LatLngPoint(lat, lng);
    _fixes.add((lat: lat, lng: lng, accuracy: accuracy, at: at ?? DateTime.now(), speed: speed, heading: heading));
  }

  @override
  Future<Fix?> current() async => point == null ? null : (lat: point!.lat, lng: point!.lng, heading: 90.0, speed: 0.0);
}
