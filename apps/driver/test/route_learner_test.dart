import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:ridecoop_driver/api/psv_models.dart';

import 'support/fake_server.dart';

Map<String, dynamic> recordingJson({String status = 'recording', int points = 0, int distance = 0, List<Map<String, dynamic>> stops = const [], bool full = false}) => {
      'id': '01psvrec000000000000000001',
      'status': status,
      'operator': 'zr',
      'number': '11',
      'name': 'Bridgetown – Oistins',
      'direction': 'To Oistins',
      'point_count': points,
      'distance_m': distance,
      'stops': stops,
      'full': full,
      'started_at': '2026-12-04T10:00:00+00:00',
      'finished_at': null,
    };

Map<String, dynamic> learner({bool enabled = true, Map<String, dynamic>? recording}) => {
      'enabled': enabled,
      'recording': recording,
      'operators': {'transport_board': 'Transport Board bus', 'minibus': 'Minibus', 'zr': 'ZR van'},
    };

void main() {
  test('learner status parses', () {
    final s = LearnerStatus.fromJson(learner(recording: recordingJson(points: 12, distance: 640, stops: [
      {'lat': 13.09, 'lng': -59.61, 'name': 'Bay Street'}
    ])));
    expect([s.enabled, s.operators['zr'], s.recording!.isOpen, s.recording!.pointCount, s.recording!.stops.single.name], [true, 'ZR van', true, 12, 'Bay Street']);
    expect(s.recording!.label, '11 · Bridgetown – Oistins');
    expect(LearnerStatus.fromJson(const {'enabled': false, 'recording': null}).enabled, isFalse);
  });

  testWidgets('drivers who are not route mappers never see the route learner', (tester) async {
    final server = driverServer()..on('GET /psv/learner', learner(enabled: false));
    final app = await pumpDriverApp(tester, server);
    await tester.tap(find.byIcon(Icons.menu));
    await settle(tester);
    expect(find.byKey(const Key('drawer-learner')), findsNothing);
    await unmount(tester, app);
  });

  testWidgets('record a route: start, drive, mark stops, finish', (tester) async {
    const id = '01psvrec000000000000000001';
    var points = 0;
    final stops = <Map<String, dynamic>>[];
    final server = driverServer()
      ..on('GET /psv/learner', learner())
      ..handle('POST /psv/learner/recordings', (_) => recordingJson())
      ..handle('POST /psv/learner/recordings/$id/points', (req) {
        final body = jsonDecode(req.body) as Map<String, dynamic>;
        // The server skips what it already has, exactly as the real one does.
        final offset = body['offset'] as int;
        final sent = (body['points'] as List).length;
        if (offset + sent > points) points = offset + sent;
        return recordingJson(points: points, distance: points * 55, stops: stops);
      })
      ..handle('POST /psv/learner/recordings/$id/stops', (req) {
        final body = jsonDecode(req.body) as Map<String, dynamic>;
        stops.add({'lat': body['lat'], 'lng': body['lng'], 'name': body['name']});
        return recordingJson(points: points, stops: stops);
      })
      ..handle('DELETE /psv/learner/recordings/$id/stops/last', (_) {
        stops.removeLast();
        return recordingJson(points: points, stops: stops);
      })
      ..handle('POST /psv/learner/recordings/$id/finish', (_) => recordingJson(status: 'finished', points: points, distance: 1100, stops: stops));
    final app = await pumpDriverApp(tester, server);

    await tester.tap(find.byIcon(Icons.menu));
    await settle(tester);
    await tapKey(tester, 'drawer-learner');
    expect(find.text('Record a route by driving it'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('learner-number')), '11');
    await tester.enterText(find.byKey(const Key('learner-name')), 'Bridgetown – Oistins');
    await tapKey(tester, 'learner-start');
    final start = jsonDecode(server.calls('POST /psv/learner/recordings').single.body) as Map<String, dynamic>;
    expect([start['operator'], start['number'], start['name']], ['zr', '11', 'Bridgetown – Oistins']);
    expect(find.text('Recording a route'), findsOneWidget);
    expect(app.location.running, isTrue, reason: 'the location stream is switched on for the recording');

    // Drive east: 21 readings about 55 m apart, one of them too poor to keep, one standing still.
    final t0 = DateTime.now();
    for (var i = 0; i <= 20; i++) {
      app.location.emit(13.0970, -59.6150 + i * 0.0005, at: t0.add(Duration(seconds: i * 5)));
    }
    app.location.emit(13.2, -59.4, accuracy: 300); // a wild reading
    app.location.emit(13.0970, -59.6150 + 20 * 0.0005 + 0.00001); // hasn't really moved
    await settle(tester, 2);
    expect(find.text('1.1 km'), findsOneWidget);
    expect((tester.widget(find.byKey(const Key('learner-gps'))) as Text).data, 'Good');

    // Stops: one plain, one named, one undone.
    await tapKey(tester, 'learner-stop');
    expect(find.text('Stop 1 marked'), findsOneWidget);
    await tapKey(tester, 'learner-stop-named');
    await tester.enterText(find.byKey(const Key('learner-stop-name')), 'Bay Street');
    await tapKey(tester, 'learner-stop-name-ok');
    expect(stops.map((s) => s['name']), [null, 'Bay Street']);
    await tapKey(tester, 'learner-stop');
    await tapKey(tester, 'learner-undo');
    expect((tester.widget(find.byKey(const Key('learner-stops'))) as Text).data, '2');

    // The upload timer sends the drive in the background.
    await tester.pump(const Duration(seconds: 9));
    await settle(tester, 2);
    expect(points, 21, reason: 'the wild reading and the standing-still one are not sent');
    final first = jsonDecode(server.calls('POST /psv/learner/recordings/$id/points').first.body) as Map<String, dynamic>;
    expect(first['offset'], 0);
    expect((first['points'] as List).first.keys, containsAll(['lat', 'lng', 't', 'accuracy']));

    // Back is blocked while recording.
    await tester.binding.handlePopRoute();
    await settle(tester, 2);
    expect(find.text('Recording a route'), findsOneWidget);

    // Two more readings, then finish: they are sent before the recording closes.
    app.location.emit(13.0970, -59.6040);
    app.location.emit(13.0970, -59.6030);
    await tapKey(tester, 'learner-finish');
    await tapKey(tester, 'learner-confirm');
    expect(points, 23);
    expect(server.calls('POST /psv/learner/recordings/$id/finish'), hasLength(1));
    expect(find.text('Route recorded'), findsOneWidget);
    expect(find.textContaining('1.1 km with 2 stops'), findsOneWidget);
    expect(app.location.running, isFalse, reason: 'the stream stops with the recording when the driver is offline');
    await unmount(tester, app);
  });

  testWidgets('a lost connection keeps the drive on the phone and sends it later', (tester) async {
    const id = '01psvrec000000000000000001';
    var online = false;
    var points = 0;
    final server = driverServer()
      ..on('GET /psv/learner', learner(recording: recordingJson(points: 40, distance: 2000)))
      ..handle('POST /psv/learner/recordings/$id/points', (req) {
        if (!online) return Reply(503, {'message': 'Service unavailable'});
        final body = jsonDecode(req.body) as Map<String, dynamic>;
        points = (body['offset'] as int) + (body['points'] as List).length;
        return recordingJson(points: points);
      })
      ..handle('POST /psv/learner/recordings/$id/finish', (_) => recordingJson(status: 'finished', points: points, distance: 2200));
    final app = await pumpDriverApp(tester, server);

    // An open recording is picked up where it left off.
    await tester.tap(find.byIcon(Icons.menu));
    await settle(tester);
    await tapKey(tester, 'drawer-learner');
    expect(find.text('Recording a route'), findsOneWidget);
    expect(find.text('2.0 km'), findsOneWidget);

    for (var i = 0; i < 4; i++) {
      app.location.emit(13.0970, -59.6000 + i * 0.0005);
    }
    await tester.pump(const Duration(seconds: 9));
    await settle(tester, 2);
    expect(points, 0);

    // Finishing while offline is refused, so nothing is lost.
    await tapKey(tester, 'learner-finish');
    await tapKey(tester, 'learner-confirm');
    expect(find.text('Recording a route'), findsOneWidget);
    expect(server.calls('POST /psv/learner/recordings/$id/finish'), isEmpty);

    online = true;
    await tapKey(tester, 'learner-finish');
    await tapKey(tester, 'learner-confirm');
    expect(points, 44, reason: 'continues after the 40 readings the server already had');
    expect(find.text('Route recorded'), findsOneWidget);
    await unmount(tester, app);
  });
}
