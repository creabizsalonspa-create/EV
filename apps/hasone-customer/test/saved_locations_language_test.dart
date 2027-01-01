import 'dart:async';

import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/profile/UI/controller/profile_controller.dart';
import 'package:evcharg/feature/profile/UI/screen/Saved_Locations_screen.dart';
import 'package:evcharg/feature/profile/UI/screen/profile_screen.dart';
import 'package:evcharg/feature/profile/model/save_location_model.dart'
    as saved_location;
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _ProfileReads extends ProfileController {
  int savedLocationReads = 0;

  @override
  Future<void> getFavouriteStations() async {}

  @override
  Future<void> getProfile() async {}

  @override
  Future<void> getSavedLocations() async {
    savedLocationReads++;
  }
}

void main() {
  testWidgets('saved locations follow policy while the profile route is open', (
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

    final profile = _ProfileReads();
    Get.put<ProfileController>(profile);
    final readsBeforeOpening = profile.savedLocationReads;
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
    tester.view.physicalSize = const Size(390, 910);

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

    await tester.tap(find.text('Saved Locations'));
    await tester.pumpAndSettle();
    final screen = find.byType(SavedLocationsScreen);
    expect(screen, findsOneWidget);
    expect(profile.savedLocationReads, readsBeforeOpening + 1);
    expect(configReads, hasLength(1));

    Finder screenText(String value) =>
        find.descendant(of: screen, matching: find.text(value));

    void expectCopy(String english, String arabic, {required bool useArabic}) {
      final active = screenText(useArabic ? arabic : english);
      expect(active, findsOneWidget);
      expect(screenText(useArabic ? english : arabic), findsNothing);
      expect(
        Directionality.of(tester.element(active)),
        useArabic ? TextDirection.rtl : TextDirection.ltr,
      );
    }

    Future<void> answerPolicy(int revision, {required bool arabic}) async {
      configReads.last.complete({
        'default_language': 'en',
        'enabled_languages': ['en', if (arabic) 'ar'],
        'revision': revision,
      });
      await tester.pumpAndSettle();
    }

    void expectTitle({required bool arabic}) =>
        expectCopy('Saved Locations', 'المواقع المحفوظة', useArabic: arabic);

    void expectEmpty({required bool arabic}) => expectCopy(
      'No saved locations yet.',
      'لا توجد مواقع محفوظة بعد.',
      useArabic: arabic,
    );

    expectTitle(arabic: false);
    expectEmpty(arabic: false);
    await answerPolicy(1, arabic: true);
    expectTitle(arabic: true);
    expectEmpty(arabic: true);

    profile.savedLocations.assignAll([
      saved_location.Data(
        sId: 'one',
        stationName: 'Station BX',
        address: '14 Harbor Avenue',
        status: 'available',
      ),
      saved_location.Data(
        sId: 'two',
        stationName: 'Station C2',
        address: '92 Castle Lane',
        status: 'Operator inspection scheduled before service resumes',
      ),
      saved_location.Data(sId: 'three', stationName: 'Station D3'),
    ]);
    tester.view.physicalSize = const Size(320, 720);
    await tester.pumpAndSettle();

    void expectCards({required bool arabic}) {
      expect(screenText('متاح'), arabic ? findsNWidgets(2) : findsNothing);
      expect(screenText('available'), arabic ? findsNothing : findsOneWidget);
      expect(screenText('Available'), arabic ? findsNothing : findsOneWidget);
      for (final value in [
        'Station BX',
        '14 Harbor Avenue',
        'Station C2',
        '92 Castle Lane',
        'Operator inspection scheduled before service resumes',
        'Station D3',
      ]) {
        expect(screenText(value), findsOneWidget);
      }
      expect(tester.takeException(), isNull);
    }

    expectCards(arabic: true);
    final revocation = language.refresh();
    expect(configReads, hasLength(2));
    await answerPolicy(2, arabic: false);
    await revocation;
    expectTitle(arabic: false);
    expectCards(arabic: false);
    expect((await SharedPreferences.getInstance()).getString(preference), 'ar');

    final restoration = language.refresh();
    expect(configReads, hasLength(3));
    await answerPolicy(3, arabic: true);
    await restoration;
    expectTitle(arabic: true);
    expectCards(arabic: true);
    expect(profile.savedLocationReads, readsBeforeOpening + 1);

    tester.view.physicalSize = const Size(390, 910);
    await tester.pumpAndSettle();
    await tester.tap(find.byIcon(Icons.arrow_back_ios_new));
    await tester.pumpAndSettle();
    expect(screen, findsNothing);
    expect(find.byType(ProfileScreen), findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
