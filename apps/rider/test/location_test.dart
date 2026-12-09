import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:ridecoop_rider/api/models.dart' show LatLngPoint;
import 'package:ridecoop_rider/state/location.dart';

import 'booking_test.dart' show signedInServer;
import 'support/fake_server.dart';

void main() {
  testWidgets('with location on, the rows are labelled and the pickup is where the rider is', (tester) async {
    final server = signedInServer();
    await pumpApp(tester, server);
    expect(find.byKey(const Key('location-off')), findsNothing);
    expect(find.text('Pickup'), findsOneWidget);
    expect(find.text('Drop-off'), findsOneWidget);
    expect(find.textContaining('Bay Street'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('with location off, the app asks for it instead of guessing a pickup', (tester) async {
    final server = signedInServer();
    final phone = FixedLocationService(null);
    await pumpApp(tester, server, location: phone);

    // No pickup is invented, and the rider is told why.
    expect(find.byKey(const Key('location-off')), findsOneWidget);
    expect(find.textContaining("Your phone's location is off"), findsOneWidget);
    expect(find.text('Set your pickup'), findsOneWidget);
    expect(find.textContaining('Bay Street'), findsNothing);
    expect(server.calls('GET /places/reverse'), isEmpty);

    // "Turn on location" goes to the phone's settings; nothing changes until location is really on.
    await tapKey(tester, 'location-fix');
    expect(phone.fixes, 1);
    expect(find.byKey(const Key('location-off')), findsOneWidget);

    // Once it is on, the pickup is found and the prompt goes away.
    phone.point = const LatLngPoint(13.0969, -59.6145);
    await tapKey(tester, 'location-fix');
    expect(find.byKey(const Key('location-off')), findsNothing);
    expect(find.textContaining('Bay Street'), findsOneWidget);
    await unmount(tester);
  });

  testWidgets('with location off, a destination cannot be chosen before a pickup', (tester) async {
    final server = signedInServer()..on('POST /fares/estimate', fixture('estimate'));
    await pumpApp(tester, server, location: FixedLocationService(null, why: LocationProblem.blocked));
    expect(find.text('Open settings'), findsOneWidget);

    // "Where to?" first asks where to pick the rider up.
    await tapKey(tester, 'where-to');
    expect(find.text('First, tell us where to pick you up.'), findsOneWidget);
    expect(find.widgetWithText(AppBar, 'Pickup'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('search')), 'oistins');
    await settle(tester, 6);
    await tester.tap(find.text('Oistins Fish Fry'));
    await settle(tester);

    // With the pickup typed in, it carries on to the destination.
    expect(find.widgetWithText(AppBar, 'Where to?'), findsOneWidget);
    await tester.pageBack();
    await settle(tester);
    expect(find.textContaining('Oistins Fish Fry'), findsOneWidget, reason: 'the typed pickup is kept');
    expect(find.byKey(const Key('location-off')), findsNothing);
    await unmount(tester);
  });
}
