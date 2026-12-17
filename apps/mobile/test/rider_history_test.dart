import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/rider_history.dart';
import 'test_support.dart';

class HistoryApi extends FixtureApi {
  final paths = <String>[];
  bool current = true;
  Completer<dynamic>? delayed;
  @override
  bool Function() sessionFence() =>
      () => current;
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    expect(method, 'GET');
    paths.add(path);
    if (delayed != null) return delayed!.future;
    return page(query['kind'] ?? 'events');
  }

  Map<String, dynamic> page(String kind) => {
    'read_only': true,
    'hardware_verified': false,
    'kind': kind,
    'current_page': 1,
    'last_page': 1,
    'total': 1,
    'data': [
      kind == 'events'
          ? {'id': 1, 'action': 'token.revoked', 'created_at': '2026-11-07'}
          : {
              'id': 2,
              'state': 'source_ended',
              'source_start_observed': true,
              'source_end_observed': false,
              'protocol': '2.0.1',
              'charging_session_id': 8,
              'created_at': '2026-11-07',
            },
    ],
  };
}

Widget scopedHistory(HistoryApi api, {int? tokenId, int? companyId, int? grantId}) =>
    MaterialApp(
      home: RiderHistoryView(
        api: api,
        onExpired: () {},
        tokenId: tokenId,
        companyId: companyId,
        grantId: grantId,
      ),
    );

void main() {
  testWidgets('mounted token change hides old rows and ignores the old response',
      (tester) async {
    final api = HistoryApi();
    await tester.pumpWidget(scopedHistory(api, tokenId: 4));
    await tester.pumpAndSettle();
    expect(find.text('Token revoked'), findsOneWidget);

    final old = Completer<dynamic>();
    api.delayed = old;
    await tester.tap(find.text('Card charging attempts'));
    await tester.pump();
    final fresh = Completer<dynamic>();
    api.delayed = fresh;
    await tester.pumpWidget(scopedHistory(api, tokenId: 7));
    await tester.pump();
    expect(api.paths.last, 'rider-access/tokens/7/activity');
    expect(find.text('Token revoked'), findsNothing);
    expect(find.byType(LinearProgressIndicator), findsOneWidget);

    old.complete(api.page('sessions'));
    await tester.pump();
    expect(find.text('Source evidence requires review'), findsNothing);
    expect(find.byType(LinearProgressIndicator), findsOneWidget);

    fresh.complete({
      ...api.page('events'),
      'data': [{'id': 9, 'action': 'token.registered'}],
    });
    await tester.pumpAndSettle();
    expect(find.text('Token registered'), findsOneWidget);
    expect(find.text('Token revoked'), findsNothing);
  });

  testWidgets('mounted API and grant replacement captures only the new scope',
      (tester) async {
    final old = HistoryApi()..delayed = Completer<dynamic>();
    await tester.pumpWidget(scopedHistory(old, companyId: 5, grantId: 9));
    await tester.pump();
    old.current = false;
    final fresh = HistoryApi();
    await tester.pumpWidget(scopedHistory(fresh, companyId: 6, grantId: 10));
    await tester.pumpAndSettle();
    expect(fresh.paths.single,
        'vendor-ops/companies/6/rider-grants/10/activity');
    expect(find.text('Token revoked'), findsOneWidget);
    old.delayed!.complete({
      ...old.page('events'),
      'data': [{'id': 11, 'action': 'token.registered'}],
    });
    await tester.pumpAndSettle();
    expect(find.text('Token registered'), findsNothing);
    expect(find.text('Token revoked'), findsOneWidget);
  });

  testWidgets('scope replacement after backgrounding requires explicit refresh',
      (tester) async {
    final api = HistoryApi();
    await tester.pumpWidget(scopedHistory(api, tokenId: 4));
    await tester.pumpAndSettle();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpWidget(scopedHistory(api, tokenId: 7));
    await tester.pumpAndSettle();
    expect(api.paths, hasLength(1));
    expect(find.text('Token revoked'), findsNothing);
    expect(find.text('History hidden. Refresh to reload.'), findsOneWidget);
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(api.paths.last, 'rider-access/tokens/7/activity');
    expect(find.text('Token revoked'), findsOneWidget);
  });

  testWidgets(
    'customer history refuses to label incomplete source evidence as ended',
    (tester) async {
      final api = HistoryApi();
      await tester.pumpWidget(
        MaterialApp(
          home: RiderHistoryView(api: api, onExpired: () {}, tokenId: 4),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Token revoked'), findsOneWidget);
      expect(api.paths.single, 'rider-access/tokens/4/activity');
      await tester.tap(find.text('Card charging attempts'));
      await tester.pumpAndSettle();
      expect(find.text('Source evidence requires review'), findsOneWidget);
      expect(find.text('Source start and end observed'), findsNothing);
      expect(find.text('Token revoked'), findsNothing);
    },
  );
  testWidgets('operator route clears on background until explicit refresh', (
    tester,
  ) async {
    final api = HistoryApi();
    await tester.pumpWidget(
      MaterialApp(
        home: RiderHistoryView(
          api: api,
          onExpired: () {},
          companyId: 5,
          grantId: 9,
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(api.paths.single, 'vendor-ops/companies/5/rider-grants/9/activity');
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    expect(find.text('Token revoked'), findsNothing);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(api.paths, hasLength(1));
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(find.text('Token revoked'), findsOneWidget);
  });
  testWidgets(
    'delayed result cannot repopulate a changed authenticated context',
    (tester) async {
      final api = HistoryApi()..delayed = Completer<dynamic>();
      await tester.pumpWidget(
        MaterialApp(
          home: RiderHistoryView(api: api, onExpired: () {}, tokenId: 4),
        ),
      );
      await tester.pump();
      api.current = false;
      api.delayed!.complete(api.page('events'));
      await tester.pumpAndSettle();
      expect(find.text('Token revoked'), findsNothing);
    },
  );
}
