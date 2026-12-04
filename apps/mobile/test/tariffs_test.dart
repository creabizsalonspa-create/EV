import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/money_input.dart';
import 'package:creabiz_ev/tariffs.dart';
import 'test_support.dart';

class PricingApi extends FixtureApi {
  final publications = <Map<String, dynamic>>[];
  int reads = 0;
  Completer<void>? pendingPublication;
  bool uncertain = false, expired = false, futureFirst = false, missingAuthority = false;
  bool scheduleCapability = false;
  int price = 125, version = 1;
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (expired) throw const ApiException(401, 'expired');
    expect(path, 'stations/8/tariffs');
    if (method == 'POST') {
      publications.add({...body!});
      if (pendingPublication != null) await pendingPublication!.future;
      price = body['rate_minor_per_kwh'] as int;
      version++;
      if (uncertain) {
        uncertain = false;
        throw const ApiException(0, 'lost acknowledgement');
      }
      return {'id': version};
    }
    reads++;
    final effective = {
      'id': version, 'station_id': 8,
      'rate_minor_per_kwh': price, 'tax_bps': 500,
      'commission_bps': 1250, 'minor_units': 2, 'currency': 'AED',
      'effective_from': '2026-10-27T00:00:00Z',
    };
    return {
      'data': [
        if (futureFirst) {...effective, 'id': 99,
          'rate_minor_per_kwh': 999, 'effective_from': '2026-12-01T00:00:00Z'},
        effective,
      ],
      if (!missingAuthority) 'active_tariff': effective,
      'active_tariff_context_matches': true,
      'schedule_review_available': scheduleCapability,
      'tariff_as_of': '2026-11-25T00:00:00Z',
      'current_page': 1,
      'last_page': 1,
      'total': futureFirst ? 2 : 1,
      'pricing_context': {
        'currency': 'AED',
        'minor_units': 2,
        'evidence': 'SIMULATED',
      },
    };
  }
}

Widget app(PricingApi api, VoidCallback expired, {bool admin = false}) => MaterialApp(
  locale: const Locale('ar'),
  supportedLocales: const [Locale('en'), Locale('ar')],
  localizationsDelegates: const [
    GlobalMaterialLocalizations.delegate,
    GlobalWidgetsLocalizations.delegate,
    GlobalCupertinoLocalizations.delegate,
  ],
  home: TariffWorkspaceView(
    api: api,
    onExpired: expired,
    admin: admin,
    station: const {
      'id': 8,
      'name': 'Literal محطة',
      'currency': 'AED',
      'minor_units': 2,
    },
  ),
);
Map<String, dynamic> scheduledFixture() => {
  'evidence': 'SIMULATED', 'physical_availability_verified': false,
  'pricing_context': {'currency': 'AED', 'minor_units': 2},
  'server_time': '2026-11-29T02:00:00+00:00',
  'active_tariff': {'id': 1, 'station_id': 8, 'currency': 'AED', 'minor_units': 2,
    'rate_minor_per_kwh': 125, 'tax_bps': 500, 'commission_bps': 1250,
    'effective_from': '2026-11-29 01:00:00'},
  'pending_tariff': null, 'active_tariff_context_matches': true,
  'pending_tariff_context_matches': false,
};
class ScheduleApi extends FixtureApi {
  final posts = <Map<String, dynamic>>[];
  final payload = scheduledFixture();
  bool lose = false;
  @override
  Future<dynamic> request(String path, {String method = 'GET', Map<String, dynamic>? body,
      Map<String, String> query = const {}}) async {
    expect(path, 'stations/8/tariffs/schedule');
    if (method == 'GET') return payload;
    final intent = body!;
    posts.add({...intent});
    final receipt = {'id': posts.length + 1, 'station_id': 8,
      'currency': intent['expected_currency'], 'minor_units': intent['expected_minor_units'],
      'rate_minor_per_kwh': intent['rate_minor_per_kwh'], 'tax_bps': intent['tax_bps'],
      'commission_bps': intent['commission_bps'],
      'effective_from': (intent['effective_at'] as String).replaceFirst('T', ' ').replaceFirst('Z', '')};
    payload['pending_tariff'] = receipt; payload['pending_tariff_context_matches'] = true;
    if (lose) throw const ApiException(0, 'lost acknowledgement');
    return receipt;
  }
}
void main() {
  test('scheduled authority rejects contradictory denomination and activation', () {
    final data = scheduledFixture();
    expect(ScheduledTariffReview.parse(data, 8, 'AED', 2).active!['id'], 1);
    expect(() => ScheduledTariffReview.parse(data, 9, 'AED', 2), throwsFormatException);
    expect(() => ScheduledTariffReview.parse({...data, 'active_tariff_context_matches': false}, 8, 'AED', 2), throwsFormatException);
    expect(() => ScheduledTariffReview.parse({...data, 'pending_tariff': data['active_tariff'],
      'pending_tariff_context_matches': true}, 8, 'AED', 2), throwsFormatException);
    expect(ScheduledTariffReview.utcSecond('2026-02-30T01:00:00Z'), isNull);
    expect(() => ScheduledTariffReview.parse({...data, 'server_time': '2026-11-29T03:00:00+01:00'}, 8, 'AED', 2), throwsFormatException);
  });
  testWidgets('native schedule creation and correction are bound to reviewed versions', (tester) async {
    final api = ScheduleApi();
    addTearDown(api.close);
    await tester.pumpWidget(MaterialApp(home: ScheduledTariffView(api: api, onExpired: () {},
      stationId: 8, currency: 'AED', precision: 2)));
    await tester.pumpAndSettle();
    final activation = find.byKey(const Key('schedule-activation'));
    final price = find.byKey(const Key('schedule-price'));
    final submit = find.byKey(const Key('submit-scheduled-tariff'));
    await tester.scrollUntilVisible(activation, 150,
      scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first);
    await tester.enterText(activation, '2026-11-29T03:00:00Z');
    await tester.scrollUntilVisible(submit, 150,
      scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first);
    await tester.tap(submit); await tester.pumpAndSettle();
    expect(api.posts.single['expected_active_tariff_id'], 1);
    expect(api.posts.single['expected_pending_tariff_id'], isNull);
    expect(api.posts.single['idempotency_key'], matches(RegExp(r'^[a-f0-9-]{36}$')));
    await tester.scrollUntilVisible(activation, -150,
      scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first);
    expect(tester.widget<TextField>(activation).readOnly, true);
    await tester.scrollUntilVisible(price, 100,
      scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first);
    await tester.enterText(price, '2.50');
    api.lose = true;
    await tester.scrollUntilVisible(submit, 150,
      scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first);
    await tester.tap(submit); await tester.pumpAndSettle();
    expect(api.posts.last['expected_pending_tariff_id'], 2);
    expect(api.posts.last['effective_at'], '2026-11-29T03:00:00Z');
    expect(api.posts.last['rate_minor_per_kwh'], 250);
    expect(tester.widget<FilledButton>(submit).onPressed, isNull);
    await api.forgetSession(); await tester.pumpAndSettle();
    expect(find.byType(TextField), findsNothing);
    expect(api.posts, hasLength(2));
  });
  testWidgets('native schedule capability requires Admin and explicit server authorization', (tester) async {
    final api = PricingApi()..scheduleCapability = true;
    addTearDown(api.close);
    final entry = find.byKey(const Key('native-scheduled-tariff-review'));
    await tester.pumpWidget(app(api, () {}));
    await tester.pumpAndSettle();
    expect(entry, findsNothing);
    await tester.pumpWidget(app(api, () {}, admin: true));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(entry, 150);
    expect(entry, findsOneWidget);
    final callback = tester.widget<OutlinedButton>(entry).onPressed!;
    api.scheduleCapability = false;
    await tester.pumpWidget(app(api, () {}));
    await tester.pumpAndSettle();
    callback();
    await tester.pumpAndSettle();
    expect(find.byType(ScheduledTariffView), findsNothing);
    expect(entry, findsNothing);
    expect(api.publications, isEmpty);
  });
  testWidgets('parent invalidation redacts a mounted schedule and blocks retained submit', (tester) async {
    final api = ScheduleApi();
    final invalidations = StreamController<int>.broadcast();
    addTearDown(api.close);
    addTearDown(invalidations.close);
    bool authorized = true;
    await tester.pumpWidget(MaterialApp(home: ScheduledTariffView(
      api: api, onExpired: () {}, stationId: 8, currency: 'AED', precision: 2,
      originalSession: () => authorized, originInvalidations: invalidations.stream)));
    await tester.pumpAndSettle();
    final submit = find.byKey(const Key('submit-scheduled-tariff'));
    final activation = find.byKey(const Key('schedule-activation'));
    final scroll = find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first;
    await tester.scrollUntilVisible(activation, 150, scrollable: scroll);
    await tester.enterText(activation, '2026-11-29T03:00:00Z');
    await tester.scrollUntilVisible(submit, 150, scrollable: scroll);
    final callback = tester.widget<FilledButton>(submit).onPressed!;
    authorized = false;
    invalidations.add(1);
    await tester.pumpAndSettle();
    expect(find.byType(TextField), findsNothing);
    authorized = true;
    callback();
    await tester.pumpAndSettle();
    expect(submit, findsNothing);
    expect(api.posts, isEmpty);
  });
  testWidgets('changed schedule origin retires the previously authorized editor', (tester) async {
    final api = ScheduleApi();
    addTearDown(api.close);
    bool first() => true;
    bool replacement() => true;
    Widget screen(bool Function() origin) => MaterialApp(home: ScheduledTariffView(
      api: api, onExpired: () {}, stationId: 8, currency: 'AED', precision: 2, originalSession: origin));
    await tester.pumpWidget(screen(first));
    await tester.pumpAndSettle();
    final submit = find.byKey(const Key('submit-scheduled-tariff'));
    await tester.scrollUntilVisible(submit, 150,
      scrollable: find.descendant(of: find.byType(ListView), matching: find.byType(Scrollable)).first);
    final callback = tester.widget<FilledButton>(submit).onPressed!;
    await tester.pumpWidget(screen(replacement));
    await tester.pumpAndSettle();
    callback();
    await tester.pumpAndSettle();
    expect(submit, findsNothing);
    expect(find.byType(TextField), findsNothing);
    expect(api.posts, isEmpty);
  });
  testWidgets('session revocation clears tariff editor and rejects retained publish callback', (tester) async {
    final api = PricingApi();
    addTearDown(api.close);
    await tester.pumpWidget(app(api, () {}));
    await tester.pumpAndSettle();
    final button = find.widgetWithText(FilledButton, 'نشر إصدار التسعير');
    final callback = tester.widget<FilledButton>(button).onPressed!;
    final reads = api.reads;
    await api.forgetSession();
    await tester.pumpAndSettle();
    callback();
    await tester.pumpAndSettle();
    expect(find.byType(TextFormField), findsNothing);
    expect(find.byKey(const Key('effective-tariff-version')), findsNothing);
    expect(api.publications, isEmpty);
    expect(api.reads, reads);
  });
  testWidgets('backgrounding during tariff publication prevents late readback and replay', (tester) async {
    final api = PricingApi()..pendingPublication = Completer<void>();
    addTearDown(api.close);
    addTearDown(() => tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    await tester.pumpWidget(app(api, () {}));
    await tester.pumpAndSettle();
    final button = find.text('نشر إصدار التسعير');
    await tester.ensureVisible(button);
    await tester.tap(button);
    await tester.pump();
    expect(api.publications, hasLength(1));
    final reads = api.reads;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    api.pendingPublication!.complete();
    await tester.pumpAndSettle();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(api.reads, reads);
    expect(find.byType(TextFormField), findsNothing);
    await tester.tap(find.text('تحديث سجل التسعير'));
    await tester.pumpAndSettle();
    expect(api.reads, reads + 1);
    expect(api.publications, hasLength(1));
    expect(find.byType(TextFormField), findsNWidgets(2));
    expect(tester.takeException(), isNull);
  });
  test(
    'exact prices support Arabic/Persian digits and reject rounding, exponent, overflow and ambiguous separators',
    () {
      expect(decimalMinor('٢٫٥٠', 2), 250);
      expect(decimalMinor('۲٫۵۰', 2), 250);
      expect(decimalMinor('100.00', 2, maximum: 10000), 10000);
      for (final value in [
        '-1',
        '1.001',
        '1e2',
        '2,50',
        '٢٬٥٠٠',
        '10000.01',
        '999999999999999999999',
      ])
        expect(decimalMinor(value, 2), isNull, reason: value);
      expect(decimalMinor('2.0', 0), isNull);
      expect(decimalMinor('0', 0), 0);
      expect(decimalMinor('100.01', 2, maximum: 10000), isNull);
      for (final digits in [0, 1, 2, 3])
        for (final amount in [0, 1, 99, 100, 999999, 1000000])
          expect(decimalMinor(minorDecimal(amount, digits), digits), amount);
    },
  );
  testWidgets('future history cannot prefill effective price; missing authority blocks publishing', (tester) async {
    final api = PricingApi()..futureFirst = true;
    addTearDown(api.close);
    await tester.pumpWidget(app(api, () {}));
    await tester.pumpAndSettle();
    expect(tester.widget<TextFormField>(find.byType(TextFormField).first).controller!.text, '1.25');
    expect(find.byKey(const Key('effective-tariff-version')), findsOneWidget);
    api.missingAuthority = true;
    await tester.tap(find.text('تحديث سجل التسعير'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('effective-tariff-version')), findsNothing);
    expect(find.byType(TextFormField), findsNothing);
    expect(api.publications, isEmpty);
  });
  testWidgets(
    'vendor publishes exact Arabic prices with an idempotency identity and zero commission sentinel',
    (tester) async {
      final api = PricingApi();
      addTearDown(api.close);
      await tester.pumpWidget(app(api, () {}));
      await tester.pumpAndSettle();
      expect(find.byType(TextFormField), findsNWidgets(2));
      await tester.enterText(find.byType(TextFormField).at(0), '٢٫٥٠');
      await tester.enterText(find.byType(TextFormField).at(1), '٥');
      await tester.ensureVisible(find.text('نشر إصدار التسعير'));
      await tester.tap(find.text('نشر إصدار التسعير'));
      await tester.pumpAndSettle();
      expect(api.publications.single['rate_minor_per_kwh'], 250);
      expect(api.publications.single['tax_bps'], 500);
      expect(api.publications.single['commission_bps'], 0);
      expect(api.publications.single['expected_currency'], 'AED');
      expect(api.publications.single['expected_minor_units'], 2);
      expect(api.publications.single['expected_active_tariff_id'], 1);
      expect(
        api.publications.single['idempotency_key'],
        matches(RegExp(r'^[a-f0-9]{32}$')),
      );
      expect(find.text('2.50 AED / kWh'), findsOneWidget);
      expect(find.text('الضريبة: 5.00% · العمولة: 12.50%'), findsOneWidget);
    },
  );
  testWidgets(
    'lost publish acknowledgement never retries and requires history refresh; expiry removes private pricing',
    (tester) async {
      final api = PricingApi()..uncertain = true;
      addTearDown(api.close);
      var expired = false;
      await tester.pumpWidget(app(api, () => expired = true));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextFormField).at(0), '2.75');
      await tester.ensureVisible(find.text('نشر إصدار التسعير'));
      await tester.tap(find.text('نشر إصدار التسعير'));
      await tester.pumpAndSettle();
      expect(api.publications.length, 1);
      expect(
        tester
            .widget<FilledButton>(
              find.widgetWithText(FilledButton, 'نشر إصدار التسعير'),
            )
            .onPressed,
        isNull,
      );
      final refresh = find.text('تحديث سجل التسعير');
      await tester.scrollUntilVisible(refresh, -250,
        scrollable: find.descendant(of: find.byType(ListView),
          matching: find.byType(Scrollable)).first);
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(find.text('2.75 AED / kWh'), findsOneWidget);
      expect(api.publications.length, 1);
      api.expired = true;
      await tester.scrollUntilVisible(refresh, -250,
        scrollable: find.descendant(of: find.byType(ListView),
          matching: find.byType(Scrollable)).first);
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(expired, isTrue);
      expect(find.text('2.75 AED / kWh'), findsNothing);
    },
  );
}
