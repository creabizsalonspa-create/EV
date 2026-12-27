import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/main.dart';
import 'package:creabiz_ev/preferences.dart';
import 'test_support.dart';

class ReservationIntentApi extends FixtureApi {
  final bool showExpiryHistory;
  ReservationIntentApi({super.arabicEnabled, this.showExpiryHistory = false});

  int epoch = 0;
  int writes = 0;
  @override
  bool Function() sessionFence() {
    final captured = epoch;
    return () => captured == epoch;
  }
  @override
  Future<dynamic> request(String path,{String method='GET',
    Map<String,dynamic>? body,Map<String,String> query=const {}}) async {
    if (path == 'reservations' && method == 'GET') {
      if (showExpiryHistory) {
        return {
          'data': [
            for (final (id, receipt) in [
              (7, null),
              (8, '2026-11-29T04:40:00Z'),
            ])
              {
                'id': id,
                'station_id': 3,
                'status': 'expired_unused',
                'starts_at': '2026-11-29T04:00:00Z',
                'expired_unused_at': receipt,
                'can_check_in': false,
              },
          ],
          'current_page': 1,
          'last_page': 1,
          'total': 2,
        };
      }
      return {'data':[{'id':7,'station_id':3,'status':'confirmed',
        'starts_at':'2026-11-29T04:00:00Z','csms_bound':false,
        'can_check_in':false}],'current_page':1,'last_page':1,'total':1};
    }
    if (path.startsWith('reservations/') && method != 'GET') {
      writes++;
      return {};
    }
    return super.request(path,method:method,body:body,query:query);
  }
}

void main() {
  testWidgets('retained native reservation controls cannot dispatch after page or account retirement',(tester) async {
    final api=ReservationIntentApi();
    addTearDown(api.close);
    final prefs=AppPreferences(TestStore());
    await prefs.load();
    addTearDown(prefs.dispose);
    await tester.pumpWidget(EvApp(api:api,preferences:prefs));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('auth-email')),'fixture@example.test');
    await tester.enterText(find.byKey(const Key('auth-password')),'fixture-password');
    await tester.tap(find.widgetWithText(FilledButton,'Sign in'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Bookings').last);
    await tester.pumpAndSettle();
    final cancel=find.widgetWithText(TextButton,'Cancel booking');
    final start=find.widgetWithText(FilledButton,'Start simulator');
    final review=find.widgetWithText(TextButton,'Review charging price');
    expect(cancel,findsOneWidget);
    final oldCancel=tester.widget<TextButton>(cancel).onPressed!;
    final oldStart=tester.widget<FilledButton>(start).onPressed!;
    final oldReview=tester.widget<TextButton>(review).onPressed!;
    await tester.tap(find.text('Discover').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Bookings').last);
    await tester.pumpAndSettle();
    oldCancel();oldStart();oldReview();
    await tester.pumpAndSettle();
    expect(api.writes,0);
    final next=tester.widget<FilledButton>(start).onPressed!;
    api.epoch++;
    next();
    await tester.pumpAndSettle();
    expect(api.writes,0);
    expect(tester.takeException(),isNull);
  });

  testWidgets('legacy reservation title withholds the unverified outcome in both languages', (tester) async {
    final api = ReservationIntentApi(arabicEnabled: true, showExpiryHistory: true);
    addTearDown(api.close);
    final prefs = AppPreferences(TestStore());
    await prefs.load();
    addTearDown(prefs.dispose);
    await tester.pumpWidget(EvApp(api: api, preferences: prefs));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('auth-email')), 'fixture@example.test');
    await tester.enterText(find.byKey(const Key('auth-password')), 'fixture-password');
    await tester.tap(find.widgetWithText(FilledButton, 'Sign in'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Bookings').last);
    await tester.pumpAndSettle();

    expect(find.text('Reservation #7 · Reservation window ended'), findsOneWidget);
    expect(find.text('Reservation #7 · Reservation window ended without a linked charging session'), findsNothing);
    expect(find.text('Reservation #8 · Reservation window ended without a linked charging session'), findsOneWidget);
    expect(find.text('An unused expiry receipt is unavailable.'), findsOneWidget);

    await prefs.update(locale: const Locale('ar'));
    await tester.pumpAndSettle();
    expect(find.text('الحجز #7 · انتهى موعد الحجز'), findsOneWidget);
    expect(find.text('الحجز #7 · انتهى موعد الحجز دون جلسة شحن مرتبطة'), findsNothing);
    expect(find.text('الحجز #8 · انتهى موعد الحجز دون جلسة شحن مرتبطة'), findsOneWidget);
    expect(find.text('لا يتوفر سجل لانتهاء الحجز غير المستخدم.'), findsOneWidget);
    expect(api.writes, 0);
    expect(tester.takeException(), isNull);
  });
}
