import 'dart:async';

import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/profile/UI/controller/profile_controller.dart';
import 'package:evcharg/feature/profile/UI/screen/Saved_Locations_screen.dart';
import 'package:evcharg/feature/profile/UI/screen/profile_screen.dart';
import 'package:evcharg/feature/profile/model/profile_model.dart'
    as profile_model;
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

  @override
  Future<void> getSavedLocations() async {}
}

void main() {
  testWidgets(
    'Profile follows language policy and keeps the saved route reachable',
    (tester) async {
      const preference = 'hasone.source_history.locale';
      SharedPreferences.setMockInitialValues({preference: 'ar'});
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      Get.testMode = true;
      addTearDown(() {
        Get.reset();
        Get.testMode = false;
      });
      final profile = Get.put<ProfileController>(_ProfileReads());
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

      const labels = {
        'Profile': 'الملف الشخصي',
        'Sessions': 'الجلسات',
        'kwh used': 'كيلوواط ساعة مستخدمة',
        'Favourites': 'المفضلة',
        'My Vehicle': 'مركبتي',
        'Saved Locations': 'المواقع المحفوظة',
        'Favourite Station': 'محطة مفضلة',
        'Notification': 'الإشعارات',
        'Privacy Policy': 'سياسة الخصوصية',
        'Help Center': 'مركز المساعدة',
        'Share App': 'مشاركة التطبيق',
        'Logout': 'تسجيل الخروج',
      };
      final profileScreen = find.byType(ProfileScreen);
      Finder profileText(String value) =>
          find.descendant(of: profileScreen, matching: find.text(value));

      void expectProfile({required bool arabic}) {
        for (final label in labels.entries) {
          final active = profileText(arabic ? label.value : label.key);
          expect(active, findsOneWidget);
          expect(profileText(arabic ? label.key : label.value), findsNothing);
          expect(
            Directionality.of(tester.element(active)),
            arabic ? TextDirection.rtl : TextDirection.ltr,
          );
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

      expectProfile(arabic: false);
      expect(profileText('User'), findsOneWidget);
      await answerPolicy(1, arabic: true);
      expectProfile(arabic: true);
      expect(profileText('المستخدم'), findsOneWidget);

      profile.profile.value = profile_model.Data(
        fullName: 'Nour Example',
        email: 'nour@example.invalid',
        sessions: 13,
        kwhUsed: 57.4,
        favourites: 2,
      );
      await tester.pumpAndSettle();
      final profileValues = [
        'Nour Example',
        'nour@example.invalid',
        '13',
        '57.4',
        '2',
      ];
      for (final value in profileValues) {
        expect(profileText(value), findsOneWidget);
      }

      await tester.tap(profileText('المواقع المحفوظة'));
      await tester.pumpAndSettle();
      expect(find.byType(SavedLocationsScreen), findsOneWidget);
      await tester.tap(find.byIcon(Icons.arrow_back_ios_new));
      await tester.pumpAndSettle();
      expectProfile(arabic: true);

      final revoke = policy.refresh();
      await answerPolicy(2, arabic: false);
      await revoke;
      expectProfile(arabic: false);
      for (final value in profileValues) {
        expect(profileText(value), findsOneWidget);
      }
      expect(
        (await SharedPreferences.getInstance()).getString(preference),
        'ar',
      );

      final restore = policy.refresh();
      await answerPolicy(3, arabic: true);
      await restore;
      expectProfile(arabic: true);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
}
