import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/recurring_payments.dart';
import 'test_support.dart';

class MandatesApi extends FixtureApi {
  bool revoked = false, lost = false, denied = false;
  String consentExpiry = '2030-01-01 00:00:00';
  final mutations = <Map<String, dynamic>>[];
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    calls.add('$method $path');
    if (denied) throw const ApiException(401, 'private provider diagnostic');
    if (method != 'GET') {
      mutations.add({'path': path, 'method': method, ...?body});
      if (lost) throw const ApiException(0, 'private provider diagnostic');
      if (method == 'DELETE') revoked = true;
      return {
        'id': 8,
        'status': 'pending',
        'hosted_url': path.endsWith('payment-enrollments')
            ? 'https://checkout.stripe.com/c/pay/test'
            : null,
      };
    }
    if (path.endsWith('payment-methods'))
      return {
        'methods': {
          'data': [
            {
              'id': 7,
              'brand': 'visa',
              'last_four': '4242',
              'exp_month': 12,
              'exp_year': 2030,
              'status': revoked ? 'revoked' : 'active',
              'version': revoked ? 2 : 1,
              'detach_status': 'pending',
              'consent_expires_at': consentExpiry,
            },
          ],
          'current_page': 1,
          'last_page': 2,
        },
        'default_method_id': 7,
        'version': 1,
        'consent_version': 'recurring-v1',
        'hosted_available': true,
        'collection_available': true,
      };
    return {
      'data': [
        {'id': 8, 'status': 'pending', 'expires_at': '2030-01-01'},
      ],
      'current_page': 1,
      'last_page': 1,
    };
  }
}

Widget host(
  MandatesApi api, {
  bool arabic = false,
  VoidCallback? expired,
  Future<bool> Function(Uri)? opener,
}) => MaterialApp(
  locale: Locale(arabic ? 'ar' : 'en'),
  supportedLocales: const [Locale('en'), Locale('ar')],
  localizationsDelegates: GlobalMaterialLocalizations.delegates,
  home: RecurringPaymentsView(
    api: api,
    onExpired: expired ?? () {},
    openProvider: opener,
  ),
);
class DelayedMandatesApi extends MandatesApi {
  final pending = Completer<dynamic>();
  @override
  Future<dynamic> request(String path, {
    String method = 'GET', Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (method != 'GET') {
      mutations.add({'path': path, 'method': method, ...?body});
      return pending.future;
    }
    return super.request(path, method: method, body: body, query: query);
  }
}

class MandateHistoryApi extends MandatesApi {
  bool foreign = false;
  final history = <String, dynamic>{
    'subscription': {'id': 4, 'user_id': 1},
    'ledger_balanced': true, 'real_payment_processed': false,
    'invoices': [
      {'id': 11, 'subscription_id': 4, 'number': 'Private billing history',
        'total_minor': 125, 'minor_units': 2, 'currency': 'AED', 'paid': true},
    ],
    'receipts': [{'id': 8, 'invoice_id': 11, 'amount_minor': 125}],
    'credits': [],
  };
  @override
  Future<dynamic> request(String path, {
    String method = 'GET', Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path == 'me') return {'id': 1, 'role': 'customer'};
    if (path == 'commercial/subscriptions/4') return {
      ...history,
      if (foreign) 'subscription': {'id': 4, 'user_id': 2},
    };
    return super.request(path, method: method, body: body, query: query);
  }
}

void main() {
  testWidgets('saved authorization expiry uses explicit source UTC and localized fallback', (tester) async {
    final api = MandatesApi()..consentExpiry = '2030-01-01T04:00:00+04:00';
    await tester.pumpWidget(host(api));
    await tester.pumpAndSettle();
    expect(find.textContaining('Consent expires:'), findsOneWidget);
    expect(find.textContaining('UTC'), findsOneWidget);
    expect(find.textContaining('2030-01-01T04:00:00+04:00'), findsNothing);
    api.consentExpiry = '2030-02-30T00:00:00Z';
    await tester.pumpWidget(host(api, arabic: true));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text(recurringAr['refresh']!));
    await tester.tap(find.text(recurringAr['refresh']!));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.textContaining('وقت الحدث غير متاح'), -150,
      scrollable: find.byType(Scrollable).first);
    expect(find.textContaining('وقت الحدث غير متاح'), findsOneWidget);
    expect(api.mutations, isEmpty);
  });

  testWidgets('payment history rejects foreign owner and clears on revocation',
      (tester) async {
    final api = MandateHistoryApi()..foreign = true;
    await tester.pumpWidget(MaterialApp(home: SubscriptionPaymentHistory(
      api: api, subscription: 4, onExpired: () {},
    )));
    await tester.pumpAndSettle();
    expect(find.text('Private billing history'), findsNothing);
    api.foreign = false;
    await tester.tap(find.text('Refresh status'));
    await tester.pumpAndSettle();
    expect(find.text('Private billing history'), findsOneWidget);
    await api.forgetSession();
    await tester.pumpAndSettle();
    expect(find.text('Private billing history'), findsNothing);
    expect(find.text('Refresh status'), findsNothing);
    expect(api.mutations, isEmpty);
  });

  testWidgets('mounted replacement cannot invoke retained recurring mutation',
      (tester) async {
    final old = MandatesApi(), next = MandatesApi();
    await tester.pumpWidget(host(old));
    await tester.pumpAndSettle();
    final stale = tester.widget<TextButton>(
      find.widgetWithText(TextButton, 'Revoke authorization')).onPressed!;
    await tester.pumpWidget(host(next));
    await tester.pumpAndSettle();
    stale();
    await tester.pumpAndSettle();
    expect(find.text('visa •••• 4242'), findsNothing);
    expect(old.mutations, isEmpty);
    expect(next.mutations, isEmpty);
    expect(next.calls, isEmpty);
  });

  testWidgets('revocation during mutation suppresses stale hosted link and 401',
      (tester) async {
    final api = DelayedMandatesApi();
    var expired = 0;
    await tester.pumpWidget(host(api, expired: () => expired++));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Revoke authorization'));
    await tester.tap(find.text('Revoke authorization'));
    await tester.pump();
    expect(api.mutations.length, 1);
    await api.forgetSession();
    api.pending.completeError(const ApiException(401, 'old session'));
    await tester.pumpAndSettle();
    expect(expired, 0);
    expect(find.text('visa •••• 4242'), findsNothing);
    expect(find.text('Continue securely with provider'), findsNothing);
    expect(api.mutations.length, 1);
  });

  testWidgets('backgrounded enrollment response cannot launch provider or replay',
      (tester) async {
    final api = DelayedMandatesApi();
    addTearDown(() => tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    await tester.pumpWidget(host(api));
    await tester.pumpAndSettle();
    await tester.tap(find.byType(Checkbox));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Add with hosted provider'));
    await tester.pump();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    api.pending.complete({
      'id': 8, 'hosted_url': 'https://checkout.stripe.com/c/pay/test',
    });
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(find.text('Continue securely with provider'), findsNothing);
    expect(find.text(recurringEn['unknown']!), findsOneWidget);
    expect(api.mutations.length, 1);
    await tester.tap(find.text('Refresh status'));
    await tester.pumpAndSettle();
    expect(api.mutations.length, 1);
  });

  test('provider URLs reject alternate hosts, credentials and non HTTPS', () {
    expect(
      trustedPaymentUrl(Uri.parse('https://checkout.stripe.com/c/pay/test')),
      isTrue,
    );
    for (final s in [
      'http://checkout.stripe.com',
      'https://checkout.stripe.com.evil.test',
      'https://user@hooks.stripe.com',
      'https://hooks.stripe.com:8443',
    ])
      expect(trustedPaymentUrl(Uri.parse(s)), isFalse);
    expect(recurringEn.keys.toSet(), recurringAr.keys.toSet());
  });
  testWidgets(
    'masked methods revoke with expected version and refresh without replay',
    (tester) async {
      final api = MandatesApi();
      await tester.pumpWidget(host(api));
      await tester.pumpAndSettle();
      expect(find.text('visa •••• 4242'), findsOneWidget);
      await tester.ensureVisible(find.text('Revoke authorization'));
      await tester.tap(find.text('Revoke authorization'));
      await tester.pumpAndSettle();
      expect(api.mutations.single['expected_version'], 1);
      expect(api.mutations.single['method'], 'DELETE');
      await tester.ensureVisible(find.text('Refresh status'));
      await tester.tap(find.text('Refresh status'));
      await tester.pumpAndSettle();
      expect(api.mutations.length, 1);
      expect(find.text('Remove from provider'), findsOneWidget);
    },
  );
  testWidgets(
    'explicit consent launches only trusted hosted flow and opens enrollment status',
    (tester) async {
      final api = MandatesApi();
      Uri? opened;
      await tester.pumpWidget(
        host(
          api,
          opener: (u) async {
            opened = u;
            return true;
          },
        ),
      );
      await tester.pumpAndSettle();
      final add = find.widgetWithText(FilledButton, 'Add with hosted provider');
      expect(tester.widget<FilledButton>(add).onPressed, isNull);
      await tester.tap(find.byType(Checkbox));
      await tester.pumpAndSettle();
      await tester.tap(add);
      await tester.pumpAndSettle();
      expect(api.mutations.single['consent'], true);
      expect(api.mutations.single.containsKey('payment_method'), isFalse);
      await tester.tap(find.text('Continue securely with provider'));
      await tester.pumpAndSettle();
      expect(opened?.host, 'checkout.stripe.com');
      expect(find.text('#8 · pending'), findsOneWidget);
    },
  );
  testWidgets(
    'lost mutation is not replayed by refresh and expired session clears private rows',
    (tester) async {
      final api = MandatesApi();
      int expired = 0;
      await tester.pumpWidget(host(api, expired: () => expired++));
      await tester.pumpAndSettle();
      api.lost = true;
      await tester.ensureVisible(find.text('Revoke authorization'));
      await tester.tap(find.text('Revoke authorization'));
      await tester.pumpAndSettle();
      expect(find.textContaining('private provider'), findsNothing);
      expect(find.text(recurringEn['unknown']!), findsOneWidget);
      api.denied = true;
      await tester.ensureVisible(find.text('Refresh status'));
      await tester.tap(find.text('Refresh status'));
      await tester.pumpAndSettle();
      expect(expired, 1);
      expect(find.text('visa •••• 4242'), findsNothing);
      expect(api.mutations.length, 1);
    },
  );
  testWidgets('Arabic uses RTL with equivalent saved authorization controls', (
    tester,
  ) async {
    await tester.pumpWidget(host(MandatesApi(), arabic: true));
    await tester.pumpAndSettle();
    expect(find.text(recurringAr['title']!), findsOneWidget);
    expect(
      Directionality.of(tester.element(find.text('visa •••• 4242'))),
      TextDirection.rtl,
    );
    expect(find.text('إلغاء التفويض'), findsOneWidget);
  });
}
