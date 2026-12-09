import 'package:geolocator/geolocator.dart';

import '../api/models.dart';

/// Why the phone gave no position.
enum LocationProblem {
  /// Location is switched off on the phone.
  off,

  /// The rider said no when asked; the app can ask again.
  denied,

  /// The rider said "don't ask again": only the phone's settings can change it.
  blocked,

  /// Location is on and allowed, but no position came back in time.
  noFix,
}

/// Device location. Returns null when unavailable or refused; [problem] then says why, so the app can ask the rider
/// to turn it on instead of guessing where they are.
class LocationService {
  /// Why the last [current] returned null (null after a good fix).
  LocationProblem? problem;

  Future<LatLngPoint?> current() async {
    try {
      if (!await Geolocator.isLocationServiceEnabled()) {
        problem = LocationProblem.off;
        return null;
      }
      var permission = await Geolocator.checkPermission();
      if (permission == LocationPermission.denied) {
        permission = await Geolocator.requestPermission();
      }
      if (permission == LocationPermission.denied || permission == LocationPermission.deniedForever) {
        problem = permission == LocationPermission.denied ? LocationProblem.denied : LocationProblem.blocked;
        return null;
      }
      final p = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(accuracy: LocationAccuracy.high, timeLimit: Duration(seconds: 12)),
      );
      problem = null;
      return LatLngPoint(p.latitude, p.longitude);
    } catch (_) {
      problem = LocationProblem.noFix;
      return null;
    }
  }

  /// Takes the rider to where the problem is fixed: the phone's location switch, or this app's permissions. A plain
  /// "no" is asked again by [current] itself, so nothing is opened for it.
  Future<void> fix() async {
    try {
      switch (problem) {
        case LocationProblem.off:
          await Geolocator.openLocationSettings();
        case LocationProblem.blocked:
          await Geolocator.openAppSettings();
        case LocationProblem.denied:
        case LocationProblem.noFix:
        case null:
          break;
      }
    } catch (_) {
      // Settings could not be opened: the rider can still type a pickup.
    }
  }
}

/// Fixed location, for tests. With no [point], [why] is the problem reported.
class FixedLocationService extends LocationService {
  FixedLocationService(this.point, {this.why = LocationProblem.off});
  LatLngPoint? point;
  LocationProblem why;
  int fixes = 0;

  @override
  Future<LatLngPoint?> current() async {
    problem = point == null ? why : null;
    return point;
  }

  @override
  Future<void> fix() async => fixes++;
}
