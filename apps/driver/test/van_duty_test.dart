import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:ridecoop_driver/api/psv_models.dart';

import 'support/fake_server.dart';

Map<String, dynamic> vanJson({String plate = 'ZR123', String? blocked}) => {
      'id': '01psvvan000000000000000001',
      'plate': plate,
      'label': 'Road Runner',
      'operator': 'zr',
      'number': '11',
      'line': 'ZR 11',
      'fleet': 'South Coast Vans',
      'status': 'approved',
      'route_name': 'Bridgetown – Oistins',
      'blocked': blocked,
    };

Map<String, dynamic> dutyJson({String? direction, double? speed, bool speeding = false, bool offRoute = false, int ratings = 0}) => {
      'id': '01psvduty00000000000000001',
      'van': {'id': '01psvvan000000000000000001', 'plate': 'ZR123', 'line': 'ZR 11', 'fleet': 'South Coast Vans'},
      'started_at': '2026-12-17T10:00:00+00:00',
      'route': direction == null ? null : {'id': direction == 'To Oistins' ? 'out' : 'back', 'direction': direction, 'name': 'Bridgetown – Oistins'},
      'routes': [
        {
          'id': 'out',
          'direction': 'To Oistins',
          'name': 'Bridgetown – Oistins',
          'color': '#475569',
          'path': [
            [13.097, -59.615],
            [13.08, -59.58],
            [13.066, -59.533]
          ]
        },
        {
          'id': 'back',
          'direction': 'To Bridgetown',
          'name': 'Bridgetown – Oistins',
          'color': '#475569',
          'path': [
            [13.066, -59.533],
            [13.08, -59.58],
            [13.097, -59.615]
          ]
        },
      ],
      'speed_kmh': speed,
      'speed_limit_kmh': 80,
      'speeding': speeding,
      'off_route': offRoute,
      'distance_m': 1200,
      'rating': ratings == 0 ? null : 4.5,
      'rating_count': ratings,
    };

void main() {
  test('van duty status parses', () {
    final s = VanDutyStatus.fromJson({
      'vans': [vanJson(), vanJson(plate: 'ZR500', blocked: 'Being checked by Ride Coop')],
      'duty': dutyJson(direction: 'To Bridgetown', speed: 42.5, ratings: 2),
    });
    expect([s.enabled, s.vans.length, s.vans.first.line, s.vans.last.blocked], [true, 2, 'ZR 11', 'Being checked by Ride Coop']);
    final d = s.duty!;
    expect([d.plate, d.direction, d.speedKmh, d.speedLimitKmh, d.rating, d.ratingCount], ['ZR123', 'To Bridgetown', 42.5, 80, 4.5, 2]);
    expect(d.path!.first.lat, 13.066, reason: 'the line of the direction being driven');
    expect(VanDutyInfo.fromJson(dutyJson()).path!.first.lat, 13.097, reason: 'before it has moved: the first direction');
    expect(VanDutyStatus.fromJson(const {'vans': [], 'duty': null}).enabled, isFalse);
  });

  testWidgets('drivers no fleet has given a van never see van duty', (tester) async {
    final server = driverServer()..on('GET /psv/duty', {'vans': [], 'duty': null});
    final app = await pumpDriverApp(tester, server);
    await tester.tap(find.byIcon(Icons.menu));
    await settle(tester);
    expect(find.byKey(const Key('drawer-vans')), findsNothing);
    await unmount(tester, app);
  });

  testWidgets('go on duty, the van\'s position is sent, warnings show, go off duty', (tester) async {
    var onDuty = false;
    var speeding = false;
    final server = driverServer()
      ..handle('GET /psv/duty', (_) => {
            'vans': [vanJson(), vanJson(plate: 'ZR500', blocked: 'Being checked by Ride Coop')],
            'duty': onDuty ? dutyJson() : null,
          })
      ..handle('POST /psv/duty', (_) {
        onDuty = true;
        return {'duty': dutyJson()};
      })
      ..handle('POST /psv/duty/points', (req) {
        final pts = (jsonDecode(req.body) as Map<String, dynamic>)['points'] as List;
        final last = pts.last as Map<String, dynamic>;
        speeding = ((last['speed'] as num?) ?? 0) * 3.6 > 80;
        return {'duty': dutyJson(direction: 'To Oistins', speed: ((last['speed'] as num?) ?? 0) * 3.6, speeding: speeding, ratings: 2)};
      })
      ..handle('POST /psv/duty/end', (_) {
        onDuty = false;
        return {'duty': null};
      });
    final app = await pumpDriverApp(tester, server);

    await tester.tap(find.byIcon(Icons.menu));
    await settle(tester);
    await tapKey(tester, 'drawer-vans');
    expect(find.text('Go on duty in a van'), findsOneWidget);
    expect(find.text('Being checked by Ride Coop'), findsOneWidget);
    expect(find.byKey(const Key('van-start-ZR500')), findsNothing, reason: 'a van that is still being checked can\'t go out');

    await tapKey(tester, 'van-start-ZR123');
    expect(jsonDecode(server.calls('POST /psv/duty').single.body), {'van': '01psvvan000000000000000001'});
    expect(find.text('On duty'), findsOneWidget);
    expect(find.text('ZR 11 · ZR123'), findsOneWidget);
    expect(app.location.running, isTrue, reason: 'the location stream is switched on for the duty');

    // Driving at 54 km/h; a wild reading is not sent.
    final t0 = DateTime.now();
    app.location.emit(13.0960, -59.6130, at: t0, speed: 15, heading: 110);
    app.location.emit(13.2, -59.4, accuracy: 400, at: t0.add(const Duration(seconds: 2)));
    app.location.emit(13.0955, -59.6120, at: t0.add(const Duration(seconds: 4)), speed: 15, heading: 110);
    await tester.pump(const Duration(seconds: 6));
    await settle(tester, 2);
    final sent = jsonDecode(server.calls('POST /psv/duty/points').single.body) as Map<String, dynamic>;
    expect((sent['points'] as List).length, 2);
    expect((sent['points'] as List).first.keys, containsAll(['lat', 'lng', 't', 'accuracy', 'speed', 'heading']));
    expect((tester.widget(find.byKey(const Key('van-direction'))) as Text).data, 'To Oistins');
    expect((tester.widget(find.byKey(const Key('van-speed'))) as Text).data, '54');
    expect((tester.widget(find.byKey(const Key('van-rating'))) as Text).data, '4.5 ★');
    expect(find.byKey(const Key('van-speeding')), findsNothing);

    // Over the limit: the driver is told at once.
    app.location.emit(13.0950, -59.6110, at: t0.add(const Duration(seconds: 8)), speed: 25);
    await settle(tester, 2);
    expect(find.byKey(const Key('van-speeding')), findsOneWidget);
    expect(find.textContaining('the limit is 80 km/h'), findsOneWidget);

    // Back is blocked while on duty.
    await tester.binding.handlePopRoute();
    await settle(tester, 2);
    expect(find.text('On duty'), findsOneWidget);

    await tapKey(tester, 'van-off');
    await tapKey(tester, 'van-off-confirm');
    expect(server.calls('POST /psv/duty/end'), hasLength(1));
    expect(server.calls('POST /psv/duty/points'), hasLength(2), reason: 'the last reading is sent before going off duty');
    expect(find.text('Go on duty in a van'), findsOneWidget);
    expect(app.location.running, isFalse, reason: 'the stream stops with the duty when the driver is offline for rides');
    await unmount(tester, app);
  });

  testWidgets('a duty still running opens when the app starts, and being taken off duty is shown', (tester) async {
    final server = driverServer()
      ..on('GET /psv/duty', {
        'vans': [vanJson()],
        'duty': dutyJson(direction: 'To Oistins'),
      })
      ..handle('POST /psv/duty/points', (_) => Reply(409, {'message': 'You are off duty.'}));
    final app = await pumpDriverApp(tester, server);
    await settle(tester);
    expect(find.text('On duty'), findsOneWidget);
    expect(app.location.running, isTrue);

    app.location.emit(13.0960, -59.6130, speed: 10);
    await tester.pump(const Duration(seconds: 6));
    await settle(tester, 2);
    expect(find.text('Go on duty in a van'), findsOneWidget);
    expect(find.textContaining('taken off duty'), findsOneWidget);
    await unmount(tester, app);
  });

  testWidgets('an invitation that offers vans says vans; after accepting, the van is under My vehicles and Van duty', (tester) async {
    final invited = jsonDecode(jsonEncode(fixture('profile_fleet_invite'))) as Map<String, dynamic>;
    final invite = (invited['fleet_invites'] as List).first as Map<String, dynamic>;
    invite['vehicles'] = <dynamic>[];
    invite['vans'] = [
      {'plate': 'ZR123', 'line': 'ZR 11', 'label': null}
    ];
    final inviteId = invite['id'];
    var accepted = false;
    final server = driverServer(profile: 'profile_fleet_invite')
      ..handle('GET /driver/profile', (_) => accepted ? fixture('profile_fleet_joined') : invited)
      ..handle('POST /driver/fleet-invites/$inviteId/accept', (_) {
        accepted = true;
        return fixture('fleet_invite_accepted');
      })
      ..handle('GET /psv/duty', (_) => {
            'vans': accepted ? [vanJson()] : [],
            'duty': null,
          })
      ..on('GET /driver/vehicles', []);
    final app = await pumpDriverApp(tester, server);

    expect(find.text('Island Taxis invited you to drive their vans'), findsOneWidget);
    expect(find.text('ZR123 · ZR 11'), findsOneWidget);
    expect(find.textContaining('under Van duty'), findsOneWidget);
    await tapKey(tester, 'invite-accept');
    expect(find.textContaining('Go on duty under Van duty in the menu'), findsOneWidget);

    await tester.tap(find.byIcon(Icons.menu));
    await settle(tester);
    expect(find.byKey(const Key('drawer-vans')), findsOneWidget, reason: 'Van duty appears as soon as a van is given');
    await tapKey(tester, 'drawer-vehicles');
    expect(find.byKey(const Key('van-card-ZR123')), findsOneWidget);
    expect(find.text('No vehicles yet. Add your own car, or accept a fleet\'s invitation.'), findsNothing);
    await tapKey(tester, 'van-card-open-ZR123');
    expect(find.text('Go on duty in a van'), findsOneWidget);
    await unmount(tester, app);
  });
}
