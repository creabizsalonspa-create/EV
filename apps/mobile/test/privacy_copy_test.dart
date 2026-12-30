import 'package:flutter_localizations/flutter_localizations.dart';
import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/privacy_copy.dart';
import 'test_support.dart';

class CopyApi extends FixtureApi {
  Completer<dynamic>? pending;
  Map<String, dynamic> discardReceipt = {'request_id': 7, 'discarded': true};
  bool live = true;
  final bodies = <Map<String, dynamic>>[];
  @override
  bool Function() sessionFence() =>
      () => live;
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    calls.add(path);
    bodies.add(Map.of(body ?? {}));
    if (path.endsWith('/revoke')) return discardReceipt;
    return pending?.future ??
        {
          'schema_version': 1,
          'request_id': 7,
          'owner_id': 1,
          'scope': 'self_service_account_copy',
          'sections': {
            'profile': {'name': 'PRIVATE CUSTOMER COPY'},
          },
        };
  }
}

void main() {

  for (final language in ['en', 'ar']) {
    testWidgets('first inactive private copy mount cannot expose reauthentication ($language)',
        (tester) async {
      final api = CopyApi();
      addTearDown(api.close);
      addTearDown(() => tester.binding.handleAppLifecycleStateChanged(
          AppLifecycleState.resumed));
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: PrivacyCopyPage(api: api, requestId: 7, ownerId: 1, onExpired: () {}),
      ));
      await tester.pumpAndSettle();
      expect(find.byType(TextField), findsNothing);
      expect(find.text(language == 'ar' ? 'عرض النسخة الخاصة' : 'View private copy'),
          findsNothing);
      expect(api.calls, isEmpty);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpAndSettle();
      expect(find.byType(TextField), findsNothing,
          reason: 'Resuming must not reactivate sensitive credentials or export');
      expect(api.calls, isEmpty);
      expect(tester.takeException(), isNull);
    });
  }
  testWidgets(
    'reauthentication fields clear and explicit discard removes the private copy',
    (tester) async {
      final api = CopyApi();
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyCopyPage(api: api, requestId: 7, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.enterText(
        find.widgetWithText(TextField, 'Current password'),
        'password',
      );
      await tester.tap(find.text('View private copy'));
      await tester.pumpAndSettle();
      expect(api.bodies.single['password'], 'password');
      expect(find.widgetWithText(TextField, 'password'), findsNothing);
      expect(find.textContaining('PRIVATE CUSTOMER COPY'), findsOneWidget);
      await tester.tap(find.text('Discard private copy'));
      await tester.pumpAndSettle();
      expect(api.calls.last, 'account/privacy-requests/7/access-copy/revoke');
      expect(find.textContaining('PRIVATE CUSTOMER COPY'), findsNothing);
      await tester.pumpWidget(const SizedBox());
    },
  );
  testWidgets(
    'backgrounding rejects a late private export and requires reopening',
    (tester) async {
      final api = CopyApi()..pending = Completer<dynamic>();
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyCopyPage(api: api, requestId: 7, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.tap(find.text('View private copy'));
      await tester.pump();
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      await tester.pump();
      api.pending!.complete({
        'schema_version': 1,
        'request_id': 7,
        'owner_id': 1,
        'scope': 'self_service_account_copy',
        'sections': {'secret': 'PRIVATE LATE COPY'},
      });
      await tester.pumpAndSettle();
      expect(find.textContaining('PRIVATE LATE COPY'), findsNothing);
      expect(find.text('View private copy'), findsNothing);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpWidget(const SizedBox());
    },
  );
  for (final receiptId in <num>[7, 8, 7.0]) {
    testWidgets('discard feedback verifies its request and follows language ($receiptId)', (
      tester,
    ) async {
      final verified = receiptId is int && receiptId == 7;
      final api = CopyApi();
      api.discardReceipt = {'request_id': receiptId, 'discarded': true};
      final locale = ValueNotifier(const Locale('en'));
      addTearDown(api.close);
      addTearDown(locale.dispose);
      await tester.pumpWidget(ValueListenableBuilder<Locale>(
        valueListenable: locale,
        builder: (_, active, __) => MaterialApp(
          locale: active,
          supportedLocales: const [Locale('en'), Locale('ar')],
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
          home: PrivacyCopyPage(api: api, requestId: 7, ownerId: 1, onExpired: () {}),
        ),
      ));
      await tester.tap(find.text('Discard private copy'));
      await tester.pumpAndSettle();
      final english = verified
          ? 'Private copy discarded.'
          : 'Discard could not be confirmed. Return to request history to check.';
      final arabic = verified
          ? 'تم إتلاف النسخة الخاصة.'
          : 'تعذّر تأكيد إتلاف النسخة. ارجع إلى سجل الطلبات للتحقّق.';
      expect(find.text(english), findsOneWidget);
      expect(find.byType(TextField), findsNothing);
      if (!verified) expect(find.text('Private copy discarded.'), findsNothing);
      locale.value = const Locale('ar');
      await tester.pumpAndSettle();
      expect(find.text(arabic), findsOneWidget);
      expect(find.text(english), findsNothing);
      locale.value = const Locale('en');
      await tester.pumpAndSettle();
      expect(find.text(english), findsOneWidget);
      expect(find.text(arabic), findsNothing);
      expect(api.calls, ['account/privacy-requests/7/access-copy/revoke']);
      expect(api.bodies.single, isEmpty);
      await tester.pumpWidget(const SizedBox());
    });
  }
  for (final superseded in [false, true]) {
    testWidgets('copy expiry stays bound to its session (superseded: $superseded)', (
      tester,
    ) async {
      final api = CopyApi()..pending = Completer<dynamic>();
      addTearDown(api.close);
      var expirations = 0;
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyCopyPage(
            api: api,
            requestId: 7,
            ownerId: 1,
            onExpired: () => expirations++,
          ),
        ),
      );
      await tester.tap(find.text('View private copy'));
      await tester.pump();
      api.live = false;
      api.pending!.completeError(
        ApiException(419, 'Expired', expirationIsCurrent: () => !superseded),
      );
      await tester.pump();
      expect(expirations, superseded ? 0 : 1);
      if (!superseded) expect(find.byType(TextField), findsNothing);
      await tester.pumpWidget(const SizedBox());
    });
  }
  testWidgets('revoked account clears an already visible private copy', (
    tester,
  ) async {
    final api = CopyApi();
    await tester.pumpWidget(
      MaterialApp(
        home: PrivacyCopyPage(api: api, requestId: 7, ownerId: 1, onExpired: () {}),
      ),
    );
    await tester.tap(find.text('View private copy'));
    await tester.pumpAndSettle();
    expect(find.textContaining('PRIVATE CUSTOMER COPY'), findsOneWidget);
    api.live = false;
    await tester.pump(const Duration(seconds: 1));
    expect(find.textContaining('PRIVATE CUSTOMER COPY'), findsNothing);
    await tester.pumpWidget(const SizedBox());
  });
}
