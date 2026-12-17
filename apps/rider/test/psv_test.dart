import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:ridecoop_rider/api/psv_models.dart';

import 'booking_test.dart' show signedInServer;
import 'support/fake_server.dart';

const psvOn = {
  'features': {'psv': true}
};

Map<String, dynamic> route11() => {
      'id': '01psvroute0000000000000011',
      'operator': 'zr',
      'operator_label': 'ZR van',
      'number': '11',
      'name': 'Bridgetown – Oistins',
      'direction': 'To Oistins',
      'color': '#475569',
      'fare': 3.5,
      'currency': 'BBD',
      'hail_anywhere': true,
      'headway_minutes': 10,
      'hours': '5:00 am – 9:00 pm',
      'length_m': 9570,
    };

Map<String, dynamic> route27() => {
      ...route11(),
      'id': '01psvroute0000000000000027',
      'operator': 'transport_board',
      'operator_label': 'Transport Board bus',
      'number': '27',
      'name': 'Oistins – Six Roads',
      'direction': null,
      'color': '#1d4ed8',
      'hail_anywhere': false,
      'headway_minutes': null,
      'hours': null,
    };

/// What POST /psv/plan returns (shape checked by the backend's PsvTest).
Map<String, dynamic> plan({bool running = true}) => {
      'options': [
        {
          'id': '01psvroute0000000000000011',
          'summary': '11',
          'minutes': 34,
          'walk_m': 400,
          'fare': 3.5,
          'currency': 'BBD',
          'transfers': 0,
          'running': running,
          'legs': [
            {
              'type': 'walk', 'purpose': 'to_route', 'distance_m': 250, 'minutes': 3,
              'from': {'lat': 13.0969, 'lng': -59.6145}, 'to': {'lat': 13.0975, 'lng': -59.6130, 'name': null},
              'path': [[13.0969, -59.6145], [13.0975, -59.6130]],
            },
            {
              'type': 'ride', 'route': route11(),
              'board': {'lat': 13.0975, 'lng': -59.6130, 'name': null}, 'alight': {'lat': 13.0665, 'lng': -59.5340, 'name': 'Oistins Terminal'},
              'distance_m': 9400, 'minutes': 26, 'wait_minutes': 5, 'stops': 4,
              'path': [[13.0975, -59.6130], [13.08, -59.58], [13.0665, -59.5340]],
            },
            {
              'type': 'walk', 'purpose': 'to_destination', 'distance_m': 150, 'minutes': 2,
              'from': {'lat': 13.0665, 'lng': -59.5340}, 'to': {'lat': 13.0667, 'lng': -59.5333, 'name': null},
              'path': [[13.0665, -59.5340], [13.0667, -59.5333]],
            },
          ],
        },
        {
          'id': 'a+b', 'summary': '11 → 27', 'minutes': 58, 'walk_m': 520, 'fare': 7.0, 'currency': 'BBD', 'transfers': 1, 'running': true,
          'legs': [
            {'type': 'walk', 'purpose': 'to_route', 'distance_m': 10, 'minutes': 1, 'to': {'lat': 13.0975, 'lng': -59.6130}, 'path': []},
            {
              'type': 'ride', 'route': route11(), 'board': {'lat': 13.0975, 'lng': -59.6130, 'name': 'Fairchild Street'},
              'alight': {'lat': 13.066, 'lng': -59.533, 'name': null}, 'distance_m': 9400, 'minutes': 26, 'wait_minutes': 5, 'stops': 0, 'path': [],
            },
            {'type': 'walk', 'purpose': 'change', 'distance_m': 150, 'minutes': 2, 'to': {'lat': 13.0665, 'lng': -59.534, 'name': 'Oistins Terminal'}, 'path': []},
            {
              'type': 'ride', 'route': route27(), 'board': {'lat': 13.0665, 'lng': -59.534, 'name': 'Oistins Terminal'},
              'alight': {'lat': 13.12, 'lng': -59.48, 'name': 'Six Roads'}, 'distance_m': 8300, 'minutes': 23, 'wait_minutes': 10, 'stops': 1, 'path': [],
            },
            {'type': 'walk', 'purpose': 'to_destination', 'distance_m': 360, 'minutes': 5, 'to': {'lat': 13.12, 'lng': -59.48}, 'path': []},
          ],
        },
      ],
      'walk': null,
      'routes_available': 2,
    };

/// A van on the road, as GET /psv/vans and a plan's "live" give it.
Map<String, dynamic> vanJson({int? away}) => {
      'id': '01psvvan000000000000000001',
      'plate': 'ZR123',
      'label': 'Road Runner',
      'operator': 'zr',
      'number': '11',
      'line': 'ZR 11',
      'route': '01psvroute0000000000000011',
      'direction': 'To Oistins',
      'lat': 13.0972,
      'lng': -59.6138,
      'heading': 110,
      'speed_kmh': 38.0,
      'offset_m': 120,
      'age_s': 4,
      'rating': 4.5,
      'rating_count': 12,
      if (away != null) 'away_m': away,
    };

/// The plan with a van on the road coming to the first suggestion's boarding point.
Map<String, dynamic> planWithVan() {
  final p = plan();
  final ride = ((p['options'] as List).first as Map)['legs'][1] as Map<String, dynamic>;
  ride['live'] = {'van': vanJson(), 'away_m': 2200, 'eta_minutes': 6};
  ride['wait_minutes'] = 3;
  return p;
}

Future<void> openPsvAndChooseOistins(WidgetTester tester) async {
  await tapKey(tester, 'mode-psv');
  expect(find.text('Bus & van'), findsOneWidget);
  expect(find.text('From'), findsOneWidget);
  expect(find.text('To'), findsOneWidget);
  await tapKey(tester, 'psv-to');
  await tester.enterText(find.byKey(const Key('search')), 'oistins');
  await settle(tester, 6);
  await tester.tap(find.text('Oistins Fish Fry'));
  await settle(tester);
}

void main() {
  test('journey suggestions parse', () {
    final p = PsvPlan.fromJson(plan());
    final o = p.options.first;
    expect([o.minutes, o.walkM, o.fare, o.transfers, o.running, o.legs.length, o.rides.length], [34, 400, 3.5, 0, true, 3, 1]);
    final ride = o.rides.single;
    expect([ride.route!.number, ride.route!.operatorLabel, ride.route!.hailAnywhere, ride.route!.color, ride.alight!.name, ride.path.length, ride.waitMinutes],
        ['11', 'ZR van', true, const Color(0xFF475569), 'Oistins Terminal', 3, 5]);
    expect(p.options[1].rides.map((r) => r.route!.isBus), [false, true]);
    expect(PsvPlan.fromJson(const {'options': [], 'walk': {'distance_m': 900, 'minutes': 12}, 'message': 'None yet'}).walkMinutes, 12);
  });

  testWidgets('Bus & van is hidden until the server switches it on', (tester) async {
    await pumpApp(tester, signedInServer());
    expect(find.byKey(const Key('mode-shop')), findsOneWidget);
    expect(find.byKey(const Key('mode-psv')), findsNothing, reason: 'no setting from the server = off');
    await unmount(tester);
  });

  testWidgets('switched off on the server: hidden', (tester) async {
    await pumpApp(tester, signedInServer(), config: const {
      'features': {'psv': false}
    });
    expect(find.byKey(const Key('mode-psv')), findsNothing);
    await unmount(tester);
  });

  testWidgets('enter a destination, see which van to catch, open the steps', (tester) async {
    final server = signedInServer()
      ..on('POST /psv/plan', plan())
      ..on('POST /fares/estimate', fixture('estimate'));
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);

    final sent = jsonDecode(server.calls('POST /psv/plan').single.body) as Map<String, dynamic>;
    expect(sent['from'], {'lat': 13.0969, 'lng': -59.6145});
    expect((sent['to'] as Map)['lat'], 13.0667);

    expect(find.text('34 min'), findsOneWidget);
    expect(find.text('Bridgetown – Oistins'), findsOneWidget);
    expect(find.text('BBD 3.50 · walk 400 m'), findsOneWidget);
    expect(find.text('Bridgetown – Oistins, then Oistins – Six Roads'), findsOneWidget);
    expect(find.text('BBD 7.00 · walk 520 m · 1 change'), findsOneWidget);
    expect(find.text('Taxi from BBD 57.50'), findsOneWidget, reason: 'the cheapest taxi for the same trip');

    await tapKey(tester, 'psv-option-0');
    expect(find.text('34 min · BBD 3.50'), findsOneWidget);
    expect(find.text('Walk 250 m to the route'), findsOneWidget);
    expect(find.text('Take ZR van 11 · To Oistins'), findsOneWidget);
    expect(find.textContaining('Wait by the road and flag it down'), findsOneWidget);
    expect(find.textContaining('Get off at Oistins Terminal'), findsOneWidget);
    expect(find.textContaining('About one every 10 min · 26 min ride · BBD 3.50'), findsOneWidget);
    expect(find.text('Walk 150 m to Oistins Fish Fry'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('a change of route reads clearly', (tester) async {
    final server = signedInServer()
      ..on('POST /psv/plan', plan())
      ..on('POST /fares/estimate', fixture('estimate'));
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);
    await tapKey(tester, 'psv-option-1');
    expect(find.textContaining('Get on near Fairchild Street'), findsOneWidget);
    expect(find.text('Walk 150 m to Oistins Terminal'), findsOneWidget);
    expect(find.text('Take Transport Board bus 27'), findsOneWidget);
    expect(find.textContaining('Get on at Oistins Terminal'), findsOneWidget);
    expect(find.textContaining('Wait about 10 min'), findsOneWidget);
    expect(find.textContaining('Walk 10 m'), findsNothing, reason: 'a few metres is not a step');
    await unmount(tester);
  });

  testWidgets('taxi instead: back on the booking screen with the destination filled in', (tester) async {
    final server = signedInServer()
      ..on('POST /psv/plan', plan())
      ..on('POST /fares/estimate', fixture('estimate'));
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);
    await tapKey(tester, 'psv-option-0');
    await tapKey(tester, 'psv-taxi-instead');

    expect(find.text('Bus & van'), findsNothing);
    expect(find.byKey(const Key('request')), findsOneWidget);
    expect(find.textContaining('BBD 57.50'), findsWidgets);
    await unmount(tester);
  });

  testWidgets('no route yet: says so, offers the walk and the taxi', (tester) async {
    final server = signedInServer()
      ..on('POST /psv/plan', {
        'options': [],
        'walk': {'distance_m': 900, 'minutes': 12},
        'routes_available': 0,
        'message': 'Bus and van routes are still being added. Please check again soon.',
      })
      ..on('POST /fares/estimate', fixture('estimate'));
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);
    expect(find.text('Bus and van routes are still being added. Please check again soon.'), findsOneWidget);
    expect(find.text('Or walk it: about 12 min'), findsOneWidget);
    await tapKey(tester, 'psv-taxi');
    expect(find.byKey(const Key('request')), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('a route that is not running now is marked', (tester) async {
    final server = signedInServer()
      ..on('POST /psv/plan', plan(running: false))
      ..on('POST /fares/estimate', Reply(422, {'message': 'Outside the service area'}));
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);
    expect(find.text('Not running right now (5:00 am – 9:00 pm)'), findsOneWidget);
    expect(find.byKey(const Key('psv-taxi')), findsNothing, reason: 'no taxi price: the row is left out');
    await unmount(tester);
  });

  test('timetabled rides say when the bus is due', () {
    expect([psvClock('06:05'), psvClock('00:05'), psvClock('12:30'), psvClock('18:00'), psvClock('soon')], ['6:05 am', '12:05 am', '12:30 pm', '6:00 pm', 'soon']);
    final leg = PsvLeg.fromJson({'type': 'ride', 'route': {...route27(), 'scheduled': true}, 'distance_m': 100, 'minutes': 5, 'wait_minutes': 4, 'departs_at': '06:05', 'path': []});
    expect([leg.departsAt, leg.route!.scheduled], ['6:05 am', true]);
    final r = PsvRouteInfo.fromJson({
      ...route27(),
      'timetable': [
        {'days': 'Mon – Fri', 'times': ['06:00', '13:15']},
        {'days': 'Sat', 'times': ['08:00']},
      ],
    });
    expect(r.timetable.map((d) => '${d.days}: ${d.times.join(', ')}').toList(), ['Mon – Fri: 6:00 am, 1:15 pm', 'Sat: 8:00 am']);
    expect(PsvRouteInfo.fromJson(route11()).timetable, isEmpty);
  });

  testWidgets('a bus on a timetable shows when it is due, and when the next one is if it has stopped for the day', (tester) async {
    Map<String, dynamic> busPlan(bool running) {
      final p = plan(running: running);
      final ride = ((p['options'] as List).first['legs'] as List)[1] as Map<String, dynamic>;
      ride['route'] = {...route27(), 'scheduled': true};
      ride['departs_at'] = '06:05';
      ride['wait_minutes'] = 4;
      (p['options'] as List).removeLast();
      return p;
    }

    final server = signedInServer()
      ..on('POST /psv/plan', busPlan(true))
      ..on('POST /fares/estimate', Reply(422, {'message': 'Outside the service area'}));
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);
    expect(find.text('Due at 6:05 am · in about 4 min'), findsOneWidget);
    await unmount(tester);

    final later = signedInServer()
      ..on('POST /psv/plan', busPlan(false))
      ..on('POST /fares/estimate', Reply(422, {'message': 'Outside the service area'}));
    await pumpApp(tester, later, config: psvOn);
    await openPsvAndChooseOistins(tester);
    expect(find.text('Not running right now · next at 6:05 am'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('all routes, and one route on the map', (tester) async {
    final server = signedInServer()
      ..on('GET /psv/routes', {
        'routes': [
          {...route27(), 'path': [[13.0665, -59.534], [13.12, -59.48]], 'stops': 3},
          {...route11(), 'path': [[13.097, -59.615], [13.066, -59.533]], 'stops': 0},
        ]
      })
      ..on('GET /psv/routes/01psvroute0000000000000027', {
        ...route27(),
        'path': [[13.0665, -59.534], [13.09, -59.51], [13.12, -59.48]],
        'stops': [
          {'name': 'Oistins Terminal', 'lat': 13.0665, 'lng': -59.534},
          {'name': 'Halfway', 'lat': 13.09, 'lng': -59.51},
          {'name': 'Six Roads', 'lat': 13.12, 'lng': -59.48},
        ],
        'notes': 'Does not run on Sundays',
        'scheduled': true,
        'timetable': [
          {'days': 'Mon – Fri', 'times': ['06:00', '13:15']},
          {'days': 'Sat', 'times': ['08:00']},
        ],
      });
    await pumpApp(tester, server, config: psvOn);
    await tapKey(tester, 'mode-psv');
    await tapKey(tester, 'psv-routes');
    expect(find.text('Oistins – Six Roads'), findsOneWidget);
    expect(find.text('ZR van · To Oistins · BBD 3.50'), findsOneWidget);

    await tapKey(tester, 'psv-route-01psvroute0000000000000027');
    expect(find.text('Transport Board bus 27'), findsOneWidget);
    expect(find.text('Stops only: 3 stops.'), findsOneWidget);
    expect(find.text('Does not run on Sundays'), findsOneWidget);
    await tapKey(tester, 'psv-timetable');
    expect(find.text('Transport Board bus 27 timetable'), findsOneWidget);
    expect(find.text('Mon – Fri'), findsOneWidget);
    expect(find.text('1:15 pm'), findsOneWidget);
    await tester.tapAt(const Offset(20, 20));
    await settle(tester);
    await unmount(tester);
  });
  // ---------------------------------------------------------------- live vans and rating

  test('a live van and the van coming in a plan parse', () {
    final v = PsvVan.fromJson(vanJson(away: 40));
    expect([v.plate, v.line, v.direction, v.routeId, v.at.lat, v.awayM, v.ratingLabel], ['ZR123', 'ZR 11', 'To Oistins', '01psvroute0000000000000011', 13.0972, 40, '4.5 ★ (12)']);
    expect(PsvVan.fromJson({...vanJson(), 'rating': null, 'rating_count': 0}).ratingLabel, 'No ratings yet');
    final p = PsvPlan.fromJson(planWithVan());
    final live = p.options.first.rides.first.live!;
    expect([live.van.plate, live.awayM, live.etaMinutes], ['ZR123', 2200, 6]);
    expect(p.options.last.rides.first.live, isNull);
  });

  testWidgets('a van on the road is named in the suggestion and in the steps', (tester) async {
    final server = signedInServer()
      ..on('POST /psv/plan', planWithVan())
      ..on('POST /fares/estimate', fixture('estimate'))
      ..on('GET /psv/vans', {
        'vans': [vanJson()],
        'rate_within_m': 200,
      });
    await pumpApp(tester, server, config: psvOn);
    await openPsvAndChooseOistins(tester);
    expect(find.text('ZR123 is on its way · about 6 min'), findsOneWidget);

    await tapKey(tester, 'psv-option-0');
    expect(find.textContaining('ZR123 is on its way: about 6 min (4.5 ★ (12))'), findsOneWidget);
    expect(server.calls('GET /psv/vans').first.url.queryParameters['route'], '01psvroute0000000000000011', reason: 'the map follows the vans on the route to take');
    await unmount(tester);
  });

  testWidgets('vans on a route are listed, and one can be rated from there', (tester) async {
    final server = signedInServer()
      ..on('GET /psv/routes', {
        'routes': [
          {...route11(), 'path': [[13.097, -59.615], [13.066, -59.533]], 'stops': 0},
        ]
      })
      ..on('GET /psv/routes/01psvroute0000000000000011', {...route11(), 'path': [[13.097, -59.615], [13.066, -59.533]], 'stops': []})
      ..on('GET /psv/vans', {
        'vans': [vanJson(), {...vanJson(), 'id': '01psvvan000000000000000002', 'plate': 'ZR777', 'rating': null, 'rating_count': 0}],
        'rate_within_m': 200,
      })
      ..on('POST /psv/vans/01psvvan000000000000000001/rate', {'rating': 4.6, 'rating_count': 13});
    await pumpApp(tester, server, config: psvOn);
    await tapKey(tester, 'mode-psv');
    await tapKey(tester, 'psv-routes');
    await tapKey(tester, 'psv-route-01psvroute0000000000000011');
    expect(find.text('2 vans on the road now'), findsOneWidget);
    expect(find.text('ZR123 · 4.5 ★ (12)'), findsOneWidget);
    expect(find.text('ZR777 · No ratings yet'), findsOneWidget);

    await tapKey(tester, 'psv-van-ZR123');
    expect(find.text('Rate ZR123'), findsOneWidget);
    expect((tester.widget(find.byKey(const Key('psv-rate-send'))) as FilledButton).onPressed, isNull, reason: 'choose the stars first');
    await tapKey(tester, 'psv-star-4');
    await tester.enterText(find.byKey(const Key('psv-rate-comment')), 'Clean van');
    await tapKey(tester, 'psv-rate-send');
    final sent = jsonDecode(server.calls('POST /psv/vans/01psvvan000000000000000001/rate').single.body) as Map<String, dynamic>;
    expect([sent['score'], sent['comment'], sent['lat'], sent['lng']], [4, 'Clean van', 13.0969, -59.6145]);
    expect(find.text('Thanks — your rating was sent.'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('rate the van you are in: the one at you is offered, and a refusal is explained', (tester) async {
    final server = signedInServer()
      ..on('GET /psv/vans', {
        'vans': [vanJson(away: 35), {...vanJson(away: 640), 'id': '01psvvan000000000000000002', 'plate': 'ZR777'}],
        'rate_within_m': 200,
      })
      ..on('POST /psv/vans/01psvvan000000000000000001/rate', {'message': 'You have already rated this van today.'}, status: 422);
    await pumpApp(tester, server, config: psvOn);
    await tapKey(tester, 'mode-psv');
    await tapKey(tester, 'psv-rate-van');
    final q = server.calls('GET /psv/vans').single.url.queryParameters;
    expect([q['lat'], q['lng'], q['within']], ['13.0969', '-59.6145', '1000']);
    expect(find.text('Rate ZR123'), findsOneWidget, reason: 'only one van is close enough, so no need to choose');
    await tapKey(tester, 'psv-star-5');
    await tapKey(tester, 'psv-rate-send');
    expect(find.text('You have already rated this van today.'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('no van at the rider: says so', (tester) async {
    final server = signedInServer()..on('GET /psv/vans', {'vans': [vanJson(away: 900)], 'rate_within_m': 200});
    await pumpApp(tester, server, config: psvOn);
    await tapKey(tester, 'mode-psv');
    await tapKey(tester, 'psv-rate-van');
    expect(find.text('No van found here'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('rating vans is hidden when live vans are switched off', (tester) async {
    await pumpApp(tester, signedInServer(), config: const {
      'features': {'psv': true, 'psv.vans': false}
    });
    await tapKey(tester, 'mode-psv');
    expect(find.byKey(const Key('psv-rate-van')), findsNothing);
    await unmount(tester);
  });
}
