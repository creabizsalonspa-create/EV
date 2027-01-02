import 'dart:async';

import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/profile/UI/controller/profile_controller.dart';
import 'package:evcharg/feature/profile/UI/screen/Favourite_Station_screen.dart';
import 'package:evcharg/feature/profile/UI/screen/profile_screen.dart';
import 'package:evcharg/feature/profile/model/favourite_Station_model.dart'
    as favourite;
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _ProfileReads extends ProfileController {
  int favouriteReads = 0;
  final removals = <(String, String, String, String?, String?)>[];

  @override
  Future<void> getFavouriteStations() async {
    favouriteReads++;
  }

  @override
  Future<void> getProfile() async {}

  @override
  Future<bool> toggleFavouriteStationApi({
    required String stationId,
    required String stationName,
    required String address,
    String? image,
    String? pricePerHour,
    String? status,
    double? latitude,
    double? longitude,
  }) async {
    removals.add((stationId, stationName, address, pricePerHour, status));
    return true;
  }
}

void main() {
  testWidgets('favourite stations follow authorized language while open', (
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
    final readsBeforeOpening = profile.favouriteReads;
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
    await tester.tap(find.text('Favourite Station'));
    await tester.pumpAndSettle();

    final screen = find.byType(FavouriteStationScreen);
    expect(screen, findsOneWidget);
    expect(profile.favouriteReads, readsBeforeOpening + 1);
    expect(configReads, hasLength(1));

    Finder screenText(String text) =>
        find.descendant(of: screen, matching: find.text(text));

    Finder screenTooltip(String text) =>
        find.descendant(of: screen, matching: find.byTooltip(text));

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
        expectCopy('Favourite Station', 'محطة مفضلة', useArabic: arabic);

    void expectEmpty({required bool arabic}) => expectCopy(
      'No favourite stations yet.',
      'لا توجد محطات مفضلة بعد.',
      useArabic: arabic,
    );

    expectTitle(arabic: false);
    expectEmpty(arabic: false);
    expect(screenTooltip('Back'), findsOneWidget);

    await answerPolicy(1, arabic: true);
    expectTitle(arabic: true);
    expectEmpty(arabic: true);
    expect(screenTooltip('رجوع'), findsOneWidget);

    profile.favouriteStations.assignAll([
      favourite.Data(
        stationId: 'fav-1',
        stationName: 'Station BX',
        address: '14 Harbor Avenue',
        status: 'available',
        pricePerHour: '4.50',
      ),
      favourite.Data(
        stationId: 'fav-2',
        stationName: 'Station C2',
        address: '92 Castle Lane',
        status: 'Operator inspection scheduled before service resumes',
      ),
      favourite.Data(stationId: 'fav-3', stationName: 'Station D3'),
    ]);
    tester.view.physicalSize = const Size(320, 720);
    await tester.pumpAndSettle();

    void expectCards({required bool arabic}) {
      expect(screenText('متاح'), arabic ? findsNWidgets(2) : findsNothing);
      expect(screenText('available'), arabic ? findsNothing : findsOneWidget);
      expect(screenText('Available'), arabic ? findsNothing : findsOneWidget);
      expect(
        screenText(arabic ? '\u20664.50\$\u2069/ساعة' : '4.50\$/hr'),
        findsOneWidget,
      );
      for (final literal in [
        'Station BX',
        '14 Harbor Avenue',
        'Station C2',
        '92 Castle Lane',
        'Operator inspection scheduled before service resumes',
        'Station D3',
      ]) {
        expect(screenText(literal), findsOneWidget);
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
    expect(profile.favouriteReads, readsBeforeOpening + 1);
    expect(profile.removals, isEmpty);

    await tester.tap(screenTooltip('إزالة من المفضلة').first);
    await tester.pumpAndSettle();
    expect(profile.removals, [
      ('fav-1', 'Station BX', '14 Harbor Avenue', '4.50', 'available'),
    ]);
    await tester.tap(screenTooltip('رجوع'));
    await tester.pumpAndSettle();
    expect(screen, findsNothing);
    expect(find.byType(ProfileScreen), findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
