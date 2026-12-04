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
