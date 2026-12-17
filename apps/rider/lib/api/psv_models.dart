import 'dart:ui' show Color;

import 'models.dart';

double _d(dynamic v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;
int _i(dynamic v) => v is num ? v.round() : int.tryParse('$v') ?? 0;
Map<String, dynamic> _m(dynamic v) => (v as Map).cast<String, dynamic>();
List<LatLngPoint> _path(dynamic v) => [
      for (final p in (v as List?) ?? const [])
        if (p is List && p.length >= 2) LatLngPoint(_d(p[0]), _d(p[1])),
    ];

/// "06:05" → "6:05 am", "18:30" → "6:30 pm". Anything else is returned as it is.
String psvClock(String hhmm) {
  final parts = hhmm.split(':');
  final h = parts.length == 2 ? int.tryParse(parts[0]) : null;
  if (h == null || h < 0 || h > 23) return hhmm;
  final hour = h % 12 == 0 ? 12 : h % 12;
  return '$hour:${parts[1]} ${h < 12 ? 'am' : 'pm'}';
}

/// The departures (from the first stop) on a set of days: "Mon – Fri" → ["6:00 am", …].
class PsvTimetableDays {
  const PsvTimetableDays(this.days, this.times);
  final String days;
  final List<String> times;

  factory PsvTimetableDays.fromJson(Map<String, dynamic> j) =>
      PsvTimetableDays('${j['days'] ?? ''}', [for (final t in (j['times'] as List?) ?? const []) psvClock('$t')]);
}

Color _color(dynamic v) {
  final hex = '$v'.replaceFirst('#', '');
  final n = int.tryParse(hex.length == 6 ? 'FF$hex' : hex, radix: 16);
  return Color(n ?? 0xFF475569);
}

/// A bus or van route (one direction of travel).
class PsvRouteInfo {
  const PsvRouteInfo({
    required this.id,
    required this.operator,
    required this.operatorLabel,
    required this.number,
    required this.name,
    this.direction,
    required this.color,
    required this.fare,
    required this.currency,
    required this.hailAnywhere,
    this.headwayMinutes,
    this.hours,
    this.lengthM = 0,
    this.path = const [],
    this.stopCount = 0,
    this.stops = const [],
    this.notes,
    this.scheduled = false,
    this.timetable = const [],
  });

  final String id;
  final String operator; // transport_board | minibus | zr
  final String operatorLabel;
  final String number;
  final String name;
  final String? direction;
  final Color color;
  final double fare;
  final String currency;

  /// Can be flagged down anywhere along the road (ZRs, minibuses); otherwise riders board at stops.
  final bool hailAnywhere;
  final int? headwayMinutes;
  final String? hours;
  final int lengthM;
  final List<LatLngPoint> path;
  final int stopCount;
  final List<PsvPoint> stops;
  final String? notes;

  /// Runs to a timetable (Transport Board buses): waits are until the next departure, not a guess.
  final bool scheduled;
  final List<PsvTimetableDays> timetable;

  bool get isBus => operator == 'transport_board';

  factory PsvRouteInfo.fromJson(Map<String, dynamic> j) {
    final stops = j['stops'];
    return PsvRouteInfo(
      id: '${j['id']}',
      operator: '${j['operator']}',
      operatorLabel: '${j['operator_label'] ?? 'Bus'}',
      number: '${j['number'] ?? ''}',
      name: '${j['name'] ?? ''}',
      direction: j['direction'] as String?,
      color: _color(j['color']),
      fare: _d(j['fare']),
      currency: '${j['currency'] ?? 'BBD'}',
      hailAnywhere: j['hail_anywhere'] != false,
      headwayMinutes: j['headway_minutes'] == null ? null : _i(j['headway_minutes']),
      hours: j['hours'] as String?,
      lengthM: _i(j['length_m']),
      path: _path(j['path']),
      stopCount: stops is List ? stops.length : _i(stops),
      stops: stops is List ? [for (final s in stops) PsvPoint.fromJson(_m(s))] : const [],
      notes: j['notes'] as String?,
      scheduled: j['scheduled'] == true,
      timetable: [for (final d in (j['timetable'] as List?) ?? const []) if (d is Map) PsvTimetableDays.fromJson(_m(d))],
    );
  }
}

class PsvPoint {
  const PsvPoint(this.lat, this.lng, [this.name]);
  final double lat;
  final double lng;
  final String? name;

  LatLngPoint get at => LatLngPoint(lat, lng);

  factory PsvPoint.fromJson(Map<String, dynamic> j) => PsvPoint(_d(j['lat']), _d(j['lng']), j['name'] as String?);
}

/// One part of a suggested journey: a walk, or a ride on one route.
class PsvLeg {
  const PsvLeg({
    required this.isRide,
    this.purpose,
    required this.distanceM,
    required this.minutes,
    required this.path,
    this.route,
    this.board,
    this.alight,
    this.to,
    this.waitMinutes = 0,
    this.stops = 0,
    this.departsAt,
    this.live,
  });

  final bool isRide;

  /// Walks: to_route | change | to_destination
  final String? purpose;
  final int distanceM;
  final int minutes;
  final List<LatLngPoint> path;
  final PsvRouteInfo? route;
  final PsvPoint? board;
  final PsvPoint? alight;
  final PsvPoint? to;
  final int waitMinutes;

  /// Stops passed between boarding and getting off.
  final int stops;

  /// On a timetabled route: when the vehicle is due where the rider gets on ("6:05 am").
  final String? departsAt;

  /// A van that is on the road and coming to where the rider gets on.
  final PsvLiveVan? live;

  factory PsvLeg.fromJson(Map<String, dynamic> j) => PsvLeg(
        isRide: j['type'] == 'ride',
        purpose: j['purpose'] as String?,
        distanceM: _i(j['distance_m']),
        minutes: _i(j['minutes']),
        path: _path(j['path']),
        route: j['route'] is Map ? PsvRouteInfo.fromJson(_m(j['route'])) : null,
        board: j['board'] is Map ? PsvPoint.fromJson(_m(j['board'])) : null,
        alight: j['alight'] is Map ? PsvPoint.fromJson(_m(j['alight'])) : null,
        to: j['to'] is Map ? PsvPoint.fromJson(_m(j['to'])) : null,
        waitMinutes: _i(j['wait_minutes']),
        stops: _i(j['stops']),
        departsAt: j['departs_at'] is String ? psvClock(j['departs_at'] as String) : null,
        live: j['live'] is Map ? PsvLiveVan.fromJson(_m(j['live'])) : null,
      );
}

/// One way of making the journey.
class PsvOption {
  const PsvOption({
    required this.id,
    required this.summary,
    required this.minutes,
    required this.walkM,
    required this.fare,
    required this.currency,
    required this.transfers,
    required this.running,
    required this.legs,
  });

  final String id;
  final String summary;
  final int minutes;
  final int walkM;
  final double fare;
  final String currency;
  final int transfers;

  /// False when a route in it isn't running at this time of day.
  final bool running;
  final List<PsvLeg> legs;

  List<PsvLeg> get rides => legs.where((l) => l.isRide).toList();

  factory PsvOption.fromJson(Map<String, dynamic> j) => PsvOption(
        id: '${j['id']}',
        summary: '${j['summary'] ?? ''}',
        minutes: _i(j['minutes']),
        walkM: _i(j['walk_m']),
        fare: _d(j['fare']),
        currency: '${j['currency'] ?? 'BBD'}',
        transfers: _i(j['transfers']),
        running: j['running'] != false,
        legs: [for (final l in (j['legs'] as List?) ?? const []) PsvLeg.fromJson(_m(l))],
      );
}

class PsvPlan {
  const PsvPlan({required this.options, this.walkMinutes, this.walkM, this.message});

  final List<PsvOption> options;

  /// Set when the whole trip is short enough to walk.
  final int? walkMinutes;
  final int? walkM;

  /// Why there are no suggestions.
  final String? message;

  factory PsvPlan.fromJson(Map<String, dynamic> j) => PsvPlan(
        options: [for (final o in (j['options'] as List?) ?? const []) PsvOption.fromJson(_m(o))],
        walkMinutes: j['walk'] is Map ? _i((j['walk'] as Map)['minutes']) : null,
        walkM: j['walk'] is Map ? _i((j['walk'] as Map)['distance_m']) : null,
        message: j['message'] as String?,
      );
}

/// A van (ZR or minibus) that is on the road now.
class PsvVan {
  const PsvVan({
    required this.id,
    required this.plate,
    required this.line,
    this.label,
    this.routeId,
    this.direction,
    required this.at,
    this.speedKmh,
    this.rating,
    this.ratingCount = 0,
    this.awayM,
  });

  final String id;
  final String plate;

  /// "ZR 11"
  final String line;

  /// The name painted on the van, if it has one.
  final String? label;

  /// The direction of its route it is travelling (null until it has moved).
  final String? routeId;
  final String? direction;
  final LatLngPoint at;
  final double? speedKmh;
  final double? rating;
  final int ratingCount;

  /// How far it is from the rider, when the rider's position was sent.
  final int? awayM;

  /// "4.5 ★ (12)" or "No ratings yet"
  String get ratingLabel => ratingCount == 0 || rating == null ? 'No ratings yet' : '${rating!.toStringAsFixed(1)} ★ ($ratingCount)';

  factory PsvVan.fromJson(Map<String, dynamic> j) => PsvVan(
        id: '${j['id']}',
        plate: '${j['plate'] ?? ''}',
        line: '${j['line'] ?? ''}',
        label: j['label'] as String?,
        routeId: j['route'] as String?,
        direction: j['direction'] as String?,
        at: LatLngPoint(_d(j['lat']), _d(j['lng'])),
        speedKmh: (j['speed_kmh'] as num?)?.toDouble(),
        rating: (j['rating'] as num?)?.toDouble(),
        ratingCount: _i(j['rating_count']),
        awayM: j['away_m'] is num ? _i(j['away_m']) : null,
      );
}

/// The van coming to the rider's boarding point, in a journey suggestion.
class PsvLiveVan {
  const PsvLiveVan({required this.van, required this.awayM, required this.etaMinutes});

  final PsvVan van;
  final int awayM;
  final int etaMinutes;

  factory PsvLiveVan.fromJson(Map<String, dynamic> j) => PsvLiveVan(van: PsvVan.fromJson(_m(j['van'])), awayM: _i(j['away_m']), etaMinutes: _i(j['eta_minutes']));
}
