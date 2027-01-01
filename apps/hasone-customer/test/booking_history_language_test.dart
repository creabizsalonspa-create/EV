import 'dart:async';

import 'package:evcharg/feature/Booking/UI/controller/all_booking_controller.dart';
import 'package:evcharg/feature/Booking/UI/screen/booking_screen.dart';
import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _BookingReads extends AllBookingController {
  int reads = 0;

  @override
  Future<void> fetchBookings() async {
    reads++;
  }
}

void main() {
  testWidgets('booking history link follows the confirmed charging language', (
    tester,
  ) async {
    const preference = 'hasone.source_history.locale';
    SharedPreferences.setMockInitialValues({preference: 'ar'});
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    Get.testMode = true;
    addTearDown(() {
      Get.reset();
      Get.testMode = false;
    });

    final bookings = _BookingReads();
    Get.put<AllBookingController>(bookings);
    final configReads = <Completer<Object?>>[];
    final language = ChargingLanguagePolicy(
      loadConfig: () {
        final read = Completer<Object?>();
        configReads.add(read);
        return read.future;
      },
    );
    addTearDown(language.dispose);

    await tester.pumpWidget(
      ScreenUtilInit(
        designSize: const Size(390, 844),
        builder: (_, child) => GetMaterialApp(
          builder: (context, child) => Directionality(
            textDirection: TextDirection.rtl,
            child: ChargingLanguageScope(notifier: language, child: child!),
          ),
          home: const BookingScreen(),
        ),
      ),
    );
    await tester.pump();
    await tester.pump();

    final english = find.text('Charging history');
    final arabic = find.text('سجل الشحن');
    final initialBookingReads = bookings.reads;
    expect(initialBookingReads, greaterThan(0));
    expect(configReads, hasLength(1));

    void expectHistoryLink(
      Finder active,
      Finder inactive,
      TextDirection direction,
    ) {
      expect(active, findsOneWidget);
      expect(inactive, findsNothing);
      expect(Directionality.of(tester.element(active)), direction);
      final button = find.ancestor(
        of: active,
        matching: find.byWidgetPredicate((widget) => widget is TextButton),
      );
      expect(tester.widget<TextButton>(button).onPressed, isNotNull);
      expect(
        Directionality.of(tester.element(find.text('Booking'))),
        TextDirection.rtl,
      );
      expect(bookings.reads, initialBookingReads);
    }

    Future<void> answerPolicy(int revision, bool arabicEnabled) async {
      configReads.last.complete({
        'default_language': 'en',
        'enabled_languages': ['en', if (arabicEnabled) 'ar'],
        'revision': revision,
      });
      await tester.pump();
      await tester.pump();
    }

    expectHistoryLink(english, arabic, TextDirection.ltr);
    await answerPolicy(1, true);
    expectHistoryLink(arabic, english, TextDirection.rtl);

    final disabling = language.refresh();
    expect(configReads, hasLength(2));
    await answerPolicy(2, false);
    await disabling;
    expectHistoryLink(english, arabic, TextDirection.ltr);
    expect((await SharedPreferences.getInstance()).getString(preference), 'ar');

    final reenabling = language.refresh();
    expect(configReads, hasLength(3));
    await answerPolicy(3, true);
    await reenabling;
    expectHistoryLink(arabic, english, TextDirection.rtl);

    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
