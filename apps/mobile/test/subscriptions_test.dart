import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/subscriptions.dart';
import 'test_support.dart';
import 'vendor_finance_test.dart' show VendorOperationStore, PausedVendorStore;

class SubscriptionApi extends FixtureApi {
  bool lost = false, wrongOwner = false;
  int writes = 0;
  final bodies = <Map<String, dynamic>>[];
  final plan = <String, dynamic>{
    'id': 7,
    'name': 'Published <literal> plan',
    'audience': 'customer',
    'available': true,
    'currency': 'KWD',
    'minor_units': 3,
    'price_minor': 1250,
    'interval': 'month',
    'entitlements': {'priority': true},
  };
  Map<String, dynamic> get summary => {
    'subscription': {
      'id': 4,
      'user_id': wrongOwner ? 9 : 1,
      'plan_id': 7,
      'status': 'pending',
      'cancel_at_period_end': false,
    },
    'plan': plan,
    'real_payment_processed': false,
    'ledger_balanced': true,
    'entitlements_active': false,
    'entitlements': [],
    'invoices': [
      {
        'id': 11,
        'subscription_id': 4,
        'currency': 'KWD',
        'minor_units': 3,
        'total_minor': 1313,
        'paid': false,
        'period_start': '2026-10-28',
        'period_end': '2026-11-28',
      },
    ],
  };
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    calls.add('$method $path');
    queries.add(query);
    if (expired)
      throw const ApiException(401, 'private-subscription-diagnostic');
    if (path == 'me') return {'id': 1, 'role': 'customer'};
    if (method == 'POST') {
      writes++;
      bodies.add({...body!});
      if (lost) throw const ApiException(0, 'private-subscription-diagnostic');
      return summary;
    }
    if (path == 'commercial/plans')
      return {
        'data': [plan],
        'current_page': int.parse(query['page'] ?? '1'),
        'last_page': 2,
        'total': 26,
      };
    if (path == 'commercial/subscriptions/4') return summary;
    return {'data': [], 'current_page': 1, 'last_page': 1, 'total': 0};
  }
}

Widget host(Widget view, {bool ar = false}) => MaterialApp(
  locale: Locale(ar ? 'ar' : 'en'),
  supportedLocales: const [Locale('en'), Locale('ar')],
  localizationsDelegates: GlobalMaterialLocalizations.delegates,
  home: view,
);
Future<void> confirm(WidgetTester t) async {
  await t.ensureVisible(find.byType(CheckboxListTile));
  await t.tap(find.byType(CheckboxListTile));
  await t.pumpAndSettle();
  await t.ensureVisible(find.byType(FilledButton));
  await t.tap(find.byType(FilledButton));
  await t.pumpAndSettle();
}

class DelayedSubscriptionApi extends SubscriptionApi {
  final waiting = Completer<dynamic>();
  @override
  Future<dynamic> request(String path, {
    String method = 'GET', Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path == 'commercial/subscriptions/4/events') return waiting.future;
    return super.request(path, method: method, body: body, query: query);
  }
}

void main() {
  test('paid-cycle actions require a valid authoritative billing deadline', () {
    final now = DateTime.utc(2026, 11, 29, 8);
    List<String> actions(dynamic value) => subscriptionActions({
      'status': 'active', 'cancel_at_period_end': false, 'period_end': value,
    }, now: now);
    expect(actions('2026-11-29 08:00:01'), contains('change_plan'));
    expect(actions('2026-11-29T12:00:01+04:00'), contains('change_plan'));
    for (final raw in [null, '2026-11-29T08:00:00Z',
      '2026-11-29T08:00:01', '2026-12-32T08:00:00Z',
      '2026-12-01T24:00:00Z', '2026-12-01T08:00:00+14:01',
      '2026-12-01']) {
      expect(actions(raw), ['cancel_now']);
    }
  });

  testWidgets('replacement subscription catalog invalidates retained enrollment action',
      (t) async {
    final old = SubscriptionApi(), next = SubscriptionApi();
    Widget screen(SubscriptionApi api) => host(SubscriptionsView(api: api, onExpired: () {}));
    await t.pumpWidget(screen(old));
    await t.pumpAndSettle();
    final action = t.widget<OutlinedButton>(
      find.widgetWithText(OutlinedButton, 'Enroll in this plan')).onPressed!;
    await t.pumpWidget(screen(next));
    await t.pumpAndSettle();
    action();
    await t.pumpAndSettle();
    expect(find.text('Published <literal> plan'), findsNothing);
    expect(find.byType(SubscriptionActionView), findsNothing);
    expect(next.calls, isEmpty);
    expect(old.writes, 0);
  });

  testWidgets('delayed subscription history cannot restore a revoked account',
      (t) async {
    final api = DelayedSubscriptionApi();
    var expired = 0;
    await t.pumpWidget(host(SubscriptionDetailView(
      api: api, onExpired: () => expired++, id: 4,
    )));
    await t.pump();
    await api.forgetSession();
    api.waiting.completeError(const ApiException(401, 'old session'));
    await t.pumpAndSettle();
    expect(find.text('Benefits are not active'), findsNothing);
    expect(find.text('Private subscription view closed. Reopen it to continue.'), findsOneWidget);
    expect(expired, 0);
    expect(api.writes, 0);
  });

  testWidgets('subscription lifecycle history formats verified event instants',
      (t) async {
    final api = DelayedSubscriptionApi();
    api.waiting.complete({
      'data': [
        {'id': 2, 'kind': 'subscribed', 'created_at': '2026-11-28T12:30:00+04:00'},
        {'id': 1, 'kind': 'renewal_invoiced', 'created_at': '2026-02-30T12:00:00Z'},
      ],
      'current_page': 1, 'last_page': 1, 'total': 2,
    });
    await t.pumpWidget(host(SubscriptionDetailView(api: api, onExpired: () {}, id: 4), ar: true));
    await t.pumpAndSettle();
    await t.scrollUntilVisible(find.text('وقت الحدث غير متاح'), 220,
      scrollable: find.byType(Scrollable).first);
    expect(find.text('وقت الحدث غير متاح'), findsOneWidget);
    expect(find.textContaining('2026-11-28T12:30:00+04:00'), findsNothing);
    expect(api.writes, 0);
  });

  testWidgets('mounted subscription action replacement cannot reuse original consent',
      (t) async {
    final old = SubscriptionApi(), next = SubscriptionApi();
    final store = VendorOperationStore();
    Widget screen(SubscriptionApi api) => host(SubscriptionActionView(
      api: api, onExpired: () {}, action: 'enroll', plan: api.plan, store: store,
    ));
    await t.pumpWidget(screen(old));
    await t.pumpAndSettle();
    await t.tap(find.byType(CheckboxListTile));
    await t.pumpAndSettle();
    final stale = t.widget<FilledButton>(find.byType(FilledButton)).onPressed!;
    await t.pumpWidget(screen(next));
    await t.pumpAndSettle();
    stale();
    await t.pumpAndSettle();
    expect(find.text('Private request closed. Reopen the operation.'), findsOneWidget);
    expect(find.byType(CheckboxListTile), findsNothing);
    expect(old.writes, 0);
    expect(next.writes, 0);
    expect(store.values, isEmpty);
  });

  testWidgets('background during persisted subscription consent never dispatches',
      (t) async {
    final api = SubscriptionApi(), store = PausedVendorStore();
    addTearDown(() => t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    await t.pumpWidget(host(SubscriptionActionView(
      api: api, onExpired: () {}, action: 'enroll', plan: api.plan, store: store,
    )));
    await t.pumpAndSettle();
    await t.tap(find.byType(CheckboxListTile));
    await t.pumpAndSettle();
    await t.tap(find.byType(FilledButton));
    await t.pump();
    await store.entered.future;
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await t.pump();
    store.release.complete();
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await t.pumpAndSettle();
    expect(api.writes, 0);
    expect(store.values.length, 1);
    expect(find.byType(FilledButton), findsNothing);
  });

  testWidgets(
    'account change during secure persistence blocks enrollment even before the route disposes',
    (t) async {
      final api = SubscriptionApi(), store = PausedVendorStore();
      await t.pumpWidget(
        host(
          SubscriptionActionView(
            api: api,
            onExpired: () {},
            action: 'enroll',
            plan: api.plan,
            store: store,
          ),
        ),
      );
      await t.pumpAndSettle();
      await t.ensureVisible(find.byType(CheckboxListTile));
      await t.tap(find.byType(CheckboxListTile));
      await t.pumpAndSettle();
      await t.ensureVisible(find.byType(FilledButton));
      await t.tap(find.byType(FilledButton));
      await t.pump();
      await store.entered.future;
      await api.forgetSession();
      store.release.complete();
      await t.pumpAndSettle();
      expect(api.writes, 0);
      expect(store.values.length, 1);
    },
  );

  testWidgets(
    'leaving enrollment during secure persistence cannot dispatch under a later session',
    (t) async {
      final api = SubscriptionApi(), store = PausedVendorStore();
      await t.pumpWidget(
        host(
          SubscriptionActionView(
            api: api,
            onExpired: () {},
            action: 'enroll',
            plan: api.plan,
            store: store,
          ),
        ),
      );
      await t.pumpAndSettle();
      await t.ensureVisible(find.byType(CheckboxListTile));
      await t.tap(find.byType(CheckboxListTile));
      await t.pumpAndSettle();
      await t.ensureVisible(find.byType(FilledButton));
      await t.tap(find.byType(FilledButton));
      await t.pump();
      await store.entered.future;
      await t.pumpWidget(const SizedBox());
      store.release.complete();
      await t.pumpAndSettle();
      expect(api.writes, 0);
      expect(store.values.length, 1);
    },
  );

  testWidgets(
    'a different plan cannot relabel or dispatch a saved unknown enrollment',
    (t) async {
      final api = SubscriptionApi()..lost = true,
          store = VendorOperationStore();
      await t.pumpWidget(
        host(
          SubscriptionActionView(
            api: api,
            onExpired: () {},
            action: 'enroll',
            plan: api.plan,
            store: store,
          ),
        ),
      );
      await t.pumpAndSettle();
      await confirm(t);
      await t.pumpWidget(const SizedBox());
      await t.pumpWidget(
        host(
          SubscriptionActionView(
            api: api,
            onExpired: () {},
            action: 'enroll',
            plan: {...api.plan, 'id': 8, 'name': 'Wrong new plan'},
            store: store,
          ),
        ),
      );
      await t.pumpAndSettle();
      expect(api.writes, 1);
      expect(find.text('Wrong new plan'), findsNothing);
      expect(
        t.widget<CheckboxListTile>(find.byType(CheckboxListTile)).onChanged,
        isNull,
      );
      expect(store.values.length, 1);
    },
  );

  test(
    'lifecycle controls respect unpaid, paid, scheduled and cancelled states',
    () {
      final now = DateTime.utc(2026, 10, 28);
      expect(
        subscriptionActions({
          'status': 'pending',
          'cancel_at_period_end': false,
        }, now: now),
        ['cancel_now'],
      );
      final active = {
        'status': 'active',
        'period_end': '2026-11-28T00:00:00Z',
        'cancel_at_period_end': false,
      };
      expect(subscriptionActions(active, now: now), [
        'change_plan',
        'cancel_at_period_end',
        'cancel_now',
      ]);
      expect(
        subscriptionActions({
          ...active,
          'cancel_at_period_end': true,
        }, now: now),
        ['resume', 'cancel_now'],
      );
      expect(subscriptionActions({'status': 'cancelled'}, now: now), isEmpty);
    },
  );

  testWidgets(
    'catalog uses exact authoritative precision and pagination without enrolling on read',
    (t) async {
      final api = SubscriptionApi();
      await t.pumpWidget(host(SubscriptionsView(api: api, onExpired: () {})));
      await t.pumpAndSettle();
      expect(find.textContaining('1.250 KWD'), findsOneWidget);
      expect(api.writes, 0);
      await t.ensureVisible(find.text('Next'));
      await t.tap(find.text('Next'));
      await t.pumpAndSettle();
      expect(api.queries.any((q) => q['page'] == '2'), true);
      expect(api.writes, 0);
    },
  );
  testWidgets(
    'unknown enrollment retains exact plan and key after process recreation',
    (t) async {
      final api = SubscriptionApi()..lost = true,
          store = VendorOperationStore();
      Widget screen() => host(
        SubscriptionActionView(
          api: api,
          onExpired: () {},
          action: 'enroll',
          plan: api.plan,
          store: store,
        ),
      );
      await t.pumpWidget(screen());
      await t.pumpAndSettle();
      expect(api.writes, 0);
      await confirm(t);
      expect(api.writes, 1);
      expect(store.values.length, 1);
      expect(
        find.textContaining('private-subscription-diagnostic'),
        findsNothing,
      );
      final first = api.bodies.single;
      await t.pumpWidget(const SizedBox());
      await t.pumpWidget(screen());
      await t.pumpAndSettle();
      expect(api.writes, 1);
      api.lost = false;
      await confirm(t);
      expect(api.bodies.last, first);
      expect(store.values, isEmpty);
    },
  );
  testWidgets(
    'foreign receipt never acknowledges a pending subscription operation',
    (t) async {
      final api = SubscriptionApi()..wrongOwner = true,
          store = VendorOperationStore();
      await t.pumpWidget(
        host(
          SubscriptionActionView(
            api: api,
            onExpired: () {},
            action: 'enroll',
            plan: api.plan,
            store: store,
          ),
        ),
      );
      await t.pumpAndSettle();
      await confirm(t);
      expect(store.values.length, 1);
      expect(find.text(subscriptionEn['done']!), findsNothing);
    },
  );
  testWidgets(
    'subscription details do not infer benefits from unpaid invoice or capture on load',
    (t) async {
      final api = SubscriptionApi();
      await t.pumpWidget(
        host(SubscriptionDetailView(api: api, onExpired: () {}, id: 4)),
      );
      await t.pumpAndSettle();
      expect(find.text('Benefits are not active'), findsOneWidget);
      expect(api.writes, 0);
      await t.scrollUntilVisible(
        find.text('No receipt'),
        250,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.textContaining('1.313 KWD'), findsOneWidget);
      expect(api.writes, 0);
    },
  );
  testWidgets(
    'Arabic lifecycle confirmation fits narrow screen and requires explicit consent',
    (t) async {
      t.view.physicalSize = const Size(390, 844);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.resetPhysicalSize);
      addTearDown(t.view.resetDevicePixelRatio);
      final api = SubscriptionApi();
      await t.pumpWidget(
        host(
          SubscriptionActionView(
            api: api,
            onExpired: () {},
            action: 'cancel_at_period_end',
            subscriptionId: 4,
            store: VendorOperationStore(),
          ),
          ar: true,
        ),
      );
      await t.pumpAndSettle();
      expect(
        Directionality.of(t.element(find.byType(CheckboxListTile))),
        TextDirection.rtl,
      );
      expect(api.writes, 0);
      expect(t.takeException(), isNull);
      await confirm(t);
      expect(api.bodies.single['action'], 'cancel_at_period_end');
      expect(api.bodies.single.containsKey('idempotency_key'), true);
    },
  );
  testWidgets(
    'expired subscription access hides details without exposing diagnostics',
    (t) async {
      final api = SubscriptionApi()..expired = true;
      var expired = 0;
      await t.pumpWidget(
        host(
          SubscriptionDetailView(api: api, onExpired: () => expired++, id: 4),
        ),
      );
      await t.pumpAndSettle();
      expect(expired, 1);
      expect(
        find.textContaining('private-subscription-diagnostic'),
        findsNothing,
      );
      expect(api.writes, 0);
    },
  );
  test(
    'summary rejects unbalanced or live evidence and mismatched invoice source',
    () {
      final api = SubscriptionApi();
      for (final data in [
        api.summary..['ledger_balanced'] = false,
        api.summary..['real_payment_processed'] = true,
        api.summary
          ..['invoices'] = [
            {'id': 1, 'subscription_id': 99, 'paid': true},
          ],
      ]) {
        expect(
          () => subscriptionSummary(data, 1, id: 4),
          throwsFormatException,
        );
      }
    },
  );
}
