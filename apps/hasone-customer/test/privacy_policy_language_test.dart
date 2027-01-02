import 'dart:async';

import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/Privacy Policy/UI/screen/Privacy_Policy_screen.dart';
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
    'Privacy Policy updates its navigation while keeping the English policy readable',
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

      final entry = find.text('Privacy Policy');
      await tester.ensureVisible(entry);
      await tester.tap(entry);
      await tester.pumpAndSettle();
      final route = find.byType(PrivacyPolicyScreen);
      expect(route, findsOneWidget);

      Finder onRoute(Finder finder) =>
          find.descendant(of: route, matching: finder);

      const policyCopy =
          'Your privacy is important to us. This app collects minimal personal '
          'information, such as location data, to help you find nearby EV '
          'charging stations and provide accurate directions. We do not share '
          'your personal information with third parties without your consent.';

      void expectPolicy({required bool arabic}) {
        final title = onRoute(
          find.text(arabic ? 'سياسة الخصوصية' : 'Privacy & Policy'),
        );
        final back = onRoute(find.byTooltip(arabic ? 'رجوع' : 'Back'));
        expect(title, findsOneWidget);
        final direction = arabic ? TextDirection.rtl : TextDirection.ltr;
        expect(Directionality.of(tester.element(title)), direction);
        expect(back, findsOneWidget);
        expect(Directionality.of(tester.element(back)), direction);
        final titleCenter = tester.getCenter(title).dx;
        final backCenter = tester.getCenter(back).dx;
        expect(
          backCenter,
          arabic ? greaterThan(titleCenter) : lessThan(titleCenter),
        );

        for (final text in ['Privacy Policy', 'Data We Collect', policyCopy]) {
          final english = onRoute(find.text(text));
          expect(english, findsOneWidget);
          expect(Directionality.of(tester.element(english)), TextDirection.ltr);
        }
        expect(tester.takeException(), isNull);
      }

      Future<void> answerPolicy(int revision, {required bool arabic}) async {
        expect(policyReads, hasLength(revision));
        policyReads.last.complete({
          'default_language': 'en',
          'enabled_languages': ['en', if (arabic) 'ar'],
          'revision': revision,
        });
        await tester.pumpAndSettle();
      }

      expectPolicy(arabic: false);
      await answerPolicy(1, arabic: true);
      expectPolicy(arabic: true);

      final revoke = policy.refresh();
      await answerPolicy(2, arabic: false);
      await revoke;
      expectPolicy(arabic: false);
      expect(
        (await SharedPreferences.getInstance()).getString(preference),
        'ar',
      );

      final restore = policy.refresh();
      await answerPolicy(3, arabic: true);
      await restore;
      expectPolicy(arabic: true);

      await tester.tap(onRoute(find.byTooltip('رجوع')));
      await tester.pumpAndSettle();
      expect(route, findsNothing);
      expect(find.byType(ProfileScreen), findsOneWidget);
    },
  );
}
