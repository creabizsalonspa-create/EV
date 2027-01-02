import 'dart:ui';

import 'package:evcharg/app/resource.dart';
import 'package:evcharg/app/wtext.dart';
import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:evcharg/feature/Notification/UI/controller/notification_controller.dart';
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:get/get.dart';

class NotificationScreen extends StatefulWidget {
  const NotificationScreen({super.key});

  @override
  State<NotificationScreen> createState() => _NotificationScreenState();
}

class _NotificationScreenState extends State<NotificationScreen> {
  late final NotificationController _controller;

  @override
  void initState() {
    super.initState();
    _controller = Get.isRegistered<NotificationController>()
        ? Get.find<NotificationController>()
        : Get.put(NotificationController());
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _controller.fetchNotificationSettings();
    });
  }

  @override
  Widget build(BuildContext context) {
    final useArabic = ChargingLanguageScope.maybeOf(context)?.useArabic ?? false;
    return Directionality(
      textDirection: useArabic ? TextDirection.rtl : TextDirection.ltr,
      child: _buildSettings(useArabic),
    );
  }

  Widget _buildSettings(bool useArabic) {
    return Scaffold(
      backgroundColor: R.color.offWhite,
      body: SingleChildScrollView(
        child: Column(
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
                              text: useArabic ? 'الإشعارات' : 'Notification',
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

            // ── Settings list ──
            Obx(() {
              if (_controller.settingsLoading.value) {
                return Padding(
                  padding: EdgeInsets.only(top: 40.h),
                  child: const Center(child: CircularProgressIndicator()),
                );
              }
              final s = _controller.settings.value;

              final items = [
                {
                  'icon': Icons.bolt,
                  'title': useArabic ? 'تنبيهات حالة الشحن' : 'Charging Status Alerts',
                  'subtitle': useArabic ? 'تحديثات الشحن لحظة بلحظة' : 'Real-time charging updates',
                  'key': 'chargingStatusAlerts',
                  'value': s?.chargingStatusAlerts ?? false,
                },
                {
                  'icon': Icons.battery_alert_outlined,
                  'title': useArabic ? 'تنبيهات انخفاض البطارية' : 'Low Battery Alerts',
                  'subtitle': useArabic ? 'تحذيرات مستوى البطارية' : 'Battery level warnings',
                  'key': 'lowBatteryAlerts',
                  'value': s?.lowBatteryAlerts ?? false,
                },
                {
                  'icon': Icons.calendar_today_outlined,
                  'title': useArabic ? 'تحديثات الحجز' : 'Booking Updates',
                  'subtitle': useArabic ? 'تحديثات حالة الحجز' : 'Reservation status updates',
                  'key': 'bookingUpdates',
                  'value': s?.bookingUpdates ?? false,
                },
                {
                  'icon': Icons.ev_station_outlined,
                  'title': useArabic ? 'تحديثات المحطات' : 'Station Updates',
                  'subtitle': useArabic ? 'التوافر والتغييرات' : 'Availability and changes',
                  'key': 'stationUpdates',
                  'value': s?.stationUpdates ?? false,
                },
                {
                  'icon': Icons.payment_outlined,
                  'title': useArabic ? 'الدفع والجلسة' : 'Payment & Session',
                  'subtitle': useArabic ? 'ملخص الدفع والاستخدام' : 'Payment and usage summary',
                  'key': 'paymentAndSession',
                  'value': s?.paymentAndSession ?? false,
                },
              ];

              return Padding(
                padding: EdgeInsets.symmetric(horizontal: 16.w, vertical: 16.h),
                child: Column(
                  children: List.generate(items.length, (index) {
                    final n = items[index];
                    final bool enabled = n['value'] as bool;
                    final String key = n['key'] as String;
                    return Container(
                      width: 358.w,
                      margin: EdgeInsets.only(
                          bottom: index < items.length - 1 ? 12.h : 0),
                      padding: EdgeInsets.symmetric(
                          horizontal: 16.w, vertical: 12.h),
                      decoration: BoxDecoration(
                        color: R.color.white,
                        borderRadius: BorderRadius.circular(12.r),
                        border: Border.all(color: R.color.lightGray, width: 1),
                      ),
                      child: Row(
                        children: [
                          // ── Icon ──
                          Container(
                            width: 40.w,
                            height: 40.w,
                            decoration: BoxDecoration(
                              color: R.color.mintGreen,
                              borderRadius: BorderRadius.circular(10.r),
                            ),
                            child: Icon(n['icon'] as IconData,
                                size: 20.sp, color: R.color.white),
                          ),
                          SizedBox(width: 12.w),

                          // ── Title + Subtitle ──
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                WText(
                                  text: n['title'] as String,
                                  color: R.color.darkNavy,
                                  fontSize: 14.sp,
                                  fontWeight: FontWeight.w600,
                                ),
                                SizedBox(height: 2.h),
                                WText(
                                  text: n['subtitle'] as String,
                                  color: R.color.neutralGray,
                                  fontSize: 11.sp,
                                  fontWeight: FontWeight.w400,
                                ),
                              ],
                            ),
                          ),

                          // ── Toggle switch ──
                          _controller.savingKey.value == key
                              ? SizedBox(
                                  width: 24.w,
                                  height: 24.w,
                                  child: const CircularProgressIndicator(strokeWidth: 2),
                                )
                              : Switch(
                                  value: enabled,
                                  onChanged: _controller.savingKey.value.isNotEmpty
                                      ? null // disable all while one is saving
                                      : (val) => _controller.toggleSetting(key, val),
                                  activeThumbColor: R.color.white,
                                  activeTrackColor: R.color.mintGreen,
                                  inactiveThumbColor: R.color.white,
                                  inactiveTrackColor: R.color.lightGray,
                                ),
                        ],
                      ),
                    );
                  }),
                ),
              );
            }),
          ],
        ),
      ),
    );
  }
}
