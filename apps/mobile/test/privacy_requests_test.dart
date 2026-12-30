import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/privacy_requests.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';

/// Widget API contract fixture. HTTP transport and ownership are validated by
/// api_test.dart and PrivacyRequestTest.php respectively.
class _PrivacyApi extends EvApi {
  _PrivacyApi() : super(Uri.parse('https://example.invalid'));
  final rows = <Map<String, dynamic>>[];
  final received = <Map<String, dynamic>>[];
  final withdrawals = <String>[];
  final contactWrites = <Map<String, dynamic>>[];
  Completer<void>? holdContact;
  bool forgeContact = false;
  final securityWrites = <Map<String, dynamic>>[];
  Completer<void>? holdSecurity;
  bool forgeSecurity = false;
  Completer<void>? holdGet;
  Completer<void>? holdPost;
  Completer<void>? holdWithdraw;
  Completer<void>? holdDiscard;
  int discardWrites = 0;
  int privateReads = 0;
  Object? copyOwnerId;
  Object copyRequestId = 7;
  bool failRead = false;
  bool malformedRow = false;
  bool duplicateIds = false;
  bool invalidPage = false;
  bool failReadbackOnce = false;
  bool failPostAfterHold = false;

  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path == 'account/privacy-requests' && method == 'GET') {
      privateReads++;
      if (failRead) {
        throw const ApiException(503, 'PRIVATE_INTERNAL_FAILURE_CONTEXT');
      }
      if (holdGet != null) await holdGet!.future;
      if (rows.isNotEmpty && failReadbackOnce) {
        failReadbackOnce = false;
        throw const ApiException(503, 'readback unavailable');
      }
      return {
        'data': malformedRow
            ? <Map<String, dynamic>>[
                {'id': 'not-an-integer', 'kind': 'access',
                  'status': 'pending', 'details': 'PRIVATE MALFORMED ITEM'},
              ]
            : duplicateIds && rows.isNotEmpty
                ? [rows.first, rows.first]
                : rows,
        'current_page': invalidPage ? 2 : 1,
        'last_page': invalidPage ? 2 : 1,
        'total': invalidPage ? 26 : duplicateIds ? 2 : rows.length,
      };
    }
    if (path == 'account/privacy-requests' && method == 'POST') {
      if (holdPost != null) await holdPost!.future;
      if (failPostAfterHold) {
        throw const ApiException(401, 'Prior account request was rejected');
      }
      final payload = Map<String, dynamic>.from(body!);
      received.add(payload);
      final prior = rows
          .where((r) => r['idempotency_key'] == payload['idempotency_key'])
          .toList();
      if (prior.isNotEmpty) return prior.first;
      final row = <String, dynamic>{
        'id': rows.length + 1,
        'status': 'pending',
        'resolution': null,
        'decision_note': null,
        'kind': payload['kind'],
        'details': payload['details'],
        'idempotency_key': payload['idempotency_key'],
      };
      rows.add(row);
      return row;
    }
    if (path.endsWith('/minimize-contact') && method == 'POST') {
      contactWrites.add(Map<String, dynamic>.from(body!));
      if (holdContact != null) await holdContact!.future;
      return {
        'request_id': 22, 'case_status': 'reviewing',
        'optional_phone_removed': true, 'profile_phone_changed': true,
        'live_challenges_cancelled': 1, 'challenge_payloads_cleared': 1,
        'verification_receipts_retained': true,
        'external_deletion_verified': forgeContact,
        'account_deleted': false, 'automated_erasure_performed': false,
        'manual_processing_required': true,
      };
    }
    if (path.endsWith('/secure-account') && method == 'POST') {
      securityWrites.add(Map<String, dynamic>.from(body!));
      if (holdSecurity != null) await holdSecurity!.future;
      return {
        'request_id': 22, 'case_status': 'reviewing',
        'derived_copies_discarded': 1, 'sessions_revoked': true,
        'sign_in_required': true, 'source_records_deleted': forgeSecurity,
        'automated_erasure_performed': false, 'manual_processing_required': true,
      };
    }
    if (path.endsWith('/withdraw') && method == 'POST') {
      withdrawals.add(path);
      if (holdWithdraw != null) await holdWithdraw!.future;
      throw const ApiException(401, 'Prior account withdrawal was rejected');
    }
    if (path == 'account/privacy-requests/7/access-copy' && method == 'POST') {
      return {
        'schema_version': 1,
        'request_id': copyRequestId,
        if (copyOwnerId != null) 'owner_id': copyOwnerId,
        'scope': 'self_service_account_copy',
        'sections': {'profile': {'name': 'PRIVATE OWNER PROFILE'}},
      };
    }
    if (path == 'account/privacy-requests/7/access-copy/revoke' &&
        method == 'POST') {
      discardWrites++;
      if (holdDiscard != null) await holdDiscard!.future;
      rows.single['copy'] = {'status': 'revoked'};
      return {'request_id': 7, 'discarded': true};
    }
    throw ApiException(404, 'Unexpected test endpoint: $method $path');
  }
}

// The consolidated history card sits below the viewport at 800x600.
// Wait for the scroll/layout update, then require the actual control to be
// hit-testable before dispatching a tap or entering private credentials.
Future<void> _visiblePrivacyControl(WidgetTester tester, Finder target) async {
  await tester.ensureVisible(target);
  await tester.pumpAndSettle();
  expect(target.hitTestable(), findsOneWidget);
}

void main() {
  for (final superseded in [false, true]) {
    testWidgets('history expiry stays bound to its session (superseded: $superseded)', (
      tester,
    ) async {
      final api = _PrivacyApi()..holdGet = Completer<void>();
      addTearDown(api.close);
      var expirations = 0;
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(
            api: api,
            ownerId: 1,
            onExpired: () => expirations++,
          ),
        ),
      );
      expect(api.privateReads, 1);
      await api.forgetSession();
      final expirationIsCurrent = api.sessionFence();
      if (superseded) await api.forgetSession();
      api.holdGet!.completeError(
        ApiException(401, 'Expired', expirationIsCurrent: expirationIsCurrent),
      );
      await tester.pumpAndSettle();
      expect(expirations, superseded ? 0 : 1);
    });
  }

  testWidgets('returning from a copy waits for discard before history readback', (
    tester,
  ) async {
    final api = _PrivacyApi()..holdDiscard = Completer<void>();
    addTearDown(api.close);
    api.rows.add({
      'id': 7,
      'kind': 'access',
      'status': 'closed_review',
      'copy': {'status': 'available', 'expires_at': '2027-01-01T00:00:00Z'},
    });
    await tester.pumpWidget(MaterialApp(
      home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
    ));
    await tester.pumpAndSettle();
    final open = find.text('View private account copy');
    await _visiblePrivacyControl(tester, open);
    await tester.tap(open);
    await tester.pumpAndSettle();
    await tester.pageBack();
    await tester.pumpAndSettle();
    expect(api.privateReads, 1);
    expect(open, findsOneWidget);

    await _visiblePrivacyControl(tester, open);
    await tester.tap(open);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Discard private copy'));
    await tester.pump();
    expect(api.discardWrites, 1);
    await tester.pageBack();
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 400));
    expect(open, findsNothing);
    expect(api.privateReads, 1);

    api.holdDiscard!.complete();
    await tester.pumpAndSettle();
    expect(api.privateReads, 2);
    expect(api.discardWrites, 1);
    expect(open, findsNothing);
    expect(find.text('Review closed'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox());
  });

  testWidgets('private export requires the signed-in account identity', (
    tester,
  ) async {
    final api = _PrivacyApi();
    addTearDown(api.close);
    api.rows.add({
      'id': 7,
      'kind': 'access',
      'status': 'closed_review',
      'copy': {'status': 'available', 'expires_at': '2027-01-01T00:00:00Z'},
    });
    await tester.pumpWidget(MaterialApp(
      home: PrivacyRequestsView(api: api, ownerId: 23, onExpired: () {}),
    ));
    await tester.pumpAndSettle();
    final open = find.text('View private account copy');
    await _visiblePrivacyControl(tester, open);
    await tester.tap(open);
    await tester.pumpAndSettle();

    final view = find.text('View private copy');
    final privateData = find.textContaining('PRIVATE OWNER PROFILE');
    final unavailable = find.textContaining('Copy unavailable.');
    for (final (owner, request) in <(Object?, Object)>[
      (null, 7),
      (1, 7),
      ('23', 7),
      (23.0, 7),
      (23, 7.0),
      (23, 7),
    ]) {
      api.copyOwnerId = owner;
      api.copyRequestId = request;
      await tester.tap(view);
      await tester.pumpAndSettle();
      final accepted = owner is int && owner == 23 && request is int;
      expect(privateData, accepted ? findsOneWidget : findsNothing);
      expect(unavailable, accepted ? findsNothing : findsOneWidget);
    }
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox());
  });

  for (final forged in [false, true]) {
    testWidgets('optional contact receipt requires consent and exact evidence (forged=$forged)', (tester) async {
      final api = _PrivacyApi()..forgeContact = forged;
      addTearDown(api.close);
      api.rows.add({'id': 22, 'kind': 'erasure', 'status': 'pending'});
      await tester.pumpWidget(MaterialApp(
        home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
      ));
      await tester.pumpAndSettle();
      final open = find.byKey(const ValueKey('privacy-contact-open-22'));
      await _visiblePrivacyControl(tester, open);
      await tester.tap(open);
      await tester.pumpAndSettle();
      final password = find.byKey(const Key('privacy-contact-password'));
      final factor = find.byKey(const Key('privacy-contact-factor'));
      final consent = find.byKey(const Key('privacy-contact-consent'));
      final submit = find.byKey(const Key('privacy-contact-submit'));
      await _visiblePrivacyControl(tester, password);
      await tester.enterText(password, 'password');
      await _visiblePrivacyControl(tester, factor);
      await tester.enterText(factor, '123456');
      expect(tester.widget<FilledButton>(submit).onPressed, isNull);
      await _visiblePrivacyControl(tester, consent);
      await tester.tap(consent);
      await tester.pumpAndSettle();
      await _visiblePrivacyControl(tester, submit);
      await tester.tap(submit);
      await tester.pumpAndSettle();
      expect(api.contactWrites.single['confirmation'], 'remove_optional_phone');
      expect(api.contactWrites.single['second_factor_code'], '123456');
      expect(password, findsNothing);
      expect(factor, findsNothing);
      expect(open, findsNothing);
      expect(find.byKey(const Key('privacy-success')), forged ? findsNothing : findsOneWidget);
      expect(find.byKey(const Key('privacy-error')), forged ? findsOneWidget : findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('late contact receipt is discarded on background and resume', (tester) async {
    final api = _PrivacyApi()..holdContact = Completer<void>();
    addTearDown(api.close);
    addTearDown(() => tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    api.rows.add({'id': 22, 'kind': 'erasure', 'status': 'pending'});
    await tester.pumpWidget(MaterialApp(
      home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
    ));
    await tester.pumpAndSettle();
    final open = find.byKey(const ValueKey('privacy-contact-open-22'));
    await _visiblePrivacyControl(tester, open);
    await tester.tap(open);
    await tester.pumpAndSettle();
    final password = find.byKey(const Key('privacy-contact-password'));
    await _visiblePrivacyControl(tester, password);
    await tester.enterText(password, 'password');
    final consent = find.byKey(const Key('privacy-contact-consent'));
    await _visiblePrivacyControl(tester, consent);
    await tester.tap(consent);
    await tester.pumpAndSettle();
    final submit = find.byKey(const Key('privacy-contact-submit'));
    await _visiblePrivacyControl(tester, submit);
    await tester.tap(submit);
    await tester.pump();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    api.holdContact!.complete();
    await tester.pumpAndSettle();
    expect(api.contactWrites, hasLength(1));
    expect(find.byKey(const Key('privacy-success')), findsNothing);
    expect(password, findsNothing);
    expect(open, findsNothing);
    expect(api.privateReads, 1);
  });

  for (final forged in [false, true]) {
    testWidgets('erasure security confirms exact receipt before ending session (forged=$forged)', (tester) async {
      final api = _PrivacyApi()..forgeSecurity = forged;
      addTearDown(api.close);
      var ended = 0;
      api.rows.add({'id': 22, 'kind': 'erasure', 'status': 'pending'});
      final fence = api.sessionFence();
      await tester.pumpWidget(MaterialApp(
        home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () => ended++),
      ));
      await tester.pumpAndSettle();
      final open = find.byKey(const ValueKey('privacy-security-open-22'));
      await _visiblePrivacyControl(tester, open);
      await tester.tap(open);
      await tester.pumpAndSettle();
      final password = find.byKey(const Key('privacy-security-password'));
      final factor = find.byKey(const Key('privacy-security-factor'));
      final consent = find.byKey(const Key('privacy-security-consent'));
      final submit = find.byKey(const Key('privacy-security-submit'));
      await _visiblePrivacyControl(tester, password);
      await tester.enterText(password, 'password');
      await _visiblePrivacyControl(tester, factor);
      await tester.enterText(factor, '123456');
      expect(tester.widget<FilledButton>(submit).onPressed, isNull);
      await _visiblePrivacyControl(tester, consent);
      await tester.tap(consent);
      await tester.pumpAndSettle();
      await _visiblePrivacyControl(tester, submit);
      await tester.tap(submit);
      await tester.pumpAndSettle();
      expect(api.securityWrites.single['confirmation'], 'discard_copies_and_revoke_sessions');
      expect(api.securityWrites.single['second_factor_code'], '123456');
      expect(ended, forged ? 0 : 1);
      expect(fence(), forged);
      expect(password, findsNothing);
      expect(factor, findsNothing);
      expect(find.byKey(const Key('privacy-error')), forged ? findsOneWidget : findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('confirmed security revocation clears current device even after backgrounding', (tester) async {
    final api = _PrivacyApi()..holdSecurity = Completer<void>();
    addTearDown(api.close);
    addTearDown(() => tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    var ended = 0;
    final fence = api.sessionFence();
    api.rows.add({'id': 22, 'kind': 'erasure', 'status': 'pending'});
    await tester.pumpWidget(MaterialApp(
      home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () => ended++),
    ));
    await tester.pumpAndSettle();
    final open = find.byKey(const ValueKey('privacy-security-open-22'));
    await _visiblePrivacyControl(tester, open);
    await tester.tap(open);
    await tester.pumpAndSettle();
    final password = find.byKey(const Key('privacy-security-password'));
    await _visiblePrivacyControl(tester, password);
    await tester.enterText(password, 'password');
    final consent = find.byKey(const Key('privacy-security-consent'));
    await _visiblePrivacyControl(tester, consent);
    await tester.tap(consent);
    await tester.pumpAndSettle();
    final submit = find.byKey(const Key('privacy-security-submit'));
    await _visiblePrivacyControl(tester, submit);
    await tester.tap(submit);
    await tester.pump();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    api.holdSecurity!.complete();
    await tester.pumpAndSettle();
    expect(ended, 1);
    expect(fence(), isFalse);
    expect(api.securityWrites, hasLength(1));
    expect(password, findsNothing);
  });


  for (final language in ['en', 'ar']) {
    for (final failureMode in ['duplicate', 'wrong-page']) {
      testWidgets('private pagination verification fails closed ($language, $failureMode)',
          (tester) async {
        final api = _PrivacyApi();
        addTearDown(api.close);
        api.rows.add({
          'id': 44,
          'kind': 'access',
          'status': 'pending',
          'details': 'PRIVATE UNVERIFIED ROW',
        });
        api.duplicateIds = failureMode == 'duplicate';
        api.invalidPage = failureMode == 'wrong-page';
        await tester.pumpWidget(MaterialApp(
          locale: Locale(language),
          supportedLocales: const [Locale('en'), Locale('ar')],
          localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
          home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
        ));
        await tester.pumpAndSettle();
        expect(find.text('PRIVATE UNVERIFIED ROW'), findsNothing);
        expect(find.text(language == 'ar' ? 'سحب الطلب' : 'Withdraw request'),
            findsNothing);
        expect(find.byKey(const Key('privacy-error')), findsOneWidget);
        api.duplicateIds = api.invalidPage = false;
        final refresh = find.byTooltip(language == 'ar' ? 'تحديث' : 'Refresh');
        await tester.ensureVisible(refresh);
        await tester.tap(refresh);
        await tester.pumpAndSettle();
        expect(find.text('PRIVATE UNVERIFIED ROW'), findsOneWidget);
        expect(find.text(language == 'ar' ? 'سحب الطلب' : 'Withdraw request'),
            findsOneWidget);
        expect(find.byKey(const Key('privacy-error')), findsNothing);
        expect(tester.takeException(), isNull);
      });
    }
  }

  for (final language in ['en', 'ar']) {
    testWidgets('a failed private history refresh removes old actions and safely recovers ($language)',
        (tester) async {
      final api = _PrivacyApi();
      addTearDown(api.close);
      api.rows.add({
        'id': 66, 'kind': 'access', 'status': 'pending',
        'details': 'PRIVATE RETAINED REQUEST REASON',
      });
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
      ));
      await tester.pumpAndSettle();
      expect(find.text('PRIVATE RETAINED REQUEST REASON'), findsOneWidget);
      final withdraw = find.text(language == 'ar' ? 'سحب الطلب' : 'Withdraw request');
      expect(withdraw, findsOneWidget);
      api.failRead = true;
      final refresh = find.byTooltip(language == 'ar' ? 'تحديث' : 'Refresh');
      await tester.ensureVisible(refresh);
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(find.text('PRIVATE RETAINED REQUEST REASON'), findsNothing);
      expect(withdraw, findsNothing);
      expect(find.byKey(const Key('privacy-error')), findsOneWidget);
      api.failRead = false;
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(find.text('PRIVATE RETAINED REQUEST REASON'), findsOneWidget);
      expect(withdraw, findsOneWidget);
      expect(tester.takeException(), isNull);
    });
    testWidgets('malformed customer request rows cannot create a withdrawal action ($language)',
        (tester) async {
      final api = _PrivacyApi()..malformedRow = true;
      addTearDown(api.close);
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
      ));
      await tester.pumpAndSettle();
      expect(find.text('PRIVATE MALFORMED ITEM'), findsNothing);
      expect(find.text(language == 'ar' ? 'سحب الطلب' : 'Withdraw request'), findsNothing);
      expect(find.byKey(const Key('privacy-error')), findsOneWidget);
      api.malformedRow = false;
      final refresh = find.byTooltip(language == 'ar' ? 'تحديث' : 'Refresh');
      await tester.ensureVisible(refresh);
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('privacy-error')), findsNothing);
      expect(api.privateReads, 2);
      expect(tester.takeException(), isNull);
    });
  }

  for (final language in ['en', 'ar']) {
    testWidgets('private request failures never expose transport diagnostics ($language)',
        (tester) async {
      final api = _PrivacyApi()..failRead = true;
      addTearDown(api.close);
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
      ));
      await tester.pumpAndSettle();
      expect(find.textContaining('PRIVATE_INTERNAL_FAILURE_CONTEXT'), findsNothing);
      expect(find.textContaining(language == 'ar' ? 'تعذّر التحقق' : 'Unable to verify'),
          findsOneWidget);
      api.failRead = false;
      final refresh = find.byTooltip(language == 'ar' ? 'تحديث' : 'Refresh');
      await tester.ensureVisible(refresh);
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(find.textContaining(language == 'ar' ? 'تعذّر التحقق' : 'Unable to verify'),
          findsNothing);
      expect(find.byKey(const Key('privacy-reason')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  for (final language in ['en', 'ar']) {
    testWidgets('first inactive privacy mount requires foreground refresh ($language)',
        (tester) async {
      final api = _PrivacyApi();
      addTearDown(api.close);
      addTearDown(() => tester.binding.handleAppLifecycleStateChanged(
          AppLifecycleState.resumed));
      api.rows.add({
        'id': 19,
        'kind': 'access',
        'status': 'pending',
        'details': 'PRIVATE INITIAL ACCOUNT REQUEST',
      });
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      await tester.pumpWidget(MaterialApp(
        locale: Locale(language),
        supportedLocales: const [Locale('en'), Locale('ar')],
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
      ));
      await tester.pumpAndSettle();
      expect(api.privateReads, 0);
      expect(find.text('PRIVATE INITIAL ACCOUNT REQUEST'), findsNothing);
      expect(find.byKey(const Key('privacy-reason')), findsNothing);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpAndSettle();
      expect(api.privateReads, 0, reason: 'Resume must not silently read account requests');
      expect(find.byKey(const Key('privacy-reason')), findsOneWidget);
      final refresh = find.byTooltip(language == 'ar' ? 'تحديث' : 'Refresh');
      await tester.ensureVisible(refresh);
      await tester.tap(refresh);
      await tester.pumpAndSettle();
      expect(api.privateReads, 1);
      expect(find.text('PRIVATE INITIAL ACCOUNT REQUEST'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }
  testWidgets('native privacy request submits and stays usable afterwards', (
    tester,
  ) async {
    final api = _PrivacyApi();
    try {
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('No privacy requests yet.'), findsOneWidget);
      await tester.tap(find.byKey(const Key('privacy-confirm')));
      await tester.ensureVisible(find.byKey(const Key('privacy-submit')));
      await tester.tap(find.byKey(const Key('privacy-submit')));
      await tester.pumpAndSettle();
      expect(api.received, hasLength(1));
      expect(api.received.single['kind'], 'access');
      expect(
        (api.received.single['idempotency_key'] as String).length,
        greaterThanOrEqualTo(12),
      );
      expect(find.text('Request recorded for review.'), findsOneWidget);
      expect(find.text('Submitted'), findsOneWidget);
      expect(
        tester
            .widget<FilledButton>(find.byKey(const Key('privacy-submit')))
            .onPressed,
        isNotNull,
      );
    } finally {
      api.close();
    }
  });
  testWidgets(
    'post-commit privacy readback failure retains original request identity',
    (tester) async {
      final api = _PrivacyApi()..failReadbackOnce = true;
      try {
        await tester.pumpWidget(
          MaterialApp(
            home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
          ),
        );
        await tester.pumpAndSettle();
        await tester.tap(find.byKey(const Key('privacy-confirm')));
        await tester.ensureVisible(find.byKey(const Key('privacy-submit')));
        await tester.tap(find.byKey(const Key('privacy-submit')));
        await tester.pumpAndSettle();
        expect(api.rows, hasLength(1));
        expect(api.received, hasLength(1));
        expect(find.byKey(const Key('privacy-error')), findsOneWidget);
        expect(find.text('Request recorded for review.'), findsNothing);
        await tester.tap(find.byKey(const Key('privacy-submit')));
        await tester.pumpAndSettle();
        expect(api.received, hasLength(2));
        expect(
          api.rows,
          hasLength(1),
          reason: 'Retry must not duplicate the request',
        );
        expect(
          api.received[1]['idempotency_key'],
          api.received[0]['idempotency_key'],
        );
        expect(find.text('Request recorded for review.'), findsOneWidget);
      } finally {
        api.close();
      }
    },
  );

  testWidgets('reused privacy view cannot retain previous account reasons', (
    tester,
  ) async {
    final first = _PrivacyApi()..holdGet = Completer<void>();
    final second = _PrivacyApi();
    second.rows.add({
      'id': 44,
      'status': 'pending',
      'kind': 'access',
      'details': 'Second account reason',
      'resolution': null,
      'decision_note': null,
    });
    first.rows.add({
      'id': 12,
      'status': 'pending',
      'kind': 'access',
      'details': 'First account private reason',
      'resolution': null,
      'decision_note': null,
    });
    try {
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(api: first, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.pump();
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(api: second, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Second account reason'), findsOneWidget);
      expect(find.text('First account private reason'), findsNothing);
      first.holdGet!.complete();
      await tester.pumpAndSettle();
      expect(find.text('Second account reason'), findsOneWidget);
      expect(find.text('First account private reason'), findsNothing);
    } finally {
      if (!(first.holdGet?.isCompleted ?? true)) first.holdGet!.complete();
      first.close();
      second.close();
    }
  });

  testWidgets('late privacy submission denial cannot expire a newer session', (
    tester,
  ) async {
    final api = _PrivacyApi()
      ..holdPost = Completer<void>()
      ..failPostAfterHold = true;
    var expired = 0;
    try {
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () => expired++),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('privacy-confirm')));
      await tester.ensureVisible(find.byKey(const Key('privacy-submit')));
      await tester.tap(find.byKey(const Key('privacy-submit')));
      await tester.pump();
      // An explicit sign-out/new sign-in invalidates the request's session.
      // A delayed 401 from the old operation must not log out the next account.
      await api.forgetSession();
      api.holdPost!.complete();
      await tester.pumpAndSettle();
      expect(expired, 0);
      expect(find.byKey(const Key('privacy-error')), findsNothing);
    } finally {
      if (!(api.holdPost?.isCompleted ?? true)) api.holdPost!.complete();
      api.close();
    }
  });

  testWidgets('late privacy withdrawal denial cannot expire a newer session', (
    tester,
  ) async {
    final api = _PrivacyApi()..holdWithdraw = Completer<void>();
    api.rows.add({
      'id': 33,
      'status': 'pending',
      'kind': 'access',
      'details': 'Old account private request',
      'resolution': null,
      'decision_note': null,
    });
    var expired = 0;
    try {
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () => expired++),
        ),
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('Withdraw request'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Withdraw request'));
      await tester.pump();
      expect(api.withdrawals, hasLength(1));
      await api.forgetSession();
      api.holdWithdraw!.complete();
      await tester.pumpAndSettle();
      expect(expired, 0);
      expect(find.byKey(const Key('privacy-error')), findsNothing);
    } finally {
      if (!(api.holdWithdraw?.isCompleted ?? true))
        api.holdWithdraw!.complete();
      api.close();
    }
  });
  testWidgets(
    'background clears private reasons and receipts until explicit refresh',
    (tester) async {
      final api = _PrivacyApi();
      api.rows.add({
        'id': 1,
        'kind': 'access',
        'status': 'pending',
        'details': 'Private retained explanation',
      });
      addTearDown(api.close);
      await tester.pumpWidget(
        MaterialApp(
          home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Private retained explanation'), findsOneWidget);
      await tester.enterText(
        find.byType(TextField).first,
        'Sensitive unfinished explanation',
      );
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      await tester.pumpAndSettle();
      expect(find.text('Private retained explanation'), findsNothing);
      expect(find.text('Sensitive unfinished explanation'), findsNothing);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpAndSettle();
      expect(find.text('Private retained explanation'), findsNothing);
      expect(find.text('No privacy requests yet.'), findsNothing);
    },
  );
  testWidgets(
    'Arabic privacy view uses RTL and keeps the manual-review notice visible',
    (tester) async {
      final api = _PrivacyApi();
      addTearDown(api.close);
      await tester.binding.setSurfaceSize(const Size(390, 844));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('ar'),
          supportedLocales: const [Locale('en'), Locale('ar')],
          localizationsDelegates: const [
            GlobalMaterialLocalizations.delegate,
            GlobalWidgetsLocalizations.delegate,
            GlobalCupertinoLocalizations.delegate,
          ],
          home: PrivacyRequestsView(api: api, ownerId: 1, onExpired: () {}),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('طلبات الخصوصية والبيانات'), findsOneWidget);
      expect(
        Directionality.of(
          tester.element(find.text('طلبات الخصوصية والبيانات')),
        ),
        TextDirection.rtl,
      );
      expect(find.textContaining('تقديم الطلب لا يحذف الحساب'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
  );
}
