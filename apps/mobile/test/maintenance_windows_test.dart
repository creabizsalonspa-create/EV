import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/maintenance_windows.dart';
import 'package:creabiz_ev/reservation_times.dart';
import 'test_support.dart';

class MaintenanceApi extends FixtureApi {
  int creates=0;
  int epoch = 0;
  final changes = StreamController<int>.broadcast(sync: true);

  @override
  Stream<int> get sessionEvents => changes.stream;

  @override
  bool Function() sessionFence() {
    final captured = epoch;
    return () => captured == epoch;
  }

  void retire() => changes.add(++epoch);
  int deletes = 0;
  int connectorId = 3;
  Completer<dynamic>? pendingRead;
  Map<String,dynamic>? original;
  @override
  Future<dynamic> request(String path, {String method='GET', Map<String,dynamic>? body, Map<String,String> query=const {}}) async {
    if (method == 'DELETE') deletes++;
    expect(path,'vendor-ops/companies/1/chargers/2/connectors/3/maintenance-windows');
    if(method=='POST') {
      creates++;
      if(original==null) {
        original=Map<String,dynamic>.from(body!);
        throw const ApiException(503,'PRIVATE LOST RESPONSE');
      }
      expect(body,original);
      return {'id':7};
    }
    expect(method,'GET');
    if (pendingRead case final pending?) return pending.future;
    return {'current_page':1,'last_page':1,'total':original==null?0:1,'data':[
      if(original!=null){'id':7,'connector_id':connectorId,'evidence':'SIMULATED_ADMISSION_POLICY','commands_sent':false,'starts_at':original!['starts_at'],'ends_at':original!['ends_at'],'reason':original!['reason'],'cancelled_at':null},
    ]};
  }
}

void main() {
  for (final language in ['en', 'ar']) {
    testWidgets('maintenance history localizes valid and invalid clocks ($language)',
        (tester) async {
      final api = MaintenanceApi()..original = {
        'starts_at': '2027-01-15T13:00:00+04:00',
        'ends_at': '2027-02-30T10:00:00Z',
        'reason': 'Connector inspection',
      };
      addTearDown(api.close);
      addTearDown(api.changes.close);
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: MaintenanceWindowsView(
          api: api, companyId: 1, chargerId: 2, connectorId: 3,
          canManage: false, operational: true, onExpired: () {},
        ),
      ));
      await tester.pumpAndSettle();
      final context = tester.element(find.byType(MaintenanceWindowsView));
      final expectedStart = serverEventTime(context, '2027-01-15T09:00:00Z');
      expect(expectedStart, contains('UTC'));
      expect(find.text(expectedStart), findsOneWidget);
      expect(find.text(language == 'ar'
          ? 'وقت الحدث غير متاح'
          : 'Event time unavailable'), findsOneWidget);
      expect(find.textContaining('2027-01-15T13:00:00+04:00'), findsNothing);
      expect(find.textContaining('2027-02-30T10:00:00Z'), findsNothing);
      expect(api.creates + api.deletes, 0);
    });
  }

  testWidgets('same API session rotation clears maintenance data and controls', (tester) async {
    final api = MaintenanceApi()..original = {
      'starts_at': '2027-01-15T09:00:00Z',
      'ends_at': '2027-01-15T10:00:00Z',
      'reason': 'Private maintenance record',
    };
    addTearDown(api.close);
    addTearDown(api.changes.close);
    await tester.pumpWidget(MaterialApp(home: MaintenanceWindowsView(
      api: api, companyId: 1, chargerId: 2, connectorId: 3,
      canManage: true, operational: true, onExpired: () {},
    )));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.text('Private maintenance record'), 150,
        scrollable: find.byType(Scrollable).first);
    expect(find.text('Private maintenance record'), findsOneWidget);
    api.retire();
    await tester.pumpAndSettle();
    expect(find.text('Private maintenance record'), findsNothing);
    expect(find.text('Cancel maintenance'), findsNothing);
    expect(api.deletes, 0);
  });

  testWidgets('replacing the maintenance API retires an open confirmation', (tester) async {
    final original = MaintenanceApi()..original = {
      'starts_at': '2027-01-15T09:00:00Z',
      'ends_at': '2027-01-15T10:00:00Z',
      'reason': 'Original connector inspection',
    };
    final replacement = MaintenanceApi();
    addTearDown(original.close);
    addTearDown(replacement.close);
    final selectedApi = ValueNotifier<MaintenanceApi>(original);
    addTearDown(selectedApi.dispose);
    await tester.pumpWidget(MaterialApp(home: ValueListenableBuilder<MaintenanceApi>(
      valueListenable: selectedApi,
      builder: (_, api, _) => MaintenanceWindowsView(
        api: api, companyId: 1, chargerId: 2, connectorId: 3,
        canManage: true, operational: true, onExpired: () {},
      ),
    )));
    await tester.pumpAndSettle();
    final cancel = find.text('Cancel maintenance');
    await tester.scrollUntilVisible(cancel, 150, scrollable: find.byType(Scrollable).first);
    await tester.tap(cancel);
    await tester.pumpAndSettle();
    selectedApi.value = replacement;
    await tester.pumpAndSettle();
    await tester.tap(find.text('Confirm'));
    await tester.pumpAndSettle();
    expect(find.text('Original connector inspection'), findsNothing);
    expect(original.deletes + replacement.deletes, 0);
    expect(tester.takeException(), isNull);
  });

  testWidgets('maintenance cannot display or cancel a row for another connector', (tester) async {
    final api = MaintenanceApi()
      ..connectorId = 4
      ..original = {
        'starts_at': '2027-01-15T09:00:00Z',
        'ends_at': '2027-01-15T10:00:00Z',
        'reason': 'Planned connector inspection',
      };
    addTearDown(api.close);
    await tester.pumpWidget(MaterialApp(home: MaintenanceWindowsView(
      api: api, companyId: 1, chargerId: 2, connectorId: 3,
      canManage: true, operational: true, onExpired: () {},
    )));
    await tester.pumpAndSettle();
    expect(find.text('Planned connector inspection'), findsNothing);
    expect(find.text('Cancel maintenance'), findsNothing);
    api.connectorId = 3;
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.text('Planned connector inspection'), 150,
        scrollable: find.byType(Scrollable).first);
    expect(find.text('Planned connector inspection'), findsOneWidget);
    expect(api.creates, 0);
  });

  testWidgets('maintenance announces loading and a confirmed empty history', (tester) async {
    final pending = Completer<dynamic>();
    final api = MaintenanceApi()..pendingRead = pending;
    addTearDown(api.close);
    await tester.pumpWidget(MaterialApp(home: MaintenanceWindowsView(
      api: api, companyId: 1, chargerId: 2, connectorId: 3,
      canManage: false, operational: true, onExpired: () {},
    )));
    final progress = find.byType(LinearProgressIndicator);
    expect(tester.widget<LinearProgressIndicator>(progress).semanticsLabel,
        'Loading maintenance windows');
    expect(find.text('No scheduled maintenance.'), findsNothing);
    pending.complete({'current_page': 1, 'last_page': 1, 'total': 0, 'data': []});
    await tester.pumpAndSettle();
    expect(progress, findsNothing);
    expect(find.ancestor(
      of: find.text('No scheduled maintenance.'),
      matching: find.byWidgetPredicate((widget) =>
          widget is Semantics && widget.properties.liveRegion == true),
    ), findsOneWidget);
  });

  testWidgets('uncertain scheduling freezes the original intent and only retries explicitly', (tester) async {
    final api=MaintenanceApi();
    await tester.pumpWidget(MaterialApp(home:MaintenanceWindowsView(api:api,companyId:1,chargerId:2,connectorId:3,canManage:true,operational:true,onExpired:(){})));
    await tester.pumpAndSettle();
    final fields=find.byType(TextFormField);
    await tester.enterText(fields.at(0),'2027-01-15T09:00:00Z');
    await tester.enterText(fields.at(1),'2027-01-15T10:00:00Z');
    await tester.enterText(fields.at(2),'Planned connector inspection');
    await tester.ensureVisible(find.text('Schedule maintenance'));
    await tester.tap(find.text('Schedule maintenance'));
    await tester.pumpAndSettle();
    await tester.pump(const Duration(seconds:30));
    expect(api.creates,1);
    expect(find.textContaining('PRIVATE LOST RESPONSE'),findsNothing);
    expect(tester.widget<TextFormField>(fields.first).enabled,false);
    await tester.ensureVisible(find.text('Retry saved request'));
    await tester.tap(find.text('Retry saved request'));
    await tester.pumpAndSettle();
    expect(api.creates,2);
    await tester.scrollUntilVisible(find.text('Planned connector inspection'),150,scrollable:find.byType(Scrollable).first);
    expect(find.text('Planned connector inspection'),findsOneWidget);
  });
}
