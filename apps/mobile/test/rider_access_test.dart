import 'dart:async';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/rider_access.dart';
import 'test_support.dart';

class RiderApi extends FixtureApi {
  final bodies = <Map<String, dynamic>>[];
  bool loseResponse = true;
  @override
  Future<dynamic> request(String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    expect(path, 'rider-access/tokens');
    if (method == 'POST') {
      bodies.add(Map<String, dynamic>.from(body!));
      if (loseResponse) throw const ApiException(503, 'PRIVATE TRANSPORT');
      // A committed request replay cannot reveal the identifier again.
      return {'created': false, 'token': {'id': 1}};
    }
    return {'data': <Map<String, dynamic>>[], 'current_page': 1, 'last_page': 1, 'total': 0};
  }
}


class PrivateRiderApi extends FixtureApi {
  int authGeneration=0;
  Completer<dynamic>? delayedRead;
  Completer<dynamic>? delayedIssue;
  int readCount=0;
  int mutationCount=0;
  String tokenLabel='Private test card';

  @override
  bool Function() sessionFence() {
    final captured=authGeneration;
    return () => captured==authGeneration;
  }

  Map<String,dynamic> get tokenPage => {
    'data': [
      {
        'id': 42,
        'label': tokenLabel,
        'token_type': 'Central',
        'suffix': '7777',
        'expires_at': '2026-12-01T00:00:00Z',
        'provisioning_state': 'test',
        'revoked_at': null,
      },
    ],
    'current_page': 1,
    'last_page': 1,
    'total': 1,
  };

  @override
  Future<dynamic> request(
    String path, {
    String method='GET',
    Map<String,dynamic>? body,
    Map<String,String> query=const {},
  }) async {
    expect(path,'rider-access/tokens');
    if(method=='GET'){
      readCount++;
      if(delayedRead!=null)return delayedRead!.future;
      return tokenPage;
    }
    if(method=='POST'){
      mutationCount++;
      if(delayedIssue!=null)return delayedIssue!.future;
      return {'value_once': 'TEST-ONE-TIME-SECRET'};
    }
    mutationCount++;
    throw StateError('Unexpected test method: $method');
  }
}

void main() {
  testWidgets('retained rider controls cannot act on a replacement account', (tester) async {
    final old=PrivateRiderApi(), next=PrivateRiderApi()..tokenLabel='Replacement card';
    Widget screen(PrivateRiderApi api)=>MaterialApp(home:RiderAccessView(api:api,onExpired:(){}));
    await tester.pumpWidget(screen(old));
    await tester.pumpAndSettle();
    final stale=tester.widget<TextButton>(find.widgetWithText(TextButton,'Revoke token')).onPressed!;
    final refresh=tester.widget<TextButton>(find.widgetWithText(TextButton,'Refresh')).onPressed!;
    await tester.pumpWidget(screen(next));
    await tester.pumpAndSettle();
    final reads=next.readCount;
    stale();refresh();
    await tester.pumpAndSettle();
    expect(next.readCount,reads);
    expect(find.text('Confirm'),findsNothing);
    expect(find.text('Replacement card'),findsOneWidget);
    expect(next.mutationCount,0);
    expect(old.mutationCount,0);
  });

  testWidgets('retained refresh cannot expose rider rows while backgrounded', (tester) async {
    final api=PrivateRiderApi();
    addTearDown(()=>tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed));
    await tester.pumpWidget(MaterialApp(home:RiderAccessView(api:api,onExpired:(){})));
    await tester.pumpAndSettle();
    final refresh=tester.widget<TextButton>(find.widgetWithText(TextButton,'Refresh')).onPressed!;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    refresh();
    await tester.pump();
    expect(api.readCount,1);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    refresh();
    await tester.pumpAndSettle();
    expect(api.readCount,1);
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(api.readCount,2);
  });

  test('rider expiry uses strict UTC instants and never rolls invalid dates', () {
    final now = DateTime.utc(2026, 11, 29, 8);
    expect(riderExpiryInstant('2026-11-29 08:00:00'), now);
    expect(riderExpiryInstant('2026-11-29T12:00:00+04:00'), now);
    expect(riderExpiryCurrent('2026-11-29T08:00:00Z', now: now), false);
    expect(riderExpiryElapsed('2026-11-29T08:00:00Z', now: now), true);
    expect(riderExpiryCurrent('2026-11-29 08:00:01', now: now), true);
    for (final invalid in [null, '', '2026-02-30T00:00:00Z',
      '2026-11-29T08:00:00', '2026-11-29T08:00:00+14:01',
      '2026-11-29T24:00:00Z', '2026-11-29']) {
      expect(riderExpiryInstant(invalid), isNull);
      expect(riderExpiryCurrent(invalid, now: now), false);
      expect(riderExpiryElapsed(invalid, now: now), false);
    }
  });

  testWidgets('uncertain registration waits for explicit retry and keeps its original request identity', (tester) async {
    final api = RiderApi();
    await tester.pumpWidget(MaterialApp(home: RiderAccessView(api: api, onExpired: () {})));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first, 'My private card');
    await tester.ensureVisible(find.text('Save'));
    await tester.tap(find.text('Save'));
    await tester.pumpAndSettle();
    expect(api.bodies, hasLength(1));
    expect(find.textContaining('PRIVATE TRANSPORT'), findsNothing);
    await tester.pump(const Duration(seconds: 5));
    expect(api.bodies, hasLength(1));
    api.loseResponse = false;
    await tester.tap(find.text('Retry saved request'));
    await tester.pumpAndSettle();
    expect(api.bodies, hasLength(2));
    expect(api.bodies[1], api.bodies[0]);
    expect(find.text('Show identifier'), findsNothing);
    expect(find.text('Register charging access'), findsOneWidget);
  });

  testWidgets('stale rider token load cannot show a prior account', (tester) async {
    final api=PrivateRiderApi()..delayedRead=Completer<dynamic>();
    var expired=0;
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:()=>expired++),
    ));
    await tester.pump();
    api.authGeneration++;
    api.delayedRead!.complete(api.tokenPage);
    await tester.pumpAndSettle();
    expect(find.text('Private test card'),findsNothing);
    expect(find.text('Session expired. Sign in again.'),findsOneWidget);
    expect(expired,1);
  });

  testWidgets('background hides private rider records until explicit refresh', (tester) async {
    final api=PrivateRiderApi();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:(){}),
    ));
    await tester.pumpAndSettle();
    expect(find.text('Private test card'),findsOneWidget);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    expect(find.text('Private test card'),findsNothing);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(find.text('Private test card'),findsNothing);
    expect(api.readCount,1);
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(find.text('Private test card'),findsOneWidget);
    expect(api.readCount,2);
  });

  testWidgets('background clears revealed one-time token and saved retry', (tester) async {
    final api=PrivateRiderApi();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:(){}),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first,'Private test card');
    await tester.ensureVisible(find.text('Save'));
    await tester.tap(find.text('Save'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Show identifier'));
    await tester.tap(find.text('Show identifier'));
    await tester.pump();
    expect(find.text('TEST-ONE-TIME-SECRET'),findsOneWidget);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    expect(find.text('TEST-ONE-TIME-SECRET'),findsNothing);
    expect(find.text('Show identifier'),findsNothing);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(find.text('TEST-ONE-TIME-SECRET'),findsNothing);
  });

  testWidgets('late token issuance after account switch reveals no secret', (tester) async {
    final api=PrivateRiderApi()..delayedIssue=Completer<dynamic>();
    var expired=0;
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:()=>expired++),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first,'Private test card');
    await tester.ensureVisible(find.text('Save'));
    await tester.tap(find.text('Save'));
    await tester.pump();
    api.authGeneration++;
    api.delayedIssue!.complete({'value_once':'PRIOR-ACCOUNT-SECRET'});
    await tester.pumpAndSettle();
    expect(find.text('PRIOR-ACCOUNT-SECRET'),findsNothing);
    expect(find.text('Show identifier'),findsNothing);
    expect(expired,1);
  });


  testWidgets('switching API identity clears previous rider records and old response', (tester) async {
    final oldApi=PrivateRiderApi()..delayedRead=Completer<dynamic>();
    final newApi=PrivateRiderApi()..tokenLabel='New account token';
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:oldApi,onExpired:(){}),
    ));
    await tester.pump();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:newApi,onExpired:(){}),
    ));
    oldApi.delayedRead!.complete(oldApi.tokenPage);
    await tester.pumpAndSettle();
    expect(find.text('Private test card'),findsNothing);
    expect(find.text('New account token'),findsOneWidget);
  });


  testWidgets('registration form from previous session cannot issue token', (tester) async {
    final api=PrivateRiderApi();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:(){}),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first,'Old session card');
    api.authGeneration++;
    await tester.ensureVisible(find.text('Save'));
    await tester.tap(find.text('Save'));
    await tester.pumpAndSettle();
    expect(api.mutationCount,0);
    expect(find.text('Show identifier'),findsNothing);
  });

  testWidgets('confirmation started in another session cannot revoke token', (tester) async {
    final api=PrivateRiderApi();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:(){}),
    ));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Revoke token'));
    await tester.tap(find.text('Revoke token'));
    await tester.pumpAndSettle();
    api.authGeneration++;
    await tester.tap(find.text('Confirm'));
    await tester.pumpAndSettle();
    expect(api.mutationCount,0);
  });


  testWidgets('background preserves uncertain token retry identity without revealing private data', (tester) async {
    final api=RiderApi();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:(){}),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first,'Retry after background');
    await tester.ensureVisible(find.text('Save'));
    await tester.tap(find.text('Save'));
    await tester.pumpAndSettle();
    expect(api.bodies,hasLength(1));
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    expect(find.text('Private records hidden. Refresh to reload.'),findsOneWidget);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(find.text('Retry saved request'),findsOneWidget);
    api.loseResponse=false;
    await tester.tap(find.text('Retry saved request'));
    await tester.pumpAndSettle();
    expect(api.bodies,hasLength(2));
    expect(api.bodies[1],api.bodies[0]);
  });


  testWidgets('background scrubs and dismisses unsaved card identifier form', (tester) async {
    final api=PrivateRiderApi();
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:(){}),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    final secretField=find.byType(TextFormField).at(1);
    await tester.enterText(secretField,'PRIVATE-TEST-NFC-ID');
    final secretController=tester.widget<TextFormField>(secretField).controller!;
    expect(secretController.text,'PRIVATE-TEST-NFC-ID');
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    expect(secretController.text,isEmpty);
    await tester.pumpAndSettle();
    expect(find.text('Save'),findsNothing);
    expect(find.text('Private records hidden. Refresh to reload.'),findsOneWidget);
    expect(api.mutationCount,0);
  });


  testWidgets('account switch while backgrounded revokes pending rider request', (tester) async {
    final api=PrivateRiderApi()..delayedIssue=Completer<dynamic>();
    var expired=0;
    await tester.pumpWidget(MaterialApp(
      home:RiderAccessView(api:api,onExpired:()=>expired++),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Register charging access'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first,'Previous account card');
    await tester.ensureVisible(find.text('Save'));
    await tester.tap(find.text('Save'));
    await tester.pump();
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    api.authGeneration++;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pump();
    api.delayedIssue!.complete({'value_once':'OLD-ACCOUNT-SECRET'});
    await tester.pumpAndSettle();
    expect(expired,1);
    expect(find.text('OLD-ACCOUNT-SECRET'),findsNothing);
    expect(find.text('Retry saved request'),findsNothing);
    expect(find.text('Session expired. Sign in again.'),findsOneWidget);
  });

}
