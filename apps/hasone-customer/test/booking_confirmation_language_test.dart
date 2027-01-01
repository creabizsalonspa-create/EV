import 'dart:async';

import 'package:evcharg/app/widget_button.dart';
import 'package:evcharg/feature/Booking/UI/screen/booking_confirm_screen.dart';
import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/Booking/model/bookingpaymentmodel.dart'
    as payment;
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

void main() {
  testWidgets('booking confirmation tracks the mounted language policy', (
    tester,
  ) async {
    const preference = 'hasone.source_history.locale';
    SharedPreferences.setMockInitialValues({preference: 'ar'});
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    final reads = <Completer<Object?>>[];
    final language = ChargingLanguagePolicy(
      loadConfig: () {
        final response = Completer<Object?>();
        reads.add(response);
        return response.future;
      },
    );
    addTearDown(language.dispose);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(390, 844);

    // The hosted payment flow can return the app's existing English defaults
    // as explicit fields. Custom response copy and booking values stay literal.
    final receipt = payment.Data(
      bookingId: 'booking-123',
      title: 'Booking Successfully',
      subtitle: 'Validated by the station provider.',
      date: '2026-12-31',
      location: 'Bay A-14',
      time: '14:30 UTC',
      stationName: 'Station BX',
      totalAmount: 25.75,
      currencySymbol: 'AED ',
    );

    await tester.pumpWidget(
      ScreenUtilInit(
        designSize: const Size(390, 844),
        builder: (_, _) => MaterialApp(
          builder: (_, child) => Directionality(
            textDirection: TextDirection.rtl,
            child: ChargingLanguageScope(notifier: language, child: child!),
          ),
          home: BookingConfirmScreen(paymentData: receipt),
        ),
      ),
    );
    await tester.pump();

    const labels = {
      'Booking Successfully': 'تم تأكيد الحجز',
      'Date:': 'التاريخ:',
      'Location:': 'الموقع:',
      'Time:': 'الوقت:',
      'Station:': 'المحطة:',
      'Total Amount:': 'المبلغ الإجمالي:',
      'Go to Station': 'اذهب إلى المحطة',
      'Back to Home': 'العودة للرئيسية',
    };

    void expectConfirmation({required bool arabic}) {
      final direction = arabic ? TextDirection.rtl : TextDirection.ltr;
      for (final label in labels.entries) {
        final active = find.text(arabic ? label.value : label.key);
        expect(active, findsOneWidget);
        expect(find.text(arabic ? label.key : label.value), findsNothing);
        expect(Directionality.of(tester.element(active)), direction);
      }
      for (final value in [
        'Validated by the station provider.',
        '2026-12-31',
        'Bay A-14',
        '14:30 UTC',
        'Station BX',
        'AED 25.75',
      ]) {
        expect(find.text(value), findsOneWidget);
      }
      for (final action in ['Go to Station', 'Back to Home']) {
        final button = find.widgetWithText(
          WButton,
          arabic ? labels[action]! : action,
        );
        expect(tester.widget<WButton>(button).onPressed, isNotNull);
      }
    }

    Future<void> answerPolicy(int revision, {required bool arabic}) async {
      reads.last.complete({
        'default_language': 'en',
        'enabled_languages': ['en', if (arabic) 'ar'],
        'revision': revision,
      });
      await tester.pumpAndSettle();
    }

    expect(reads, hasLength(1));
    expectConfirmation(arabic: false);
    await answerPolicy(1, arabic: true);
    expectConfirmation(arabic: true);

    final disabling = language.refresh();
    expect(reads, hasLength(2));
    await answerPolicy(2, arabic: false);
    await disabling;
    expectConfirmation(arabic: false);
    expect((await SharedPreferences.getInstance()).getString(preference), 'ar');

    final reenabling = language.refresh();
    expect(reads, hasLength(3));
    await answerPolicy(3, arabic: true);
    await reenabling;
    expectConfirmation(arabic: true);
    expect(tester.takeException(), isNull);

    tester.view.physicalSize = const Size(320, 720);
    await tester.pumpAndSettle();
    expectConfirmation(arabic: true);
    expect(tester.takeException(), isNull);

    await tester.pumpWidget(const SizedBox.shrink());
  });
}
