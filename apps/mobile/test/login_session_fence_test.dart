import 'dart:async';

import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/main.dart';
import 'package:creabiz_ev/preferences.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'test_support.dart';

class DeferredFirstLoginApi extends FixtureApi {
  final firstResponse = Completer<Account>();
  int signIns = 0;

  @override
  Future<Account> signIn(String email, String password, {String? name}) {
    signIns++;
    if (signIns == 1) return firstResponse.future;
    return super.signIn(email, password, name: name);
  }
}

class DeferredPolicyLoginApi extends FixtureApi {
  DeferredPolicyLoginApi({required String role})
    : super(role: role, arabicEnabled: true);

  final release = Completer<void>();
  bool signingIn = false;
  int languageReads = 0;

  @override
  Future<Account> signIn(String email, String password, {String? name}) async {
    signingIn = true;
    try {
      await release.future;
      return await super.signIn(email, password, name: name);
    } finally {
      signingIn = false;
    }
  }

  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path == 'regions' && query['include'] == 'languages') {
      languageReads++;
      if (signingIn) throw const ApiException(409, 'Session changed.');
    }
    return super.request(path, method: method, body: body, query: query);
  }
}

Future<void> enterCredentials(WidgetTester tester) async {
  await tester.enterText(
    find.byKey(const Key('auth-email')),
    'synthetic@example.test',
  );
  await tester.enterText(
    find.byKey(const Key('auth-password')),
    'synthetic-password',
  );
}

void main() {
  for (final role in ['customer', 'vendor']) {
    testWidgets(
      '$role sign-in restores language policy interrupted by app resume',
      (tester) async {
        final api = DeferredPolicyLoginApi(role: role);
        addTearDown(api.close);
        final store = TestStore()..value = '{"theme":"system","locale":"ar"}';
        final prefs = AppPreferences(store);
        await prefs.load();
        await tester.pumpWidget(EvApp(preferences: prefs, api: api));
        await tester.pumpAndSettle();
        final dynamic workspace = tester.state(find.byType(Workspace));
        TextDirection direction() =>
            Directionality.of(tester.element(find.byType(Workspace)));
        expect(api.languageReads, 1);
        expect(direction(), TextDirection.rtl);

        await enterCredentials(tester);
        final Future<void> login = workspace.login();
        await tester.pump();
        expect(api.signingIn, isTrue);
        tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
        await tester.pump();
        tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
        await tester.pump();
        expect(api.languageReads, 2);
        expect(direction(), TextDirection.ltr);
        expect(prefs.supportedLocales, [const Locale('en')]);

        api.release.complete();
        await login;
        await tester.pumpAndSettle();
        expect(workspace.account?.role, role);
        expect(api.languageReads, 3);
        expect(direction(), TextDirection.rtl);
        expect(prefs.supportedLocales, [const Locale('en'), const Locale('ar')]);
        expect(store.value, '{"theme":"system","locale":"ar"}');
        expect(tester.takeException(), isNull);
      },
    );
  }

  testWidgets('revoked asynchronous sign-in cannot repopulate a signed-out app',
      (tester) async {
    final api = DeferredFirstLoginApi();
    addTearDown(api.close);
    final prefs = AppPreferences(TestStore());
    await prefs.load();
    await tester.pumpWidget(EvApp(preferences: prefs, api: api));
    await tester.pumpAndSettle();
    final dynamic workspace = tester.state(find.byType(Workspace));

    await enterCredentials(tester);
    final Future<void> staleLogin = workspace.login();
    await tester.pump();
    expect(workspace.busy, isTrue);
    expect(api.signIns, 1);

    workspace.expiredSession();
    await tester.pumpAndSettle();
    expect(workspace.account, isNull);

    api.firstResponse.complete(Account.fromJson({
      'id': 9,
      'name': 'Revoked vendor identity',
      'role': 'vendor',
    }));
    await staleLogin;
    await tester.pumpAndSettle();
    expect(workspace.account, isNull);
    expect(find.byKey(const Key('auth-email')), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('old sign-in response cannot overwrite a newer account',
      (tester) async {
    final api = DeferredFirstLoginApi();
    addTearDown(api.close);
    final prefs = AppPreferences(TestStore());
    await prefs.load();
    await tester.pumpWidget(EvApp(preferences: prefs, api: api));
    await tester.pumpAndSettle();
    final dynamic workspace = tester.state(find.byType(Workspace));

    await enterCredentials(tester);
    final Future<void> staleLogin = workspace.login();
    await tester.pump();
    workspace.expiredSession();
    await tester.pumpAndSettle();

    await enterCredentials(tester);
    await tester.tap(find.byKey(const Key('auth-submit')));
    await tester.pumpAndSettle();
    expect(api.signIns, 2);
    expect(workspace.account?.role, 'customer');
    expect(workspace.account?.name, 'Synthetic test account');

    api.firstResponse.complete(Account.fromJson({
      'id': 9,
      'name': 'Revoked vendor identity',
      'role': 'vendor',
    }));
    await staleLogin;
    await tester.pumpAndSettle();
    expect(workspace.account?.role, 'customer');
    expect(workspace.account?.name, 'Synthetic test account');
    expect(tester.takeException(), isNull);
  });
}
