import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/vehicle_battery.dart';
import 'test_support.dart';

class BatteryApi extends FixtureApi {
  Map<String, dynamic> prefs = {
    'vehicle_id': 3,
    'connector_type': 'Type2',
    'alerts_enabled': true,
    'threshold_percent': 20,
    'version': 1,
    'can_simulate': true,
    'telemetry_source':'SIMULATOR_ONLY',
  };
  final observations = <Map<String, dynamic>>[];
  Map<String, dynamic>? saved;
  bool loseFirst = false, corruptReceipt = false, losePreferenceAck = false, failRead = false;
  int preferenceWrites = 0;
  int epoch=0, reads=0;
  final changes=StreamController<int>.broadcast(sync:true);
  @override
  Stream<int> get sessionEvents=>changes.stream;
  @override
  bool Function() sessionFence(){final original=epoch;return ()=>epoch==original;}
  void rotate(){epoch++;changes.add(epoch);}
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (method == 'PUT') {
      preferenceWrites++;
      saved = Map.from(body!);
      prefs = {...prefs, ...body, 'version': (prefs['version'] as int) + 1};
      if (losePreferenceAck) throw const ApiException(503, 'Unknown preference update');
      return prefs;
    }
    if (path.endsWith('/battery-simulation')) {
      observations.add(Map.from(body!));
      if (loseFirst && observations.length == 1)
        throw const ApiException(503, 'Unknown observation result');
      final alerted=prefs['alerts_enabled']==true &&
          (body['battery_percent'] as int)<=(prefs['threshold_percent'] as int);
      return {
        'source': corruptReceipt?'vehicle_api':'simulator',
        'battery_percent':body['battery_percent'],
        'threshold_percent':prefs['threshold_percent'],
        'alerts_enabled':prefs['alerts_enabled'],
        'preferences_version':prefs['version'],
        'notification_id':alerted?42:null,
        'alerted':alerted,
      };
    }
    reads++;
    if (failRead) throw const ApiException(503, 'Read unavailable');
    return prefs;
  }
}

Widget page(EvApi api, {ValueChanged<String>? discover}) => MaterialApp(
  home: Scaffold(
    body: SingleChildScrollView(
      child: VehicleBatteryView(
        api: api,
        vehicleId: 3,
        onExpired: () {},
        onDiscover: discover ?? (_) {},
      ),
    ),
  ),
);
void main() {
  testWidgets('unconfirmed preference write retires stale version until successful refresh', (tester) async {
    final api = BatteryApi()..losePreferenceAck = true;
    addTearDown(api.close);
    addTearDown(api.changes.close);
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    final save = tester.widget<TextButton>(
      find.widgetWithText(TextButton, 'Save battery preferences'),
    ).onPressed!;
    await tester.enterText(find.byType(TextField).first, '10');
    await tester.tap(find.text('Save battery preferences'));
    await tester.pumpAndSettle();
    expect(api.preferenceWrites, 1);
    expect(find.text('Save battery preferences'), findsNothing);
    expect(find.text('Record simulator observation'), findsNothing);
    expect(find.textContaining('Battery preference update not confirmed.'), findsOneWidget);
    save();
    api.failRead = true;
    await tester.tap(find.text('Refresh preferences'));
    await tester.pumpAndSettle();
    expect(api.preferenceWrites, 1);
    expect(find.text('Save battery preferences'), findsNothing);
    expect(find.textContaining('Battery preference update not confirmed.'), findsOneWidget);
    api.failRead = false;
    api.losePreferenceAck = false;
    await tester.tap(find.text('Refresh preferences'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Battery preference update not confirmed.'), findsNothing);
    expect(tester.widget<TextField>(find.byType(TextField).first).controller!.text, '10');
    await tester.enterText(find.byType(TextField).first, '12');
    await tester.tap(find.text('Save battery preferences'));
    await tester.pumpAndSettle();
    expect(api.preferenceWrites, 2);
    expect(api.saved!['expected_version'], 2);
  });

  testWidgets('new unconfirmed simulation never retains an earlier success announcement', (tester) async {
    final api = BatteryApi();
    addTearDown(api.close);
    addTearDown(api.changes.close);
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    final record = find.text('Record simulator observation');
    await tester.ensureVisible(record);
    await tester.tap(record);
    await tester.pumpAndSettle();
    expect(find.text('Simulated alert saved in Notifications.'), findsOneWidget);
    api.corruptReceipt = true;
    await tester.ensureVisible(record);
    await tester.tap(record);
    await tester.pumpAndSettle();
    expect(find.text('Simulated alert saved in Notifications.'), findsNothing);
    expect(find.text('Retry same simulator observation'), findsOneWidget);
    expect(api.observations.length, 2);
  });

  testWidgets(
    'persist preferences with server version and launch compatible discovery',
    (tester) async {
      final api = BatteryApi();
      addTearDown(api.close);
      String? chosen;
      await tester.pumpWidget(page(api, discover: (value) => chosen = value));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).first, '١٠');
      await tester.tap(find.byType(CheckboxListTile));
      await tester.tap(find.text('Save battery preferences'));
      await tester.pumpAndSettle();
      expect(api.saved, {
        'alerts_enabled': false,
        'threshold_percent': 10,
        'expected_version': 1,
      });
      await tester.ensureVisible(find.text('Find compatible chargers'));
      await tester.tap(find.text('Find compatible chargers'));
      expect(chosen, 'Type2');
      expect(api.saved!.containsKey('latitude'), false);
    },
  );
  testWidgets('unknown observation retries the frozen key and percentage', (
    tester,
  ) async {
    final api = BatteryApi()..loseFirst = true;
    addTearDown(api.close);
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Record simulator observation'));
    await tester.tap(find.text('Record simulator observation'));
    await tester.pumpAndSettle();
    expect(
      tester.widget<TextField>(find.byType(TextField).last).enabled,
      false,
    );
    await tester.ensureVisible(find.text('Retry same simulator observation'));
    await tester.tap(find.text('Retry same simulator observation'));
    await tester.pumpAndSettle();
    expect(api.observations.length, 2);
    expect(api.observations[0], api.observations[1]);
    expect(
      find.text('Simulated alert saved in Notifications.'),
      findsOneWidget,
    );
  });
  testWidgets(
    'simulator controls stay absent when server capability is disabled',
    (tester) async {
      final api = BatteryApi()..prefs['can_simulate'] = false;
      addTearDown(api.close);
      await tester.pumpWidget(page(api));
      await tester.pumpAndSettle();
      expect(find.text('Record simulator observation'), findsNothing);
      expect(find.text('Save battery preferences'), findsOneWidget);
    },
  );
  testWidgets('inactive battery widget requires explicit foreground refresh',(tester) async {
    final api=BatteryApi();
    addTearDown(api.close);
    addTearDown(api.changes.close);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    addTearDown(()=>tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    expect(api.reads,0);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(api.reads,0);
    await tester.tap(find.text('Refresh preferences'));
    await tester.pumpAndSettle();
    expect(api.reads,1);
  });
  testWidgets('account rotation erases pending simulation and blocks stale retry',(tester) async {
    final api=BatteryApi()..loseFirst=true;
    addTearDown(api.close);
    addTearDown(api.changes.close);
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Record simulator observation'));
    await tester.tap(find.text('Record simulator observation'));
    await tester.pumpAndSettle();
    final retry=find.widgetWithText(TextButton,'Retry same simulator observation');
    final stale=tester.widget<TextButton>(retry).onPressed!;
    api.rotate();
    await tester.pumpAndSettle();
    expect(retry,findsNothing);
    stale();
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    expect(api.observations.length,1);
    expect(api.reads,1);
    expect(find.text('Find compatible chargers'),findsNothing);
  });
  testWidgets('mismatched simulation source retains identical retry and never claims alert',(tester) async {
    final api=BatteryApi()..corruptReceipt=true;
    addTearDown(api.close);
    addTearDown(api.changes.close);
    await tester.pumpWidget(page(api));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Record simulator observation'));
    await tester.tap(find.text('Record simulator observation'));
    await tester.pumpAndSettle();
    expect(find.text('Simulated alert saved in Notifications.'),findsNothing);
    api.corruptReceipt=false;
    await tester.ensureVisible(find.text('Retry same simulator observation'));
    await tester.tap(find.text('Retry same simulator observation'));
    await tester.pumpAndSettle();
    expect(api.observations.length,2);
    expect(api.observations[0],api.observations[1]);
    expect(find.text('Simulated alert saved in Notifications.'),findsOneWidget);
  });
}
