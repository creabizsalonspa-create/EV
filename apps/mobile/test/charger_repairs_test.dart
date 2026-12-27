import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/charger_repairs.dart';
import 'test_support.dart';

class RepairApi extends FixtureApi {
  bool lose = false, unsafe = false, denied = false;
  bool showHistory = false;
  List<Map<String, dynamic>> historyRows = [];
  int attempts = 0, writes = 0;
  Map<String, dynamic>? first;
  Map<String, String>? lastReadQuery;
  final List<Map<String, String>> readQueries = [];
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (denied) throw const ApiException(401, 'PRIVATE identity detail');
    if (method == 'POST') {
      attempts++;
      first ??= Map<String, dynamic>.from(body!);
      expect(body, first);
      if (attempts == 1) writes++;
      if (lose) {
        lose = false;
        throw const ApiException(503, 'PRIVATE transport detail');
      }
      return {'state': 'open', 'version': 1};
    }
    if (path.endsWith('/history')) {
      return {
        'data': historyRows,
        'current_page': 1,
        'last_page': 1,
      };
    }
    lastReadQuery = Map<String, String>.from(query);
    readQueries.add(lastReadQuery!);
    final requested = query['focus_order_id'] != null ? 2
        : int.tryParse(query['page'] ?? '1') ?? 1;
    return {
      'data': showHistory
          ? [
              {
                'id': 44,
                'alert_id': 7,
                'state': 'closed',
                'version': 4,
                'recovery_observation_id': 9,
              },
            ]
          : <dynamic>[],
      'current_page': requested,
      if (query['focus_order_id'] != null) 'focus_page': requested,
      'last_page': 1,
      'total': 0,
      'can_manage': true,
      'commands_sent': false,
      'capacity_changed': unsafe,
      'physical_repair_verified': false,
    };
  }
}

Widget app(RepairApi api, VoidCallback expired,
    {int? orderId, int? alertId}) => MaterialApp(
  home: ChargerRepairsView(
    api: api,
    companyId: 2,
    chargerId: 3,
    initialOrderId: orderId,
    initialAlertId: alertId,
    onExpired: expired,
  ),
);
void main() {
  testWidgets(
    'repair history displays only retained source evidence and fails closed for legacy closure',
    (tester) async {
      final receipt = {
        'status': 'source_recovery_recorded',
        'physical_repair_verified': false,
        'reviewed_at': '2026-12-04T09:02:00+04:00',
        'fault': {
          'source_event_id': 1,
          'occurred_at': '2026-12-04T04:00:00Z',
          'fingerprint': 'PRIVATE_DIGEST',
        },
        'recovery': {
          'source_event_id': 2,
          'occurred_at': '2026-12-04T04:58:00Z',
        },
        'latest': {
          'source_event_id': 3,
          'occurred_at': '2026-12-04T04:59:00Z',
        },
      };
      final api = RepairApi()
        ..showHistory = true
        ..historyRows = [
          {
            'state': 'closed',
            'version': 4,
            'created_at': '2026-12-04T09:00:00+04:00',
            'note': 'Synthetic review closed',
            'closure_evidence': receipt,
          },
          {
            'state': 'closed',
            'version': 1,
            'created_at': '2026-12-03T05:00:00Z',
            'note': 'Legacy repair review',
          },
          for (final invalid in [
            {...receipt, 'reviewed_at': '2026-02-30T05:02:00Z'},
            {
              ...receipt,
              'recovery': {
                'source_event_id': 1,
                'occurred_at': '2026-12-04T04:58:00Z',
              },
            },
            {...receipt, 'reviewed_at': '2026-12-04T09:04:00+04:00'},
            {
              ...receipt,
              'latest': {
                'source_event_id': 2,
                'occurred_at': '2026-12-04T04:59:00Z',
              },
            },
          ])
            {
              'state': 'closed',
              'version': 1,
              'created_at': '2026-12-03T05:00:00Z',
              'note': 'Synthetic malformed closure',
              'closure_evidence': invalid,
            },
        ];
      await tester.pumpWidget(app(api, () {}));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Repair history'));
      await tester.pumpAndSettle();
      expect(find.text('Historical source recovery recorded'), findsOneWidget);
      final history = tester.element(find.text('Repair history'));
      final clock = MaterialLocalizations.of(history);
      final date = clock.formatCompactDate(DateTime.utc(2026, 12, 4));
      String display(int hour, [int minute = 0]) {
        final time = clock.formatTimeOfDay(
          TimeOfDay(hour: hour, minute: minute),
          alwaysUse24HourFormat: MediaQuery.alwaysUse24HourFormatOf(history),
        );
        return '$date · $time · \u2068UTC\u2069';
      }

      expect(find.text('#4 · ${display(5)}'), findsOneWidget);
      expect(find.text('Fault #1 · ${display(4)}'), findsOneWidget);
      expect(find.text(display(5, 2)), findsOneWidget);
      expect(find.textContaining('2026-12-04T'), findsNothing);
      expect(find.textContaining('Recovery #2'), findsOneWidget);
      expect(find.textContaining('Latest observation #3'), findsOneWidget);
      expect(find.text('Physical repair not verified'), findsOneWidget);
      expect(find.text('Closure evidence requires review'), findsNWidgets(5));
      expect(find.textContaining('PRIVATE_DIGEST'), findsNothing);
      expect(api.attempts, 0);
    },
  );

  testWidgets('repair alert focuses older scoped page only once', (tester) async {
    final api = RepairApi();
    await tester.pumpWidget(app(api, () {}, orderId: 44, alertId: 7));
    await tester.pumpAndSettle();
    expect(api.readQueries.first['focus_order_id'], '44');
    expect(api.readQueries.first['page'], '1');
    expect(find.text('Repair work orders'), findsOneWidget);
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(api.lastReadQuery?['page'], '2');
    expect(api.lastReadQuery?.containsKey('focus_order_id'), false);
  });

  testWidgets('new alert selection refreshes prefilled repair alert', (tester) async {
    final api = RepairApi();
    await tester.pumpWidget(app(api, () {}, alertId: 7));
    await tester.pumpAndSettle();
    expect(find.byType(TextField), findsOneWidget);
    expect(tester.widget<TextField>(find.byType(TextField)).controller?.text, '7');
    await tester.pumpWidget(app(api, () {}, alertId: 9));
    await tester.pumpAndSettle();
    expect(tester.widget<TextField>(find.byType(TextField)).controller?.text, '9');
  });

  testWidgets(
    'lost repair receipt keeps the original version and identity for explicit resolution',
    (tester) async {
      final api = RepairApi()..lose = true;
      await tester.pumpWidget(app(api, () {}));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField), '7');
      await tester.tap(find.text('Open repair work order'));
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byType(TextField).last,
        'Private synthetic repair note',
      );
      await tester.pump();
      await tester.tap(find.text('Save'));
      await tester.pumpAndSettle();
      expect(api.attempts, 1);
      expect(api.writes, 1);
      expect(find.textContaining('Repair update uncertain.'), findsOneWidget);
      expect(find.text('Open repair work order'), findsNothing);
      expect(find.textContaining('PRIVATE'), findsNothing);
      await tester.tap(find.text('Refresh'));
      await tester.pumpAndSettle();
      expect(api.attempts, 1);
      await tester.tap(find.text('Resolve original repair update'));
      await tester.pumpAndSettle();
      expect(api.attempts, 2);
      expect(api.writes, 1);
      expect(api.first!['expected_version'], 0);
      expect(find.text('Open repair work order'), findsOneWidget);
    },
  );
  testWidgets(
    'unexpected repair capability fails closed and expiry clears private state',
    (tester) async {
      final api = RepairApi()..unsafe = true;
      var expired = 0;
      await tester.pumpWidget(app(api, () => expired++));
      await tester.pumpAndSettle();
      expect(find.text('Open repair work order'), findsNothing);
      api.unsafe = false;
      await tester.tap(find.text('Refresh'));
      await tester.pumpAndSettle();
      expect(find.text('Open repair work order'), findsOneWidget);
      api.denied = true;
      await tester.tap(find.text('Refresh'));
      await tester.pumpAndSettle();
      expect(expired, 1);
      expect(find.text('Open repair work order'), findsNothing);
      expect(find.textContaining('PRIVATE'), findsNothing);
    },
  );
}
