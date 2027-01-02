import 'dart:ui';

import 'package:evcharg/app/assets.dart';
import 'package:evcharg/app/resource.dart';
import 'package:evcharg/app/wtext.dart';
import 'package:evcharg/core/service/app_settings/app_settings_service.dart';
import 'package:evcharg/core/service/utils/currency_helper.dart';
import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/profile/UI/controller/profile_controller.dart';
import 'package:evcharg/feature/profile/model/favourite_Station_model.dart' as fav_model;
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:get/get.dart';

class FavouriteStationScreen extends StatefulWidget {
  const FavouriteStationScreen({super.key});

  @override
  State<FavouriteStationScreen> createState() => _FavouriteStationScreenState();
}

class _FavouriteStationScreenState extends State<FavouriteStationScreen> {
  late final ProfileController _controller;

  @override
  void initState() {
    super.initState();
    _controller = Get.isRegistered<ProfileController>()
        ? Get.find<ProfileController>()
        : Get.put(ProfileController());
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _controller.getFavouriteStations();
    });
  }

  @override
  Widget build(BuildContext context) {
    final useArabic = ChargingLanguageScope.maybeOf(context)?.useArabic ?? false;
    return Directionality(
      textDirection: useArabic ? TextDirection.rtl : TextDirection.ltr,
      child: _buildFavouriteStations(useArabic),
    );
  }

  Widget _buildFavouriteStations(bool useArabic) {
    return Scaffold(
      backgroundColor: R.color.offWhite,
      body: Column(
        children: [
          // ── Top green header with blur ──
          Stack(
            children: [
              Container(width: double.infinity, height: 150.h, color: R.color.mintGreenAccent),
              Positioned.fill(
                child: BackdropFilter(
                  filter: ImageFilter.blur(sigmaX: 150, sigmaY: 150),
                  child: Container(color: Colors.transparent),
                ),
              ),
              Container(
                width: double.infinity,
                height: 150.h,
                padding: EdgeInsets.symmetric(horizontal: 16.w),
                child: SafeArea(
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.center,
                    children: [
                      IconButton(
                        onPressed: () => Get.back(),
                        tooltip: useArabic ? 'رجوع' : 'Back',
                        icon: const Icon(Icons.arrow_back_ios_new),
                        color: R.color.darkNavy,
                        iconSize: 20.sp,
                      ),
                      Expanded(
                        child: Center(
                          child: WText(
                            text: useArabic ? 'محطة مفضلة' : 'Favourite Station',
                            color: R.color.darkNavy,
                            fontSize: 18.sp,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                      const SizedBox(width: kMinInteractiveDimension),
                    ],
                  ),
                ),
              ),
            ],
          ),

          Expanded(
            child: Obx(() {
              // Observe global currency so list rebuilds when admin changes currency
              final _ = Get.isRegistered<AppSettingsService>()
                  ? AppSettingsService.to.currencySymbol.value
                  : '';
              if (_controller.favouriteStationsLoading.value) {
                return const Center(child: CircularProgressIndicator());
              }
              if (_controller.favouriteStations.isEmpty) {
                return Center(
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(Icons.favorite_outline, size: 48.sp, color: R.color.neutralGray),
                      SizedBox(height: 12.h),
                      WText(
                        text: useArabic
                            ? 'لا توجد محطات مفضلة بعد.'
                            : 'No favourite stations yet.',
                        color: R.color.neutralGray,
                        fontSize: 14.sp,
                        fontWeight: FontWeight.w500,
                      ),
                    ],
                  ),
                );
              }
              return RefreshIndicator(
                onRefresh: _controller.getFavouriteStations,
                child: ListView.separated(
                  padding: EdgeInsets.symmetric(horizontal: 16.w, vertical: 16.h),
                  itemCount: _controller.favouriteStations.length,
                  separatorBuilder: (_, __) => SizedBox(height: 12.h),
                  itemBuilder: (context, index) {
                    final s = _controller.favouriteStations[index];
                    return _buildStationCard(s, useArabic);
                  },
                ),
              );
            }),
          ),
        ],
      ),
    );
  }

  Widget _buildStationCard(fav_model.Data s, bool useArabic) {
    final isAvailable = s.status?.toLowerCase() == 'available';
    final statusLabel = useArabic && (isAvailable || s.status == null)
        ? 'متاح'
        : s.status ?? 'Available';
    final amount = s.pricePerHour;
    final price = amount == null ? '' : '$amount${getCurrencySymbol()}';

    return Container(
      width: 358.w,
      padding: EdgeInsets.all(16.w),
      decoration: BoxDecoration(
        color: R.color.white,
        borderRadius: BorderRadius.circular(12.r),
        border: Border.all(color: R.color.lightGray, width: 1),
      ),
      child: Row(
        children: [
          // ── Station image with heart overlay ──
          Stack(
            children: [
              ClipRRect(
                borderRadius: BorderRadius.circular(8.r),
                child: (s.image != null && s.image!.isNotEmpty)
                    ? Image.network(
                        s.image!,
                        width: 82.w,
                        height: 82.h,
                        fit: BoxFit.cover,
                        errorBuilder: (_, __, ___) => Image.asset(
                          Assets.saveLocation,
                          width: 82.w,
                          height: 82.h,
                          fit: BoxFit.cover,
                        ),
                      )
                    : Image.asset(
                        Assets.saveLocation,
                        width: 82.w,
                        height: 82.h,
                        fit: BoxFit.cover,
                      ),
              ),
              PositionedDirectional(
                top: 4.h,
                end: 4.w,
                child: Tooltip(
                  message: useArabic ? 'إزالة من المفضلة' : 'Remove from favourites',
                  child: GestureDetector(
                    onTap: () => _controller.toggleFavouriteStationApi(
                      stationId: s.stationId ?? s.sId ?? '',
                      stationName: s.stationName ?? '',
                      address: s.address ?? '',
                      image: s.image,
                      pricePerHour: s.pricePerHour,
                      status: s.status,
                      latitude: s.latitude,
                      longitude: s.longitude,
                    ),
                    child: Container(
                      width: 22.w,
                      height: 22.w,
                      decoration: BoxDecoration(
                        color: R.color.white.withValues(alpha: 0.85),
                        shape: BoxShape.circle,
                      ),
                      child: Icon(Icons.favorite_rounded, size: 13.sp, color: Colors.red),
                    ),
                  ),
                ),
              ),
            ],
          ),
          SizedBox(width: 12.w),

          // ── Name + Address + Available ──
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                WText(
                  text: s.stationName ?? '',
                  color: R.color.darkNavy,
                  fontSize: 13.sp,
                  fontWeight: FontWeight.w700,
                ),
                SizedBox(height: 4.h),
                WText(
                  text: s.address ?? '',
                  color: R.color.neutralGray,
                  fontSize: 11.sp,
                  fontWeight: FontWeight.w400,
                ),
                SizedBox(height: 8.h),
                Row(
                  children: [
                    Container(
                      width: 7.w,
                      height: 7.w,
                      decoration: BoxDecoration(
                        color: isAvailable ? R.color.mintGreen : const Color(0xFFEF4444),
                        shape: BoxShape.circle,
                      ),
                    ),
                    SizedBox(width: 4.w),
                    Flexible(
                      child: WText(
                        text: statusLabel,
                        color: isAvailable ? R.color.mintGreen : const Color(0xFFEF4444),
                        fontSize: 11.sp,
                        fontWeight: FontWeight.w500,
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),

          // ── Price + Navigate ──
          Column(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              if (price.isNotEmpty)
                WText(
                  text: useArabic ? '\u2066$price\u2069/ساعة' : '$price/hr',
                  color: R.color.mintGreen,
                  fontSize: 12.sp,
                  fontWeight: FontWeight.w700,
                ),
              SizedBox(height: 24.h),
              Container(
                width: 32.w,
                height: 32.w,
                decoration: BoxDecoration(color: R.color.mintGreen, shape: BoxShape.circle),
                child: Icon(Icons.navigation_rounded, size: 16.sp, color: R.color.white),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
