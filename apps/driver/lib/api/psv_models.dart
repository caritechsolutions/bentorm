import 'models.dart';

double _d(dynamic v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;

/// A drive being recorded (or already recorded) with the route learner.
class RouteRecording {
  const RouteRecording({
    required this.id,
    required this.status,
    this.operator,
    this.number,
    this.name,
    this.direction,
    required this.pointCount,
    required this.distanceM,
    required this.stops,
    required this.full,
  });

  final String id;
  final String status; // recording | finished | discarded
  final String? operator;
  final String? number;
  final String? name;
  final String? direction;
  final int pointCount;
  final int distanceM;
  final List<({LatLngPoint at, String? name})> stops;

  /// The recording holds as many points as it can; finish it and start another.
  final bool full;

  bool get isOpen => status == 'recording';

  String get label => [if ((number ?? '').isNotEmpty) number, if ((name ?? '').isNotEmpty) name].join(' · ');

  factory RouteRecording.fromJson(Map<String, dynamic> j) => RouteRecording(
        id: '${j['id']}',
        status: '${j['status']}',
        operator: j['operator'] as String?,
        number: j['number'] as String?,
        name: j['name'] as String?,
        direction: j['direction'] as String?,
        pointCount: (j['point_count'] as num?)?.toInt() ?? 0,
        distanceM: (j['distance_m'] as num?)?.toInt() ?? 0,
        stops: ((j['stops'] as List?) ?? const [])
            .map((s) => (at: LatLngPoint(_d((s as Map)['lat']), _d(s['lng'])), name: s['name'] as String?))
            .toList(),
        full: j['full'] == true,
      );
}

/// Whether this account may use the route learner, and any drive still being recorded.
class LearnerStatus {
  const LearnerStatus({required this.enabled, this.recording, this.operators = const {}});

  final bool enabled;
  final RouteRecording? recording;

  /// Vehicle types to choose from: key → label.
  final Map<String, String> operators;

  factory LearnerStatus.fromJson(Map<String, dynamic> j) => LearnerStatus(
        enabled: j['enabled'] == true,
        recording: j['recording'] is Map ? RouteRecording.fromJson((j['recording'] as Map).cast<String, dynamic>()) : null,
        operators: j['operators'] is Map ? (j['operators'] as Map).map((k, v) => MapEntry('$k', '$v')) : const {},
      );
}

/// A fleet's van this driver may take out on its route.
class VanInfo {
  const VanInfo({required this.id, required this.plate, required this.line, this.label, this.fleet, this.routeName, this.blocked});

  final String id;
  final String plate;

  /// "ZR 11"
  final String line;
  final String? label;
  final String? fleet;
  final String? routeName;

  /// Why it can't go out right now, in words; null when it can.
  final String? blocked;

  factory VanInfo.fromJson(Map<String, dynamic> j) => VanInfo(
        id: '${j['id']}',
        plate: '${j['plate']}',
        line: '${j['line'] ?? ''}',
        label: j['label'] as String?,
        fleet: j['fleet'] as String?,
        routeName: j['route_name'] as String?,
        blocked: j['blocked'] as String?,
      );
}

/// One direction of the van's route, for the map.
class VanRouteLine {
  const VanRouteLine({required this.id, this.direction, required this.path});

  final String id;
  final String? direction;
  final List<LatLngPoint> path;

  factory VanRouteLine.fromJson(Map<String, dynamic> j) => VanRouteLine(
        id: '${j['id']}',
        direction: j['direction'] as String?,
        path: ((j['path'] as List?) ?? const []).whereType<List>().where((p) => p.length >= 2).map((p) => LatLngPoint(_d(p[0]), _d(p[1]))).toList(),
      );
}

/// The driver on the road in a van.
class VanDutyInfo {
  const VanDutyInfo({
    required this.id,
    required this.vanId,
    required this.plate,
    required this.line,
    this.fleet,
    this.routeId,
    this.direction,
    this.routeName,
    this.routes = const [],
    this.speedKmh,
    required this.speedLimitKmh,
    this.speeding = false,
    this.offRoute = false,
    this.distanceM = 0,
    this.rating,
    this.ratingCount = 0,
  });

  final String id;
  final String vanId;
  final String plate;
  final String line;
  final String? fleet;

  /// The direction the server reckons the van is travelling (null until it has moved).
  final String? routeId;
  final String? direction;
  final String? routeName;
  final List<VanRouteLine> routes;
  final double? speedKmh;
  final int speedLimitKmh;
  final bool speeding;
  final bool offRoute;
  final int distanceM;
  final double? rating;
  final int ratingCount;

  /// The line of the direction being driven, or the first one before the van has moved.
  List<LatLngPoint>? get path {
    if (routes.isEmpty) return null;
    final now = routes.where((r) => r.id == routeId);
    final line = (now.isEmpty ? routes.first : now.first).path;
    return line.length > 1 ? line : null;
  }

  factory VanDutyInfo.fromJson(Map<String, dynamic> j) {
    final van = (j['van'] as Map?)?.cast<String, dynamic>() ?? const {};
    final route = (j['route'] as Map?)?.cast<String, dynamic>();
    return VanDutyInfo(
      id: '${j['id']}',
      vanId: '${van['id']}',
      plate: '${van['plate'] ?? ''}',
      line: '${van['line'] ?? ''}',
      fleet: van['fleet'] as String?,
      routeId: route == null ? null : '${route['id']}',
      direction: route?['direction'] as String?,
      routeName: route?['name'] as String?,
      routes: ((j['routes'] as List?) ?? const []).whereType<Map>().map((r) => VanRouteLine.fromJson(r.cast<String, dynamic>())).toList(),
      speedKmh: (j['speed_kmh'] as num?)?.toDouble(),
      speedLimitKmh: (j['speed_limit_kmh'] as num?)?.toInt() ?? 0,
      speeding: j['speeding'] == true,
      offRoute: j['off_route'] == true,
      distanceM: (j['distance_m'] as num?)?.toInt() ?? 0,
      rating: (j['rating'] as num?)?.toDouble(),
      ratingCount: (j['rating_count'] as num?)?.toInt() ?? 0,
    );
  }
}

/// The vans this driver may take out, and the duty they are on (if any).
class VanDutyStatus {
  const VanDutyStatus({this.vans = const [], this.duty});

  final List<VanInfo> vans;
  final VanDutyInfo? duty;

  /// "Van duty" shows in the menu only for drivers a fleet has given a van.
  bool get enabled => vans.isNotEmpty || duty != null;

  factory VanDutyStatus.fromJson(Map<String, dynamic> j) => VanDutyStatus(
        vans: ((j['vans'] as List?) ?? const []).whereType<Map>().map((v) => VanInfo.fromJson(v.cast<String, dynamic>())).toList(),
        duty: j['duty'] is Map ? VanDutyInfo.fromJson((j['duty'] as Map).cast<String, dynamic>()) : null,
      );
}
