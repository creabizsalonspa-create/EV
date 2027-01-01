import 'dart:ui';

import 'package:evcharg/app/resource.dart';
import 'package:evcharg/app/widget_button.dart';
import 'package:evcharg/app/wtext.dart';
import 'package:evcharg/feature/Booking/charging_language.dart';
import 'package:flutter/material.dart';
import 'package:flutter_screenutil/flutter_screenutil.dart';
import 'package:get/get.dart';

class HelpCenterFaqScreen extends StatefulWidget {
  const HelpCenterFaqScreen({super.key});

  @override
  State<HelpCenterFaqScreen> createState() => _HelpCenterFaqScreenState();
}

class _HelpCenterFaqScreenState extends State<HelpCenterFaqScreen> {
  static const _faqs = [
    (
      question: 'How do I find my first EV charging station?',
      answer: 'Open the app and enable location to see nearby EV charging stations on the map. Select a station to view details, availability, and pricing. Follow in-app directions to reach the station and start your charging session.',
      arabicQuestion: 'كيف أعثر على أول محطة لشحن سيارتي الكهربائية؟',
      arabicAnswer: 'افتح التطبيق وفعّل خدمة الموقع لعرض محطات شحن السيارات الكهربائية القريبة على الخريطة. اختر محطة للاطلاع على تفاصيلها ومدى توفرها وأسعارها. اتبع الاتجاهات في التطبيق للوصول إلى المحطة وبدء جلسة الشحن.',
    ),
    (
      question: 'How do I track my charging progress?',
      answer: 'Once charging starts, you can track real-time progress including battery percentage and estimated completion time on the Charging screen.',
      arabicQuestion: 'كيف أتابع تقدم عملية الشحن؟',
      arabicAnswer: 'بعد بدء الشحن، يمكنك متابعة تقدمه لحظة بلحظة، بما في ذلك نسبة شحن البطارية والوقت المتوقع لاكتماله، من شاشة الشحن.',
    ),
    (
      question: 'What is the average charging time?',
      answer: 'Charging time depends on your vehicle and charger type. Fast chargers typically take 30–60 minutes, while standard chargers may take several hours.',
      arabicQuestion: 'ما متوسط مدة الشحن؟',
      arabicAnswer: 'تعتمد مدة الشحن على سيارتك ونوع الشاحن. يستغرق الشحن السريع عادةً من 30 إلى 60 دقيقة، بينما قد يستغرق الشحن العادي عدة ساعات.',
    ),
    (
      question: 'Can I modify my charging plan?',
      answer: 'Yes, you can extend or stop your charging session at any time from the Charging screen.',
      arabicQuestion: 'هل يمكنني تعديل خطة الشحن؟',
      arabicAnswer: 'نعم، يمكنك تمديد جلسة الشحن أو إيقافها في أي وقت من شاشة الشحن.',
    ),
    (
      question: 'What if I miss a charging session?',
      answer: 'If you miss a session, you can rebook from the Booking screen. Your previous booking details will be available for quick rebooking.',
      arabicQuestion: 'ماذا أفعل إذا فاتتني جلسة شحن؟',
      arabicAnswer: 'إذا فاتتك جلسة شحن، يمكنك الحجز مجددًا من شاشة الحجز. ستجد تفاصيل حجزك السابق لتسهيل إعادة الحجز.',
    ),
    (
      question: 'How do I change my charging goals?',
      answer: 'Go to Profile > Settings to update your charging preferences and goals.',
      arabicQuestion: 'كيف أغيّر أهداف الشحن؟',
      arabicAnswer: 'افتح الملف الشخصي ثم الإعدادات لتحديث تفضيلات الشحن وأهدافه.',
    ),
    (
      question: 'How do I cancel my subscription?',
      answer: 'You can cancel your subscription from Profile > Settings > Subscription Management.',
      arabicQuestion: 'كيف ألغي اشتراكي؟',
      arabicAnswer: 'يمكنك إلغاء اشتراكك من إدارة الاشتراكات في إعدادات الملف الشخصي.',
    ),
  ];

  int _expandedIndex = 0;

  void _showContactPopup() {
    showDialog(
      context: context,
      builder: (dialogContext) {
        final useArabic =
            ChargingLanguageScope.maybeOf(dialogContext)?.useArabic ?? false;
        return Directionality(
          textDirection: useArabic ? TextDirection.rtl : TextDirection.ltr,
          child: _buildContactPopup(useArabic),
        );
      },
    );
  }

  Widget _buildContactPopup(bool useArabic) {
    return Dialog(
      backgroundColor: Colors.transparent,
      child: Container(
        width: 358.w,
        constraints: BoxConstraints(minHeight: 192.h),
        padding: EdgeInsets.all(16.w),
        decoration: BoxDecoration(
          color: R.color.offWhite,
          borderRadius: BorderRadius.circular(16.r),
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            // ── Email row ──
            Container(
              width: double.infinity,
              padding: EdgeInsets.symmetric(horizontal: 16.w, vertical: 12.h),
              decoration: BoxDecoration(
                color: R.color.white,
                borderRadius: BorderRadius.circular(8.r),
                border: Border.all(color: R.color.lightGray, width: 1),
              ),
              child: Row(
                children: [
                  Container(
                    width: 32.w,
                    height: 32.w,
                    decoration: BoxDecoration(
                      color: R.color.mintGreen,
                      borderRadius: BorderRadius.circular(8.r),
                    ),
                    child: Icon(Icons.email_outlined, size: 16.sp, color: R.color.white),
                  ),
                  SizedBox(width: 12.w),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        WText(text: useArabic ? 'البريد الإلكتروني' : 'Email', color: R.color.neutralGray, fontSize: 11.sp, fontWeight: FontWeight.w400),
                        SizedBox(height: 2.h),
                        Directionality(
                          textDirection: TextDirection.ltr,
                          child: WText(text: 'hello.naasmind@gmail.com', color: R.color.darkNavy, fontSize: 13.sp, fontWeight: FontWeight.w600),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            SizedBox(height: 16.h),

            // ── Phone row ──
            Container(
              width: double.infinity,
              padding: EdgeInsets.symmetric(horizontal: 16.w, vertical: 12.h),
              decoration: BoxDecoration(
                color: R.color.white,
                borderRadius: BorderRadius.circular(8.r),
                border: Border.all(color: R.color.lightGray, width: 1),
              ),
              child: Row(
                children: [
                  Container(
                    width: 32.w,
                    height: 32.w,
                    decoration: BoxDecoration(
                      color: R.color.mintGreen,
                      borderRadius: BorderRadius.circular(8.r),
                    ),
                    child: Icon(Icons.phone_outlined, size: 16.sp, color: R.color.white),
                  ),
                  SizedBox(width: 12.w),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        WText(text: useArabic ? 'خدمة العملاء' : 'Customer Service', color: R.color.neutralGray, fontSize: 11.sp, fontWeight: FontWeight.w400),
                        SizedBox(height: 2.h),
                        Directionality(
                          textDirection: TextDirection.ltr,
                          child: WText(text: '01772-337656', color: R.color.darkNavy, fontSize: 13.sp, fontWeight: FontWeight.w600),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final useArabic = ChargingLanguageScope.maybeOf(context)?.useArabic ?? false;
    return Directionality(
      textDirection: useArabic ? TextDirection.rtl : TextDirection.ltr,
      child: _buildHelpCenter(useArabic),
    );
  }

  Widget _buildHelpCenter(bool useArabic) {
    return Scaffold(
      backgroundColor: R.color.offWhite,
      body: SingleChildScrollView(
        padding: EdgeInsets.zero,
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
                        GestureDetector(
                          onTap: () => Get.back(),
                          child: Icon(Icons.arrow_back_ios_new, color: R.color.darkNavy, size: 20.sp),
                        ),
                        Expanded(
                          child: Center(
                            child: WText(
                              text: useArabic
                                  ? 'مركز المساعدة والأسئلة الشائعة'
                                  : 'Help Center/FAQ',
                              color: R.color.darkNavy,
                              fontSize: 18.sp,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                        SizedBox(width: 22.w),
                      ],
                    ),
                  ),
                ),
              ],
            ),

            Padding(
              padding: EdgeInsets.symmetric(horizontal: 16.w, vertical: 16.h),
              child: Column(
                children: [
                  // ── FAQ items ──
                  ...List.generate(_faqs.length, (i) {
                    final faq = _faqs[i];
                    final isExpanded = _expandedIndex == i;
                    return Column(
                      children: [
                        GestureDetector(
                          onTap: () => setState(() => _expandedIndex = isExpanded ? -1 : i),
                          child: Container(
                            width: 358.w,
                            constraints: BoxConstraints(minHeight: 56.h),
                            padding: EdgeInsets.all(16.w),
                            decoration: BoxDecoration(
                              color: R.color.white,
                              borderRadius: BorderRadius.circular(4.r),
                              border: Border.all(color: R.color.lightGray, width: 1),
                            ),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Row(
                                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                  children: [
                                    Expanded(
                                      child: WText(text: useArabic ? faq.arabicQuestion : faq.question, color: R.color.darkNavy, fontSize: 13.sp, fontWeight: FontWeight.w600),
                                    ),
                                    Icon(
                                      isExpanded ? Icons.keyboard_arrow_up : Icons.keyboard_arrow_down,
                                      size: 20.sp,
                                      color: R.color.neutralGray,
                                    ),
                                  ],
                                ),
                                if (isExpanded) ...[
                                  SizedBox(height: 12.h),
                                  WText(text: useArabic ? faq.arabicAnswer : faq.answer, color: R.color.neutralGray, fontSize: 12.sp, fontWeight: FontWeight.w400),
                                ],
                              ],
                            ),
                          ),
                        ),
                        SizedBox(height: 12.h),
                      ],
                    );
                  }),

                  SizedBox(height: 8.h),

                  // ── Still need help card (358 x 233) ──
                  Container(
                    width: 358.w,
                    padding: EdgeInsets.all(16.w),
                    decoration: BoxDecoration(
                      color: const Color(0xFFEBFBF2),
                      borderRadius: BorderRadius.circular(8.r),
                      border: Border.all(color: R.color.mintGreen, width: 1),
                    ),
                    child: Column(
                      children: [
                        SizedBox(height: 16.h),
                        // ── Chat icon ──
                        Container(
                          width: 48.w,
                          height: 48.w,
                          decoration: BoxDecoration(
                            color: R.color.mintGreen,
                            shape: BoxShape.circle,
                          ),
                          child: Icon(Icons.chat_bubble_outline_rounded, size: 22.sp, color: R.color.white),
                        ),
                        SizedBox(height: 16.h),
                        WText(text: useArabic ? 'هل ما زلت بحاجة إلى المساعدة؟' : 'Still need help?', color: R.color.darkNavy, fontSize: 16.sp, fontWeight: FontWeight.w700, textAlign: TextAlign.center),
                        SizedBox(height: 6.h),
                        WText(text: useArabic ? 'فريق الدعم متاح لمساعدتك على مدار الساعة طوال أيام الأسبوع' : 'Our support team is here to assist you 24/7', color: R.color.neutralGray, fontSize: 12.sp, fontWeight: FontWeight.w400, textAlign: TextAlign.center),
                        SizedBox(height: 24.h),
                        WButton(
                          label: useArabic ? 'تواصل مع الدعم' : 'Contact Support',
                          height: 48.h,
                          radius: 12,
                          buttonColor: R.color.mintGreen,
                          textColor: R.color.white,
                          fontSize: 15.sp,
                          fontWeight: FontWeight.w600,
                          decorationType: DecorationType.solid,
                          onPressed: _showContactPopup,
                        ),
                      ],
                    ),
                  ),
                  SizedBox(height: 16.h),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
