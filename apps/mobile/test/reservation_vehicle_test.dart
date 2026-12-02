import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/reservation_vehicle.dart';
import 'test_support.dart';

class VehicleFixture extends FixtureApi {
  final queries = <Map<String, String>>[];
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    queries.add(Map.from(query));
    final second = query['page'] == '2';
    return {
      'data': [
        {
          'id': second ? 21 : 20,
          'name': second ? 'Second EV' : 'My EV',
          'connector_type': 'Type2',
        },
        if (!second)
          {'id': 99, 'name': 'Wrong connector', 'connector_type': 'CCS2'},
      ],
      'current_page': second ? 2 : 1,
      'last_page': 2,
      'total': 2,
    };
  }
}

class PendingVehicles extends FixtureApi {
  final response = Completer<dynamic>();
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) => response.future;
}

class ScopedVehicleFixture extends VehicleFixture {
  int identityEpoch = 0;

  @override
  bool Function() sessionFence() {
    final saved = identityEpoch;
    return () => identityEpoch == saved;
  }
}

class ScopedPendingVehicles extends PendingVehicles {
  int identityEpoch = 0;

  @override
  bool Function() sessionFence() {
    final saved = identityEpoch;
    return () => identityEpoch == saved;
  }
}

void main() {
  testWidgets('idle garage revocation clears rows and same-client rebuild cannot rebind', (tester) async {
    final api = VehicleFixture();
    addTearDown(api.close);
    Widget screen(String connector) => MaterialApp(home: ReservationVehiclePicker(
      api: api, connector: connector, onExpired: () {},
    ));
    await tester.pumpWidget(screen('Type2'));
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsOneWidget);
    final stale = tester.widget<ListTile>(find.widgetWithText(ListTile, 'My EV')).onTap!;
    await api.forgetSession();
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsNothing);
    stale();
    await tester.pumpWidget(screen('CCS2'));
    await tester.pumpAndSettle();
    expect(api.queries, hasLength(1));
    expect(find.text('Session changed. Reopen your garage.'), findsOneWidget);
    expect(find.byType(ReservationVehiclePicker), findsOneWidget);
  });

  testWidgets('garage error never exposes transport details or a false empty result', (tester) async {
    final api = PendingVehicles();
    addTearDown(api.close);
    await tester.pumpWidget(MaterialApp(home: ReservationVehiclePicker(
      api: api, connector: 'Type2', onExpired: () {},
    )));
    api.response.completeError(const ApiException(503, 'PRIVATE TRANSPORT SECRET'));
    await tester.pumpAndSettle();
    expect(find.textContaining('PRIVATE TRANSPORT SECRET'), findsNothing);
    expect(find.text('No compatible vehicle in your garage.'), findsNothing);
    expect(find.text('Retry vehicles'), findsOneWidget);
  });

  testWidgets(
    'owned compatible vehicle picker paginates and returns explicit selection',
    (tester) async {
      final api = VehicleFixture();
      addTearDown(api.close);
      Map<String, dynamic>? result;
      await tester.pumpWidget(
        MaterialApp(
          home: Builder(
            builder: (context) => Scaffold(
              body: TextButton(
                onPressed: () async {
                  result = await showDialog<Map<String, dynamic>>(
                    context: context,
                    builder: (_) => ReservationVehiclePicker(
                      api: api,
                      connector: 'Type2',
                      onExpired: () {},
                    ),
                  );
                },
                child: const Text('Open'),
              ),
            ),
          ),
        ),
      );
      await tester.tap(find.text('Open'));
      await tester.pumpAndSettle();
      expect(api.queries.single['connector_type'], 'Type2');
      expect(find.text('Wrong connector'), findsNothing);
      await tester.tap(find.text('More vehicles'));
      await tester.pumpAndSettle();
      expect(api.queries.last['page'], '2');
      await tester.tap(find.text('Second EV'));
      await tester.pumpAndSettle();
      expect(result!['id'], 21);
    },
  );
  testWidgets('legacy unassociated selection remains explicit', (tester) async {
    final api = VehicleFixture();
    addTearDown(api.close);
    Map<String, dynamic>? result;
    await tester.pumpWidget(
      MaterialApp(
        home: Builder(
          builder: (context) => Scaffold(
            body: TextButton(
              onPressed: () async {
                result = await showDialog<Map<String, dynamic>>(
                  context: context,
                  builder: (_) => ReservationVehiclePicker(
                    api: api,
                    connector: 'Type2',
                    onExpired: () {},
                  ),
                );
              },
              child: const Text('Open'),
            ),
          ),
        ),
      ),
    );
    await tester.tap(find.text('Open'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Continue without a vehicle'));
    await tester.pumpAndSettle();
    expect(result!['unassigned'], true);
    expect(result!.containsKey('id'), false);
  });
  testWidgets('closed picker discards a stale unauthorized response', (
    tester,
  ) async {
    final api = PendingVehicles();
    addTearDown(api.close);
    var expired = false;
    await tester.pumpWidget(
      MaterialApp(
        home: ReservationVehiclePicker(
          api: api,
          connector: 'Type2',
          onExpired: () => expired = true,
        ),
      ),
    );
    await tester.pumpWidget(const SizedBox());
    api.response.completeError(const ApiException(401, 'old request'));
    await tester.pumpAndSettle();
    expect(expired, false);
    expect(tester.takeException(), null);
  });

  testWidgets('reused picker drops a prior account response and garage', (
    tester,
  ) async {
    final prior = PendingVehicles();
    final current = VehicleFixture();
    addTearDown(prior.close);
    addTearDown(current.close);
    var expired = false;

    await tester.pumpWidget(
      MaterialApp(
        home: ReservationVehiclePicker(
          api: prior,
          connector: 'Type2',
          onExpired: () => expired = true,
        ),
      ),
    );
    await tester.pumpWidget(
      MaterialApp(
        home: ReservationVehiclePicker(
          api: current,
          connector: 'Type2',
          onExpired: () => expired = true,
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsOneWidget);
    expect(find.text('Wrong connector'), findsNothing);

    // An old authenticated GET may settle after this widget is reused.
    prior.response.complete({
      'data': [
        {'id': 77, 'name': 'Prior account EV', 'connector_type': 'Type2'},
      ],
      'current_page': 1,
      'last_page': 1,
      'total': 1,
    });
    await tester.pumpAndSettle();
    expect(find.text('Prior account EV'), findsNothing);
    expect(find.text('My EV'), findsOneWidget);
    expect(expired, false);
    expect(tester.takeException(), null);
  });

  testWidgets('background hides a loaded private garage until explicit refresh', (
    tester,
  ) async {
    final api = VehicleFixture();
    addTearDown(api.close);
    await tester.pumpWidget(MaterialApp(
      home: ReservationVehiclePicker(
        api: api,
        connector: 'Type2',
        onExpired: () {},
      ),
    ));
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsOneWidget);
    expect(api.queries, hasLength(1));

    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    expect(find.text('My EV'), findsNothing);
    expect(find.text('Garage hidden. Refresh to reload.'), findsOneWidget);

    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsNothing);
    expect(api.queries, hasLength(1));
    await tester.tap(find.text('Refresh garage'));
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsOneWidget);
    expect(api.queries, hasLength(2));
  });

  testWidgets('account changed during background invalidates cached garage', (
    tester,
  ) async {
    final api = ScopedVehicleFixture();
    addTearDown(api.close);
    var expired = 0;
    await tester.pumpWidget(MaterialApp(
      home: ReservationVehiclePicker(
        api: api,
        connector: 'Type2',
        onExpired: () => expired++,
      ),
    ));
    await tester.pumpAndSettle();
    expect(find.text('My EV'), findsOneWidget);

    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    api.identityEpoch++;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();

    expect(expired, 1);
    expect(find.text('My EV'), findsNothing);
    expect(find.text('Session changed. Reopen your garage.'), findsOneWidget);
    expect(
      tester.widget<TextButton>(
        find.widgetWithText(TextButton, 'Continue without a vehicle'),
      ).onPressed,
      isNull,
    );
  });

  testWidgets('old in-flight garage response cannot cross reauthentication', (
    tester,
  ) async {
    final api = ScopedPendingVehicles();
    addTearDown(api.close);
    var expired = 0;
    await tester.pumpWidget(MaterialApp(
      home: ReservationVehiclePicker(
        api: api,
        connector: 'Type2',
        onExpired: () => expired++,
      ),
    ));
    await tester.pump();
    api.identityEpoch++;
    api.response.complete({
      'data': [
        {'id': 42, 'name': 'Previous account garage', 'connector_type': 'Type2'},
      ],
      'current_page': 1,
      'last_page': 1,
      'total': 1,
    });
    await tester.pumpAndSettle();
    expect(find.text('Previous account garage'), findsNothing);
    expect(expired, 1);
  });

  testWidgets('first inactive garage mount performs no authenticated GET until explicit refresh', (
    tester,
  ) async {
    final api = VehicleFixture();
    addTearDown(api.close);
    addTearDown(() => tester.binding.handleAppLifecycleStateChanged(
      AppLifecycleState.resumed,
    ));
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pumpWidget(MaterialApp(
      home: ReservationVehiclePicker(
        api: api,
        connector: 'Type2',
        onExpired: () {},
      ),
    ));
    await tester.pumpAndSettle();
    expect(api.queries, isEmpty);
    expect(find.text('My EV'), findsNothing);
    expect(find.text('Garage hidden. Refresh to reload.'), findsOneWidget);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(api.queries, isEmpty);
    await tester.tap(find.text('Refresh garage'));
    await tester.pumpAndSettle();
    expect(api.queries, hasLength(1));
    expect(find.text('My EV'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('old vehicle selection and garage actions cannot apply after a new API identity', (
    tester,
  ) async {
    final first = VehicleFixture(), second = VehicleFixture();
    addTearDown(first.close);
    addTearDown(second.close);
    Widget screen(VehicleFixture api) => MaterialApp(
      home: ReservationVehiclePicker(
        api: api,
        connector: 'Type2',
        onExpired: () {},
      ),
    );
    await tester.pumpWidget(screen(first));
    await tester.pumpAndSettle();
    final formerSelect = tester.widget<ListTile>(
      find.widgetWithText(ListTile, 'My EV'),
    ).onTap!;
    final formerOpenGarage = tester.widget<TextButton>(
      find.widgetWithText(TextButton, 'Open garage'),
    ).onPressed!;
    final formerUnassigned = tester.widget<TextButton>(
      find.widgetWithText(TextButton, 'Continue without a vehicle'),
    ).onPressed!;
    final formerMore = tester.widget<TextButton>(
      find.widgetWithText(TextButton, 'More vehicles'),
    ).onPressed!;
    await tester.pumpWidget(screen(second));
    await tester.pumpAndSettle();
    formerSelect();
    formerOpenGarage();
    formerUnassigned();
    formerMore();
    await tester.pumpAndSettle();
    expect(second.queries, hasLength(1),
        reason: "Old pagination must not re-read the new customer's garage");
    expect(find.text('My EV'), findsOneWidget);
    expect(find.text('Continue without a vehicle'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('backgrounded private garage rejects retained selection and delayed GET', (
    tester,
  ) async {
    final api = ScopedVehicleFixture();
    addTearDown(api.close);
    addTearDown(() => tester.binding.handleAppLifecycleStateChanged(
      AppLifecycleState.resumed,
    ));
    await tester.pumpWidget(MaterialApp(
      home: ReservationVehiclePicker(
        api: api,
        connector: 'Type2',
        onExpired: () {},
      ),
    ));
    await tester.pumpAndSettle();
    final oldSelect = tester.widget<ListTile>(
      find.widgetWithText(ListTile, 'My EV'),
    ).onTap!;
    final oldMore = tester.widget<TextButton>(
      find.widgetWithText(TextButton, 'More vehicles'),
    ).onPressed!;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pumpAndSettle();
    oldSelect();
    oldMore();
    await tester.pumpAndSettle();
    expect(api.queries, hasLength(1));
    expect(find.text('My EV'), findsNothing);
    expect(tester.takeException(), isNull);
  });

}
