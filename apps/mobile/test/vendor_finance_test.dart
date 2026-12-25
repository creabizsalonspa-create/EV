import 'dart:convert';
import 'dart:async';
import 'dart:typed_data';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/vendor_finance.dart';
import 'package:creabiz_ev/financial_operation_store.dart';
import 'test_support.dart';

class VendorOperationStore implements FinancialOperationStore {
  final values = <String, String>{};
  @override
  Future<Map<String, dynamic>?> read(String k) async => values[k] == null
      ? null
      : Map<String, dynamic>.from(jsonDecode(values[k]!) as Map);
  @override
  Future<void> write(String k, Map<String, dynamic> v) async {
    values[k] = jsonEncode(v);
  }

  @override
  Future<void> remove(String k) async {
    values.remove(k);
  }
}

class PausedVendorStore extends VendorOperationStore {
  final entered = Completer<void>(), release = Completer<void>();
  @override
  Future<void> write(String scope, Map<String, dynamic> value) async {
    if (!entered.isCompleted) entered.complete();
    await release.future;
    await super.write(scope, value);
  }
}

class VendorFinancialApi extends FixtureApi {
  bool lost = false, deny = false, untrusted = false;
  int posts = 0;
  final bodies = <Map<String, dynamic>>[];
  Map<String, dynamic> get account => {
    'id': 7,
    'vendor_id': 3,
    'provider': 'mock',
    'currency': 'KWD',
    'minor_units': 3,
    'status': 'pending_consent',
    'required_consent_version': 'published-version-2',
    'consent_version': null,
    'evidence': 'MOCK_PAYOUT_ACCOUNT',
    'real_money_moved': false,
    'bank_reference': 'private-bank-secret',
  };
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (deny) throw const ApiException(401, 'private-bank-secret');
    if (path == 'me') return {'id': 3, 'role': 'vendor'};
    if (method == 'POST') {
      posts++;
      bodies.add({...body!});
      if (lost) throw const ApiException(0, 'private-bank-secret');
      if (path.endsWith('/onboarding'))
        return {
          'url': untrusted
              ? 'https://connect.stripe.com.evil.test/onboard'
              : 'https://connect.stripe.com/test-only',
          'expires_at': DateTime.now().millisecondsSinceEpoch ~/ 1000 + 300,
          'evidence': 'STRIPE_TEST_HOSTED_ONBOARDING',
          'real_money_moved': false,
        };
      return {
        'account': {
          ...account,
          'status': path.endsWith('/revoke')
              ? 'revoked'
              : 'pending_verification',
          'consent_version': body['consent_version'],
        },
      };
    }
    if (path == 'finance/report')
      return {
        'real_money_movement': false,
        'groups': [
          {
            'currency': 'KWD',
            'minor_units': 3,
            'evidence': 'SIMULATED',
            'invoiced_minor': 1250,
            'paid_minor': 1250,
            'refunded_minor': 0,
            'outstanding_minor': 0,
            'net_vendor_allocated_minor': -5,
            'net_commission_allocated_minor': 10,
          },
        ],
      };
    return {
      'data': [account],
      'current_page': 1,
      'last_page': 2,
      'total': 26,
    };
  }
}

class VendorSettlementHistoryApi extends VendorFinancialApi {
  final settlementQueries = <Map<String, String>>[];
  Map<String, String>? exportQuery;
  bool wrongExport = false;

  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path != 'commercial/settlements') {
      return super.request(path, method: method, body: body, query: query);
    }
    settlementQueries.add(Map.of(query));
    return {
      'data': [
        {
          'id': 9, 'vendor_id': 3, 'number': 'SIM-SET-PRIVATE',
          'currency': 'KWD', 'minor_units': 3, 'amount_minor': 1250,
          'state': 'approved', 'created_at': '2026-11-28 00:00:00',
          'executed_at': null, 'evidence': 'SIMULATED',
        },
      ],
      'current_page': 1,
      'last_page': 1,
      'total': 1,
    };
  }

  @override
  Future<PrivateDocument> downloadVendorSettlementPage(
    Map<String, String> query,
  ) async {
    exportQuery = Map.of(query);
    final csv = 'id,number,currency,minor_units,amount_minor,state,created_at,executed_at,evidence\n'
        '9,SIM-SET-PRIVATE,KWD,3,${wrongExport ? 999 : 1250},approved,2026-11-28 00:00:00,,SIMULATED\n';
    return PrivateDocument(Uint8List.fromList(utf8.encode(csv)), 'text/csv');
  }
}

class ScopedVendorApi extends VendorFinancialApi {
  int stamp = 0, vendor = 3;
  final reads = <String>[];
  Completer<dynamic>? meWait, reportWait;
  @override
  bool Function() sessionFence() {
    final n = stamp;
    return () => n == stamp;
  }

  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    reads.add(path);
    if (path == 'me' && meWait != null) return meWait!.future;
    if (path == 'me') return {'id': vendor, 'role': 'vendor'};
    if (path == 'finance/report' && reportWait != null)
      return reportWait!.future;
    return super.request(path, method: method, body: body, query: query);
  }
}

Widget vendorApp(Widget child, {bool ar = false}) => MaterialApp(
  locale: Locale(ar ? 'ar' : 'en'),
  supportedLocales: const [Locale('en'), Locale('ar')],
  localizationsDelegates: GlobalMaterialLocalizations.delegates,
  home: child,
);
Future<void> recipientConfirm(WidgetTester t, String label) async {
  await t.tap(find.byType(CheckboxListTile));
  await t.pumpAndSettle();
  await t.ensureVisible(find.widgetWithText(FilledButton, label));
  await t.tap(find.widgetWithText(FilledButton, label));
  await t.pumpAndSettle();
}

class PayableApi extends FixtureApi {
  bool lost = false, wrongPrecision = false;
  int stamp = 0;
  final sessionChanges = StreamController<int>.broadcast(sync:true);
  @override Stream<int> get sessionEvents => sessionChanges.stream;
  @override bool Function() sessionFence() { final captured = stamp; return () => captured == stamp; }
  void rotate() { stamp++; sessionChanges.add(stamp); }
  int writes = 0;
  final bodies = <Map<String, dynamic>>[];
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path == 'me') return {'id': 3, 'role': 'vendor'};
    if (method == 'POST') {
      writes++;
      bodies.add({...body!});
      if (lost) throw const ApiException(0, 'private-payable-details');
      return {
        'id': 7,
        'vendor_id': 3,
        'currency': 'AED',
        'minor_units': wrongPrecision ? 3 : 2,
        'amount_minor': 900,
        'evidence': 'SIMULATED',
        'state': 'pending',
      };
    }
    return {
      'vendor_id': 3,
      'currency': 'AED',
      'minor_units': 2,
      'available_minor': writes == 0 ? 900 : 0,
      'evidence': 'SIMULATED',
      'real_payout_enabled': false,
      'eligible_to_request': writes == 0,
    };
  }
}

class AuditDetailApi extends FixtureApi {
  AuditDetailApi():super(role:'vendor');
  String clock='2026-11-27 12:30:00';
  @override
  Future<dynamic> request(String path,{String method='GET',
    Map<String,dynamic>? body,Map<String,String> query=const {}}) async {
    calls.add('$method $path');
    return {
      'settlement':{'id':7,'vendor_id':1,'state':'provider_paid',
        'amount_minor':1250,'currency':'KWD','minor_units':3},
      'real_payout_enabled':false,
      'events':[
        {'action':'drafted','created_at':clock},
        {'action':'payout.paid','created_at':clock},
        {'action':'private-unrecognized-token','created_at':'2026-02-30T12:30:00Z'},
      ],
    };
  }
}

void main() {
  for(final ar in [false,true]){
    testWidgets('vendor settlement audit uses explicit bilingual actions and UTC source clock ($ar)', (tester) async {
      final api=AuditDetailApi();
      addTearDown(api.close);
      await tester.pumpWidget(vendorApp(VendorFinanceDetailView(
        api:api,onExpired:(){},id:7,payout:false),ar:ar));
      await tester.pumpAndSettle();
      expect(find.text(ar?'أُعدت مسودة التسوية':'Settlement drafted'),findsOneWidget);
      expect(find.text(ar?'أبلغ مزود الاختبار عن الدفع':'Test provider reported paid'),findsOneWidget);
      expect(find.text(ar?'حدث تدقيق غير معروف':'Unknown audit event'),findsOneWidget);
      expect(find.text(ar?'وقت الحدث غير متاح':'Event time unavailable'),findsOneWidget);
      expect(find.textContaining('UTC'),findsNWidgets(2));
      expect(find.textContaining('2026-02-30'),findsNothing);
      expect(find.textContaining('private-unrecognized-token'),findsNothing);
      expect(api.calls, ['GET commercial/settlements/7']);
      expect(tester.takeException(),isNull);
    });
  }
  test('all known vendor audit actions have independent English and Arabic labels',(){
    expect(vendorFinanceEn.keys.toSet(),vendorFinanceAr.keys.toSet());
    for(final action in vendorAuditActions){
      expect(vendorFinanceEn[action],isNotNull,reason:action);
      expect(vendorFinanceAr[action],matches(RegExp(r'[\u0600-\u06ff]')),reason:action);
      expect(vendorFinanceEn[action],isNot(vendorFinanceAr[action]),reason:action);
    }
  });
  testWidgets('recipient consent cannot dispatch after logout during durable prepare', (t) async {
    final api = VendorFinancialApi(), store = PausedVendorStore();
    addTearDown(api.close);
    await t.pumpWidget(vendorApp(PayoutRecipientActionView(
      api:api,onExpired:(){},account:api.account,action:'consent',store:store)));
    await t.pumpAndSettle();
    await t.tap(find.byType(CheckboxListTile));
    await t.pumpAndSettle();
    await t.ensureVisible(find.byType(FilledButton));
    await t.tap(find.byType(FilledButton));
    await t.pump();
    expect(store.entered.isCompleted,isTrue);
    await api.forgetSession();
    store.release.complete();
    await t.pumpAndSettle();
    expect(api.posts,0);
    expect(store.values.length,1);
    expect(find.byType(CheckboxListTile),findsNothing);
    expect(find.byType(FilledButton),findsNothing);
  });

  testWidgets('retained hosted recipient link cannot launch after logout', (t) async {
    final api = VendorFinancialApi(), store = VendorOperationStore();
    addTearDown(api.close);
    int launches = 0;
    await t.pumpWidget(vendorApp(PayoutRecipientActionView(
      api:api,onExpired:(){},account:{...api.account,'provider':'stripe_test'},
      action:'onboarding',store:store,launch:(_) async { launches++; return true; })));
    await t.pumpAndSettle();
    await recipientConfirm(t,'Hosted recipient enrollment');
    final button = find.widgetWithText(OutlinedButton,'Open Stripe TEST enrollment');
    final old = t.widget<OutlinedButton>(button).onPressed!;
    await api.forgetSession();
    await t.pumpAndSettle();
    old();
    await t.pumpAndSettle();
    expect(launches,0);
    expect(button,findsNothing);
  });

  testWidgets('background invalidates reviewed recipient consent without resending', (t) async {
    final api = VendorFinancialApi();
    addTearDown(api.close);
    await t.pumpWidget(vendorApp(PayoutRecipientActionView(
      api:api,onExpired:(){},account:api.account,action:'consent',store:VendorOperationStore())));
    await t.pumpAndSettle();
    await t.tap(find.byType(CheckboxListTile));
    await t.pumpAndSettle();
    final old = t.widget<FilledButton>(find.byType(FilledButton)).onPressed!;
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await t.pump();
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await t.pumpAndSettle();
    old();
    await t.pumpAndSettle();
    expect(api.posts,0);
    expect(find.byType(CheckboxListTile),findsNothing);
  });

  testWidgets('vendor payable cannot dispatch after revocation during durable preparation', (t) async {
    final api = PayableApi(), store = PausedVendorStore();
    addTearDown(api.close);
    addTearDown(api.sessionChanges.close);
    await t.pumpWidget(vendorApp(VendorPayableView(api:api,onExpired:(){},currency:'AED',store:store)));
    await t.pumpAndSettle();
    await t.tap(find.byType(CheckboxListTile));
    await t.pumpAndSettle();
    await t.ensureVisible(find.byType(FilledButton));
    await t.tap(find.byType(FilledButton));
    await t.pump();
    expect(store.entered.isCompleted,isTrue);
    api.rotate();
    store.release.complete();
    await t.pumpAndSettle();
    expect(api.writes,0);
    expect(store.values.length,1);
    expect(find.byType(CheckboxListTile),findsNothing);
    expect(find.byType(FilledButton),findsNothing);
  });

  testWidgets('background removes payable and requires explicit read and new consent', (t) async {
    final api = PayableApi(), store = VendorOperationStore();
    addTearDown(api.close);
    addTearDown(api.sessionChanges.close);
    await t.pumpWidget(vendorApp(VendorPayableView(api:api,onExpired:(){},currency:'AED',store:store)));
    await t.pumpAndSettle();
    await t.tap(find.byType(CheckboxListTile));
    await t.pumpAndSettle();
    final stale = t.widget<FilledButton>(find.byType(FilledButton)).onPressed!;
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await t.pump();
    t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await t.pumpAndSettle();
    stale();
    await t.pumpAndSettle();
    expect(api.writes,0);
    expect(find.byType(CheckboxListTile),findsNothing);
    await t.tap(find.text('Refresh'));
    await t.pumpAndSettle();
    expect(t.widget<CheckboxListTile>(find.byType(CheckboxListTile)).value,isFalse);
    expect(t.widget<FilledButton>(find.byType(FilledButton)).onPressed,isNull);
  });

  testWidgets('wrong settlement precision retains durable identity until exact receipt', (t) async {
    final api = PayableApi()..wrongPrecision = true, store = VendorOperationStore();
    addTearDown(api.close);
    addTearDown(api.sessionChanges.close);
    await t.pumpWidget(vendorApp(VendorPayableView(api:api,onExpired:(){},currency:'AED',store:store)));
    await t.pumpAndSettle();
    Future<void> submit() async {
      await t.tap(find.byType(CheckboxListTile));
      await t.pumpAndSettle();
      await t.ensureVisible(find.byType(FilledButton));
      await t.tap(find.byType(FilledButton));
      await t.pumpAndSettle();
    }
    await submit();
    expect(api.writes,1);
    expect(store.values.length,1);
    expect(find.byType(FilledButton),findsNothing);
    api.wrongPrecision=false;
    await t.tap(find.text('Refresh'));
    await t.pumpAndSettle();
    await submit();
    expect(api.writes,2);
    expect(api.bodies[1],api.bodies[0]);
    expect(store.values,isEmpty);
  });

  testWidgets('native settlement filters use exact query and export must match the visible page',
      (tester) async {
    final api = VendorSettlementHistoryApi();
    await tester.pumpWidget(vendorApp(
      VendorFinanceView(api: api, onExpired: () {}),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Earnings overview'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Settlements').last);
    await tester.pumpAndSettle();
    expect(api.settlementQueries.single, {'page': '1'});

    Finder input(String label) => find.byWidgetPredicate(
      (widget) => widget is TextField && widget.decoration?.labelText == label,
    );
    await tester.enterText(input('Settlement currency'), 'kwd');
    await tester.tap(find.text('Any status'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Approved').last);
    await tester.pumpAndSettle();
    await tester.enterText(input('From UTC (YYYY-MM-DD)'), '2026-11-28');
    await tester.enterText(input('Through UTC (YYYY-MM-DD)'), '2026-11-28');
    FocusManager.instance.primaryFocus?.unfocus();
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Filter settlements'));
    await tester.tap(find.text('Filter settlements'));
    await tester.pumpAndSettle();
    final selected = {
      'page': '1', 'currency': 'KWD', 'state': 'approved',
      'from': '2026-11-28', 'to': '2026-11-28',
    };
    expect(api.settlementQueries.last, selected);

    final export = find.text('Preview settlement page CSV');
    await tester.ensureVisible(export);
    await tester.tap(export);
    await tester.pumpAndSettle();
    expect(api.exportQuery, selected);
    final preview = find.byKey(const Key('settlement-csv-preview'));
    expect(tester.widget<SelectableText>(preview).data, contains('SIM-SET-PRIVATE'));

    api.wrongExport = true;
    await tester.tap(export);
    await tester.pumpAndSettle();
    expect(preview, findsNothing);

    api.wrongExport = false;
    await tester.tap(export);
    await tester.pumpAndSettle();
    expect(preview, findsOneWidget);
    await api.forgetSession();
    await tester.pumpAndSettle();
    expect(preview, findsNothing);
  });

  testWidgets('already rendered vendor payout/finance source vanishes on logout event',
      (tester) async {
    final api = ScopedVendorApi();
    addTearDown(api.close);
    await tester.pumpWidget(vendorApp(
      VendorFinanceView(api: api, onExpired: () {}),
    ));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('vendor-itemized-KWD')), findsOneWidget);
    final reads = api.reads.length;
    await api.forgetSession();
    await tester.pump();
    expect(find.byKey(const ValueKey('vendor-itemized-KWD')), findsNothing);
    expect(find.byType(CircularProgressIndicator), findsNothing);
    expect(api.reads.length, reads);
  });

  testWidgets(
    'old vendor navigation callback cannot open a route after session replacement',
    (t) async {
      final api = ScopedVendorApi();
      addTearDown(api.close);
      Widget view() => vendorApp(VendorFinanceView(api: api, onExpired: () {}));
      await t.pumpWidget(view());
      await t.pumpAndSettle();
      final callback = t
          .widget<OutlinedButton>(
            find.byKey(const ValueKey('vendor-itemized-KWD')),
          )
          .onPressed!;
      final reads = api.reads.length;
      api.stamp++;
      await t.pumpWidget(view());
      await t.pumpAndSettle();
      callback();
      await t.pumpAndSettle();
      expect(find.byType(VendorEarningsView), findsNothing);
      expect(api.reads.length, reads);
    },
  );
  testWidgets(
    'old vendor navigation callback cannot use a replacement API identity',
    (t) async {
      final first = ScopedVendorApi(), second = ScopedVendorApi()..vendor = 9;
      addTearDown(first.close);
      addTearDown(second.close);
      await t.pumpWidget(
        vendorApp(VendorFinanceView(api: first, onExpired: () {})),
      );
      await t.pumpAndSettle();
      final callback = t
          .widget<OutlinedButton>(
            find.byKey(const ValueKey('vendor-itemized-KWD')),
          )
          .onPressed!;
      await t.pumpWidget(
        vendorApp(VendorFinanceView(api: second, onExpired: () {})),
      );
      await t.pumpAndSettle();
      final reads = second.reads.length;
      callback();
      await t.pumpAndSettle();
      expect(find.byType(VendorEarningsView), findsNothing);
      expect(second.reads.length, reads);
    },
  );

  testWidgets(
    'vendor overview clears private amounts on inactivity and requires explicit refresh',
    (t) async {
      final api = ScopedVendorApi();
      addTearDown(api.close);
      await t.pumpWidget(
        vendorApp(VendorFinanceView(api: api, onExpired: () {})),
      );
      await t.pumpAndSettle();
      expect(find.text('Invoiced: 1.250 KWD'), findsOneWidget);
      final before = api.reads.length;
      t.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      await t.pump();
      expect(find.text('Invoiced: 1.250 KWD'), findsNothing);
      t.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await t.pumpAndSettle();
      expect(api.reads.length, before);
      await t.tap(find.text('Refresh'));
      await t.pumpAndSettle();
      expect(api.reads.length, before + 2);
      expect(find.text('Invoiced: 1.250 KWD'), findsOneWidget);
    },
  );
  testWidgets(
    'vendor overview never follows a stale identity read using the next account',
    (t) async {
      final api = ScopedVendorApi()..meWait = Completer<dynamic>();
      addTearDown(api.close);
      Widget view() => vendorApp(VendorFinanceView(api: api, onExpired: () {}));
      await t.pumpWidget(view());
      await t.pump();
      api.stamp++;
      api.meWait!.complete({'id': 3, 'role': 'vendor'});
      await t.pumpWidget(view());
      await t.pumpAndSettle();
      expect(api.reads, ['me']);
      expect(find.text('Invoiced: 1.250 KWD'), findsNothing);
    },
  );
  testWidgets('late vendor report401 cannot expire the next account', (
    t,
  ) async {
    var expired = 0;
    final api = ScopedVendorApi()..reportWait = Completer<dynamic>();
    addTearDown(api.close);
    Widget view() =>
        vendorApp(VendorFinanceView(api: api, onExpired: () => expired++));
    await t.pumpWidget(view());
    await t.pump();
    api.stamp++;
    api.reportWait!.completeError(
      const ApiException(401, 'private old source'),
    );
    await t.pumpWidget(view());
    await t.pumpAndSettle();
    expect(expired, 0);
    expect(find.textContaining('private old source'), findsNothing);
  });

  testWidgets(
    'uncertain settlement request survives refresh and restart with the original identity even after eligibility changes',
    (tester) async {
      final api = PayableApi()..lost = true, store = VendorOperationStore();
      Widget screen() => MaterialApp(
        home: VendorPayableView(
          api: api,
          onExpired: () {},
          currency: 'AED',
          store: store,
        ),
      );
      await tester.pumpWidget(screen());
      await tester.pumpAndSettle();
      expect(api.writes, 0);
      Future<void> send() async {
        await tester.ensureVisible(find.byType(CheckboxListTile));
        await tester.tap(find.byType(CheckboxListTile));
        await tester.pumpAndSettle();
        await tester.ensureVisible(find.byType(FilledButton));
        await tester.tap(find.byType(FilledButton));
        await tester.pumpAndSettle();
      }

      await send();
      final first = api.bodies.single;
      expect(store.values.length, 1);
      await tester.pumpWidget(const SizedBox());
      await tester.pumpWidget(screen());
      await tester.pumpAndSettle();
      expect(api.writes, 1);
      expect(find.byType(CheckboxListTile), findsOneWidget);
      api.lost = false;
      await send();
      expect(api.bodies.last, first);
      expect(store.values, isEmpty);
      expect(find.textContaining('private-payable-details'), findsNothing);
    },
  );

  testWidgets(
    'vendor earnings keep three-decimal and signed allocations distinct from bank proof',
    (t) async {
      await t.pumpWidget(
        vendorApp(
          VendorFinanceView(api: VendorFinancialApi(), onExpired: () {}),
        ),
      );
      await t.pumpAndSettle();
      expect(find.text('Invoiced: 1.250 KWD'), findsOneWidget);
      expect(
        find.text('Net vendor invoice allocation: -0.005 KWD'),
        findsOneWidget,
      );
      expect(find.textContaining('private-bank-secret'), findsNothing);
    },
  );
  testWidgets(
    'versioned consent resumes one saved identity and never configures or verifies a bank',
    (t) async {
      final api = VendorFinancialApi()..lost = true;
      final store = VendorOperationStore();
      Widget view() => vendorApp(
        PayoutRecipientActionView(
          api: api,
          onExpired: () {},
          account: api.account,
          action: 'consent',
          store: store,
        ),
      );
      await t.pumpWidget(view());
      await t.pumpAndSettle();
      expect(api.posts, 0);
      await recipientConfirm(t, 'Review recipient consent');
      expect(api.bodies.single['consent_version'], 'published-version-2');
      await t.pumpWidget(const MaterialApp(home: Text('closed')));
      await t.pumpWidget(view());
      await t.pumpAndSettle();
      expect(api.posts, 1);
      api.lost = false;
      await recipientConfirm(t, 'Review recipient consent');
      expect(api.bodies[1], api.bodies[0]);
      expect(store.values, isEmpty);
    },
  );
  testWidgets(
    'hosted onboarding does not open automatically and refuses deceptive provider hosts',
    (t) async {
      final api = VendorFinancialApi()..untrusted = true;
      final store = VendorOperationStore();
      var opened = 0;
      await t.pumpWidget(
        vendorApp(
          PayoutRecipientActionView(
            api: api,
            onExpired: () {},
            account: {...api.account, 'provider': 'stripe_test'},
            action: 'onboarding',
            store: store,
            launch: (uri) async {
              opened++;
              return true;
            },
          ),
        ),
      );
      await t.pumpAndSettle();
      await recipientConfirm(t, 'Hosted recipient enrollment');
      expect(opened, 0);
      expect(find.text('Open Stripe TEST enrollment'), findsNothing);
      expect(store.values.length, 1);
    },
  );
  testWidgets(
    'trusted TEST onboarding requires a second explicit external-navigation action',
    (t) async {
      final api = VendorFinancialApi();
      var opened = 0;
      await t.pumpWidget(
        vendorApp(
          PayoutRecipientActionView(
            api: api,
            onExpired: () {},
            account: {...api.account, 'provider': 'stripe_test'},
            action: 'onboarding',
            store: VendorOperationStore(),
            launch: (uri) async {
              expect(uri.host, 'connect.stripe.com');
              opened++;
              return true;
            },
          ),
        ),
      );
      await t.pumpAndSettle();
      await recipientConfirm(t, 'Hosted recipient enrollment');
      expect(opened, 0);
      await t.tap(find.text('Open Stripe TEST enrollment'));
      await t.pumpAndSettle();
      expect(opened, 1);
    },
  );
  testWidgets(
    'Arabic earnings preserve exact precision at390px without raw bank fields',
    (t) async {
      t.view.physicalSize = const Size(390, 844);
      t.view.devicePixelRatio = 1;
      addTearDown(t.view.resetPhysicalSize);
      addTearDown(t.view.resetDevicePixelRatio);
      await t.pumpWidget(
        vendorApp(
          VendorFinanceView(api: VendorFinancialApi(), onExpired: () {}),
          ar: true,
        ),
      );
      await t.pumpAndSettle();
      expect(find.textContaining('١٫٢٥٠ KWD'), findsWidgets);
      expect(t.takeException(), isNull);
    },
  );
  testWidgets(
    'expired vendor status removes private earnings and expires only current session',
    (t) async {
      final api = VendorFinancialApi();
      var expired = 0;
      await t.pumpWidget(
        vendorApp(VendorFinanceView(api: api, onExpired: () => expired++)),
      );
      await t.pumpAndSettle();
      api.deny = true;
      await t.tap(find.text('Refresh'));
      await t.pumpAndSettle();
      expect(expired, 1);
      expect(find.text('Invoiced: 1.250 KWD'), findsNothing);
    },
  );
}
