import 'dart:async';

import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/Notification/UI/controller/notification_controller.dart';
import 'package:evcharg/feature/Notification/UI/screen/Notification_screen.dart';
import 'package:evcharg/feature/Notification/model/notification_model.dart'
    as notification;
import 'package:evcharg/feature/profile/UI/controller/profile_controller.dart';
import 'package:evcharg/feature/profile/UI/screen/profile_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _ProfileStub extends ProfileController {
  @override
  Future<void> getProfile() async {}
}

class _NotificationStub extends NotificationController {
  int settingsReads = 0;
  int inboxReads = 0;
  final actions = <(String, bool)>[];

  @override
  Future<void> fetchNotificationInbox({int page = 1, int limit = 20}) async {
    inboxReads++;
  }

  @override
  Future<void> fetchNotificationSettings() async {
    settingsReads++;
    settings.value = notification.Data(
      chargingStatusAlerts: true,
      bookingUpdates: true,
      paymentAndSession: true,
    );
  }

  @override
  Future<void> toggleSetting(String key, bool value) async {
    actions.add((key, value));
  }
}

void main() {
  testWidgets('mounted notification preferences follow the language policy', (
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
    Get.put<ProfileController>(_ProfileStub());
    final notifications = _NotificationStub();
    Get.put<NotificationController>(notifications);
    final initialSettingsReads = notifications.settingsReads;
    final initialInboxReads = notifications.inboxReads;
    final configReads = <Completer<Object?>>[];
    final language = ChargingLanguagePolicy(
      loadConfig: () {
        final read = Completer<Object?>();
        configReads.add(read);
        return read.future;
      },
    );
    addTearDown(language.dispose);
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(320, 800);

    await tester.pumpWidget(
      ScreenUtilInit(
        designSize: const Size(390, 844),
        builder: (_, _) => GetMaterialApp(
          builder: (_, child) => Directionality(
            textDirection: TextDirection.rtl,
            child: ChargingLanguageScope(notifier: language, child: child!),
          ),
          home: const ProfileScreen(),
        ),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('Notification'));
    await tester.pumpAndSettle();

    final screen = find.byType(NotificationScreen);
    expect(screen, findsOneWidget);
    expect(configReads, hasLength(1));
    expect(notifications.settingsReads, initialSettingsReads + 1);

    Finder inScreen(Finder finder) =>
        find.descendant(of: screen, matching: finder);

    void expectCopy(bool useArabic) {
      const labels = [
        ('Notification', 'الإشعارات'),
        ('Charging Status Alerts', 'تنبيهات حالة الشحن'),
        ('Real-time charging updates', 'تحديثات الشحن لحظة بلحظة'),
        ('Low Battery Alerts', 'تنبيهات انخفاض البطارية'),
        ('Battery level warnings', 'تحذيرات مستوى البطارية'),
        ('Booking Updates', 'تحديثات الحجز'),
        ('Reservation status updates', 'تحديثات حالة الحجز'),
        ('Station Updates', 'تحديثات المحطات'),
        ('Availability and changes', 'التوافر والتغييرات'),
        ('Payment & Session', 'الدفع والجلسة'),
        ('Payment and usage summary', 'ملخص الدفع والاستخدام'),
      ];
      for (final (english, arabic) in labels) {
        final active = inScreen(find.text(useArabic ? arabic : english));
        expect(active, findsOneWidget);
        expect(inScreen(find.text(useArabic ? english : arabic)), findsNothing);
        expect(
          Directionality.of(tester.element(active)),
          useArabic ? TextDirection.rtl : TextDirection.ltr,
        );
      }
      expect(
        inScreen(find.byTooltip(useArabic ? 'رجوع' : 'Back')),
        findsOneWidget,
      );
      expect(
        tester
            .widgetList<Switch>(inScreen(find.byType(Switch)))
            .map((toggle) => toggle.value),
        [true, false, true, false, true],
      );
      expect(tester.takeException(), isNull);
    }

    Future<void> answerPolicy(int revision, {required bool arabic}) async {
      configReads.last.complete({
        'default_language': 'en',
        'enabled_languages': ['en', if (arabic) 'ar'],
        'revision': revision,
      });
      await tester.pumpAndSettle();
    }

    expectCopy(false);
    await answerPolicy(1, arabic: true);
    expectCopy(true);

    final revocation = language.refresh();
    expect(configReads, hasLength(2));
    await answerPolicy(2, arabic: false);
    await revocation;
    expectCopy(false);
    expect((await SharedPreferences.getInstance()).getString(preference), 'ar');

    final restoration = language.refresh();
    expect(configReads, hasLength(3));
    await answerPolicy(3, arabic: true);
    await restoration;
    expectCopy(true);
    expect(notifications.settingsReads, initialSettingsReads + 1);
    expect(notifications.inboxReads, initialInboxReads);
    expect(notifications.actions, isEmpty);

    final lowBattery = inScreen(find.byType(Switch)).at(1);
    await tester.ensureVisible(lowBattery);
    await tester.tap(lowBattery);
    await tester.pumpAndSettle();
    expect(notifications.actions, [('lowBatteryAlerts', true)]);

    await tester.tap(inScreen(find.byTooltip('رجوع')));
    await tester.pumpAndSettle();
    expect(screen, findsNothing);
    expect(find.byType(ProfileScreen), findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
