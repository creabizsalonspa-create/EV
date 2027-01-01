import 'dart:async';

import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/Privacy Policy/UI/screen/Help_Center_FAQ_screen.dart';
import 'package:evcharg/feature/profile/UI/controller/profile_controller.dart';
import 'package:evcharg/feature/profile/UI/screen/profile_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _ProfileReads extends ProfileController {
  @override
  Future<void> getFavouriteStations() async {}

  @override
  Future<void> getProfile() async {}
}

void main() {
  testWidgets(
    'Help Center follows live language policy through its contact dialog',
    (tester) async {
      const preference = 'hasone.source_history.locale';
      SharedPreferences.setMockInitialValues({preference: 'ar'});
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      Get.testMode = true;
      Get.put<ProfileController>(_ProfileReads());
      addTearDown(() {
        Get.reset();
        Get.testMode = false;
      });

      final policyReads = <Completer<Object?>>[];
      final policy = ChargingLanguagePolicy(
        loadConfig: () {
          final read = Completer<Object?>();
          policyReads.add(read);
          return read.future;
        },
      );
      addTearDown(policy.dispose);
      tester.view.devicePixelRatio = 1;
      tester.view.physicalSize = const Size(320, 750);
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);

      await tester.pumpWidget(
        ScreenUtilInit(
          designSize: const Size(390, 844),
          builder: (_, _) => GetMaterialApp(
            builder: (_, child) => Directionality(
              textDirection: TextDirection.rtl,
              child: ChargingLanguageScope(notifier: policy, child: child!),
            ),
            home: const ProfileScreen(),
          ),
        ),
      );
      await tester.pumpAndSettle();

      Future<void> answerPolicy(int revision, {required bool arabic}) async {
        expect(policyReads, hasLength(revision));
        policyReads.last.complete({
          'default_language': 'en',
          'enabled_languages': ['en', if (arabic) 'ar'],
          'revision': revision,
        });
        await tester.pumpAndSettle();
      }

      void expectLocalized(
        String english,
        String arabic, {
        required bool useArabic,
      }) {
        final active = find.text(useArabic ? arabic : english);
        expect(active, findsOneWidget);
        expect(find.text(useArabic ? english : arabic), findsNothing);
        expect(
          Directionality.of(tester.element(active)),
          useArabic ? TextDirection.rtl : TextDirection.ltr,
        );
      }

      const englishTitle = 'Help Center/FAQ';
      const arabicTitle = 'مركز المساعدة والأسئلة الشائعة';
      const englishQuestion = 'How do I track my charging progress?';
      const arabicQuestion = 'كيف أتابع تقدم عملية الشحن؟';
      const englishAnswer =
          'Once charging starts, you can track real-time progress including '
          'battery percentage and estimated completion time on the Charging screen.';
      const arabicAnswer =
          'بعد بدء الشحن، يمكنك متابعة تقدمه لحظة بلحظة، بما في ذلك نسبة شحن '
          'البطارية والوقت المتوقع لاكتماله، من شاشة الشحن.';

      final helpTile = find.text('Help Center');
      await tester.ensureVisible(helpTile);
      await tester.tap(helpTile);
      await tester.pumpAndSettle();
      expect(find.byType(HelpCenterFaqScreen), findsOneWidget);
      expectLocalized(englishTitle, arabicTitle, useArabic: false);
      expectLocalized(englishQuestion, arabicQuestion, useArabic: false);
      await tester.tap(find.text(englishQuestion));
      await tester.pumpAndSettle();
      expectLocalized(englishAnswer, arabicAnswer, useArabic: false);

      await answerPolicy(1, arabic: true);
      expectLocalized(englishTitle, arabicTitle, useArabic: true);
      expectLocalized(englishQuestion, arabicQuestion, useArabic: true);
      expectLocalized(englishAnswer, arabicAnswer, useArabic: true);

      const englishContact = 'Contact Support';
      const arabicContact = 'تواصل مع الدعم';
      final contact = find.text(arabicContact);
      await tester.ensureVisible(contact);
      expectLocalized(englishContact, arabicContact, useArabic: true);
      await tester.tap(contact);
      await tester.pumpAndSettle();
      expect(find.byType(Dialog), findsOneWidget);
      for (final value in ['hello.naasmind@gmail.com', '01772-337656']) {
        final detail = find.text(value);
        expect(detail, findsOneWidget);
        expect(Directionality.of(tester.element(detail)), TextDirection.ltr);
      }

      void expectContactLabels({required bool arabic}) {
        expectLocalized('Email', 'البريد الإلكتروني', useArabic: arabic);
        expectLocalized('Customer Service', 'خدمة العملاء', useArabic: arabic);
        expect(tester.takeException(), isNull);
      }

      expectContactLabels(arabic: true);
      final revoke = policy.refresh();
      await answerPolicy(2, arabic: false);
      await revoke;
      expectContactLabels(arabic: false);
      expect(
        (await SharedPreferences.getInstance()).getString(preference),
        'ar',
      );

      final restore = policy.refresh();
      await answerPolicy(3, arabic: true);
      await restore;
      expectContactLabels(arabic: true);
      await tester.tapAt(const Offset(10, 10));
      await tester.pumpAndSettle();
      expect(find.byType(Dialog), findsNothing);
      await tester.ensureVisible(find.text(arabicAnswer));
      expectLocalized(englishAnswer, arabicAnswer, useArabic: true);

      final back = find.byIcon(Icons.arrow_back_ios_new);
      await tester.ensureVisible(back);
      await tester.tap(back);
      await tester.pumpAndSettle();
      expect(find.byType(ProfileScreen), findsOneWidget);
      expect(find.text('مركز المساعدة'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
}
