import 'dart:async';
import 'package:flutter/material.dart';
import 'reservation_times.dart';
import 'package:url_launcher/url_launcher.dart';
import 'api.dart';
import 'strings.dart';
import 'invoice_history.dart';
import 'money_input.dart';

const recurringEn = {
  'active': 'Active',
  'revoked': 'Revoked',
  'pending': 'Pending',
  'prepared': 'Prepared',
  'executing': 'Executing',
  'uncertain': 'Uncertain',
  'completed': 'Completed',
  'expired': 'Expired',
  'cancelled': 'Cancelled',
  'collected': 'Collected',
  'action_required': 'Action required',
  'retry_scheduled': 'Retry scheduled',
  'permanent_failure': 'Permanent failure',
  'payment_method_required': 'Payment method required',
  'recovery_required': 'Recovery required',
  'past_due': 'Past due',
  'insufficient_funds': 'Insufficient funds',
  'authentication_required': 'Authentication required',
  'provider_or_state_unresolved': 'Provider or state unresolved',
  'consent_unavailable': 'Consent unavailable',
  'provider_consent_verified': 'Provider consent verified',
  'consent_recorded': 'Consent recorded',
  'default_selected': 'Default selected',
  'recurring_consented': 'Recurring consented',
  'recurring_disabled': 'Recurring disabled',
  'provider_callback_verified': 'Provider callback verified',

  'paid': 'Paid',
  'unpaid': 'Unpaid',
  'receipt': 'Payment receipt',
  'credit': 'Credit note',
  'title': 'Saved payment authorizations',
  'notice':
      'Test provider only. Card entry is hosted by the provider. Revocation stops future collection; uncertain payments still require reconciliation.',
  'methods': 'Payment methods',
  'enrollments': 'Enrollments',
  'subscriptions': 'Renewal collection',
  'events': 'Consent history',
  'empty': 'No records',
  'loading': 'Loading payment authorizations',
  'closed': 'Private payment view closed. Reopen it to continue.',
  'refresh': 'Refresh status',
  'next': 'Next',
  'previous': 'Previous',
  'consent':
      'I consent to saving this provider payment authorization for future subscription collection.',
  'add': 'Add with hosted provider',
  'continue': 'Continue securely with provider',
  'unavailable':
      'Hosted provider enrollment is not configured. Existing consent can still be revoked.',
  'default': 'Default method',
  'setDefault': 'Set default',
  'revoke': 'Revoke authorization',
  'remove': 'Remove from provider',
  'inspect': 'Inspect hosted enrollment',
  'expiry': 'Consent expires',
  'enable': 'Authorize automatic collection',
  'disable': 'Disable automatic collection',
  'select': 'Choose verified payment method',
  'recurringConsent': 'I authorize recurring collection for this subscription.',
  'authenticate': 'Authenticate existing payment',
  'unsupported':
      'No hosted action is available. Refresh or contact support; do not start another payment.',
  'enabled': 'Automatic collection enabled',
  'disabled': 'Automatic collection disabled',
  'history': 'Invoice and payment history',
  'cancel': 'Cancel',
  'confirm': 'Confirm',
  'unknown':
      'Request outcome may be uncertain. Inspect the existing enrollment or payment before starting another.',
};
const recurringAr = {
  'active': 'نشط',
  'revoked': 'ملغى',
  'pending': 'قيد الانتظار',
  'prepared': 'مُعدّ',
  'executing': 'قيد التنفيذ',
  'uncertain': 'غير مؤكد',
  'completed': 'مكتمل',
  'expired': 'منتهي',
  'cancelled': 'ملغى',
  'collected': 'محصّل',
  'action_required': 'إجراء مطلوب',
  'retry_scheduled': 'إعادة المحاولة مجدولة',
  'permanent_failure': 'تعذر التحصيل',
  'payment_method_required': 'وسيلة دفع مطلوبة',
  'recovery_required': 'مطابقة مطلوبة',
  'past_due': 'متأخر',
  'insufficient_funds': 'رصيد غير كافٍ',
  'authentication_required': 'التوثيق مطلوب',
  'provider_or_state_unresolved': 'نتيجة المزود غير مؤكدة',
  'consent_unavailable': 'التفويض غير متاح',
  'provider_consent_verified': 'تم التحقق من التفويض لدى المزود',
  'consent_recorded': 'تم تسجيل الموافقة',
  'default_selected': 'تم اختيار الوسيلة الافتراضية',
  'recurring_consented': 'تم تفويض التحصيل المتكرر',
  'recurring_disabled': 'تم تعطيل التحصيل المتكرر',
  'provider_callback_verified': 'تم التحقق من إشعار المزود',

  'paid': 'مدفوعة',
  'unpaid': 'غير مدفوعة',
  'receipt': 'إيصال دفع',
  'credit': 'إشعار دائن',
  'title': 'تفويضات الدفع المحفوظة',
  'notice':
      'مزود اختبار فقط. تُدخل بيانات البطاقة على موقع المزود. إلغاء التفويض يوقف التحصيل المستقبلي؛ تبقى الدفعات غير المؤكدة بحاجة للمطابقة.',
  'methods': 'وسائل الدفع',
  'enrollments': 'التسجيلات',
  'subscriptions': 'تحصيل التجديد',
  'events': 'سجل التفويض',
  'empty': 'لا توجد سجلات',
  'loading': 'جارٍ تحميل تفويضات الدفع',
  'closed': 'أُغلق عرض الدفع الخاص. افتحه مجدداً للمتابعة.',
  'refresh': 'تحديث الحالة',
  'next': 'التالي',
  'previous': 'السابق',
  'consent': 'أوافق على حفظ تفويض الدفع لدى المزود لتحصيل الاشتراكات مستقبلاً.',
  'add': 'إضافة عبر موقع المزود',
  'continue': 'المتابعة الآمنة مع المزود',
  'unavailable': 'تسجيل المزود غير مهيأ. يمكنك إلغاء التفويض المحفوظ.',
  'default': 'وسيلة افتراضية',
  'setDefault': 'تعيين افتراضية',
  'revoke': 'إلغاء التفويض',
  'remove': 'إزالة من المزود',
  'inspect': 'فحص التسجيل لدى المزود',
  'expiry': 'انتهاء التفويض',
  'enable': 'تفويض التحصيل التلقائي',
  'disable': 'تعطيل التحصيل التلقائي',
  'select': 'اختيار وسيلة دفع متحققة',
  'recurringConsent': 'أفوض التحصيل المتكرر لهذا الاشتراك.',
  'authenticate': 'توثيق الدفعة الحالية',
  'unsupported':
      'لا يتوفر إجراء لدى المزود. حدّث الحالة أو اتصل بالدعم؛ لا تبدأ دفعة أخرى.',
  'enabled': 'التحصيل التلقائي مفعّل',
  'disabled': 'التحصيل التلقائي معطّل',
  'history': 'سجل الفواتير والمدفوعات',
  'cancel': 'إلغاء',
  'confirm': 'تأكيد',
  'unknown':
      'قد تكون نتيجة الطلب غير مؤكدة. افحص التسجيل أو الدفعة الحالية قبل بدء أخرى.',
};

bool trustedPaymentUrl(Uri u) =>
    u.scheme == 'https' &&
    ['checkout.stripe.com', 'hooks.stripe.com'].contains(u.host) &&
    u.userInfo.isEmpty &&
    (!u.hasPort || u.port == 443);

class RecurringPaymentsView extends StatefulWidget {
  final EvApi api;
  final VoidCallback onExpired;
  final Future<bool> Function(Uri)? openProvider;
  const RecurringPaymentsView({
    super.key,
    required this.api,
    required this.onExpired,
    this.openProvider,
  });
  @override
  State<RecurringPaymentsView> createState() => _RecurringState();
}

class _RecurringState extends State<RecurringPaymentsView>
    with WidgetsBindingObserver {
  String kind = 'methods';
  int page = 1, generation = 0;
  bool busy = false, consent = false, uncertain = false;
  Object? error;
  Map<String, dynamic>? result;
  Uri? hosted;
  String? enrollmentKey;
  late final EvApi originalApi;
  late final bool Function() originalSession;
  StreamSubscription<int>? session;
  Route<dynamic>? consentRoute;
  bool retired = false, foreground = true;
  bool get visible => mounted && foreground && !retired &&
      identical(originalApi, widget.api) && originalSession();
  bool current(int view) => visible && view == generation;

  void clearPrivate() {
    generation++;
    result = null;
    hosted = null;
    error = null;
    consent = false;
    busy = false;
    page = 1;
    final route = consentRoute;
    consentRoute = null;
    if (route != null) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (route.isActive) route.navigator?.removeRoute(route);
      });
    }
  }

  void retire() {
    retired = true;
    clearPrivate();
    enrollmentKey = null;
    uncertain = false;
  }
  String t(String k) =>
      (Localizations.localeOf(context).languageCode == 'ar'
          ? recurringAr
          : recurringEn)[k] ??
      k;
  @override
  void initState() {
    super.initState();
    originalApi = widget.api;
    originalSession = originalApi.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    session = originalApi.sessionEvents.listen((_) {
      if (mounted) setState(retire);
    });
    if (visible) load();
  }

  @override
  void didUpdateWidget(covariant RecurringPaymentsView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.api, widget.api)) retire();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!mounted) return;
    setState(() {
      foreground = state == AppLifecycleState.resumed;
      if (!foreground) clearPrivate();
    });
  }

  @override
  void dispose() {
    retire();
    session?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  void fail(Object e) {
    error = e;
    result = null;
    hosted = null;
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
  }

  Future<void> load({Uri? confirmedHosted, bool confirmed = false}) async {
    if (!visible) return;
    final epoch = ++generation;
    setState(() {
      busy = true;
      error = null;
      result = null;
      hosted = null;
    });
    try {
      final endpoint = {
        'methods': 'payment-methods',
        'enrollments': 'payment-enrollments',
        'subscriptions': 'recurring-subscriptions',
        'events': 'recurring-events',
      }[kind]!;
      final r = Map<String, dynamic>.from(
        await originalApi.request(
              'commercial/$endpoint',
              query: {'page': '$page'},
            )
            as Map,
      );
      if (current(epoch)) setState(() {
        result = r;
        hosted = confirmedHosted;
        if (confirmed) uncertain = false;
      });
    } catch (e) {
      if (current(epoch)) setState(() => fail(e));
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  Uri? actionUrl(dynamic value) {
    if (value == null) return null;
    final u = value is String ? Uri.tryParse(value) : null;
    if (u == null || !trustedPaymentUrl(u))
      throw const ApiException(502, 'Untrusted provider URL');
    return u;
  }

  Future<void> mutate(
    String path, {
    String method = 'POST',
    Map<String, dynamic>? body,
    bool enrollment = false,
  }) async {
    if (!visible) return;
    final epoch = ++generation;
    setState(() {
      busy = true;
      uncertain = true;
      error = null;
      hosted = null;
    });
    try {
      final r = Map<String, dynamic>.from(
        await originalApi.request(path, method: method, body: body ?? {}) as Map,
      );
      if (!current(epoch)) return;
      final next = actionUrl(r['hosted_url']);
      if (enrollment) {
        enrollmentKey = null;
        kind = 'enrollments';
        page = 1;
        consent = false;
      }
      await load(confirmedHosted: next, confirmed: true);
    } catch (e) {
      if (current(epoch))
        setState(() {
          fail(e);
          uncertain = true;
        });
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  Future<void> enable(Map<String, dynamic> sub) async {
    if (!visible || busy) return;
    final epoch = ++generation;
    setState(() => busy = true);
    try {
      final m = Map<String, dynamic>.from(
        await originalApi.request('commercial/payment-methods') as Map,
      );
      if (!current(epoch)) return;
      final methods = (m['methods']['data'] as List)
          .cast<Map>()
          .where((r) => r['status'] == 'active' && r['usable'] != false)
          .toList();
      if (methods.isEmpty || m['collection_available'] != true)
        throw ApiException(409, t('unavailable'));
      int selected = methods.first['id'] as int;
      bool accepted = false;
      final yes = await showDialog<bool>(
        context: context,
        builder: (context) {
          consentRoute = ModalRoute.of(context);
          if (!current(epoch)) return const SizedBox.shrink();
          return StatefulBuilder(
          builder: (context, update) => AlertDialog(
            title: Text(t('enable')),
            content: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                DropdownButtonFormField<int>(
                  initialValue: selected,
                  decoration: InputDecoration(labelText: t('select')),
                  items: methods
                      .map(
                        (r) => DropdownMenuItem(
                          value: r['id'] as int,
                          child: Text('${r['brand']} •••• ${r['last_four']}'),
                        ),
                      )
                      .toList(),
                  onChanged: (v) => update(() => selected = v!),
                ),
                CheckboxListTile(
                  value: accepted,
                  title: Text(t('recurringConsent')),
                  onChanged: (v) => update(() => accepted = v == true),
                ),
              ],
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: Text(t('cancel')),
              ),
              FilledButton(
                onPressed: accepted && current(epoch) ? () {
                  if (current(epoch)) Navigator.pop(context, true);
                } : null,
                child: Text(t('confirm')),
              ),
            ],
          ),
        );
        },
      );
      consentRoute = null;
      if (!current(epoch) || yes != true) return;
      await mutate(
        'commercial/subscriptions/${sub['id']}/collection-policy',
        method: 'PUT',
        body: {
          'enabled': true,
          'mandate_id': selected,
          'consent': true,
          'expected_version': sub['collection_policy']?['version'] ?? 0,
        },
      );
    } catch (e) {
      if (current(epoch)) setState(() => fail(e));
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  Widget btn(String key, VoidCallback fn) {
    final view = generation;
    return TextButton(onPressed: busy || !visible ? null : () {
      if (current(view) && !busy) fn();
    }, child: Text(t(key)));
  }
  @override
  Widget build(BuildContext context) {
    final view = generation;
    final data = !visible || result == null
        ? null
        : kind == 'methods'
        ? result!['methods'] as Map
        : result!;
    final rows = (data?['data'] as List? ?? []).cast<Map>();
    return Scaffold(
      appBar: AppBar(title: Text(t('title'))),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(t('notice')),
            if (!visible) Semantics(liveRegion: true, child: Text(t('closed'))),
            if (visible) ...[
            DropdownButton<String>(
              value: kind,
              isExpanded: true,
              items: ['methods', 'enrollments', 'subscriptions', 'events']
                  .map((k) => DropdownMenuItem(value: k, child: Text(t(k))))
                  .toList(),
              onChanged: busy
                  ? null
                  : (v) {
                      if (!current(view) || busy) return;
                      consent = false;
                      kind = v!;
                      page = 1;
                      load();
                    },
            ),
            if (busy) Semantics(liveRegion: true, child: LinearProgressIndicator(
              semanticsLabel: t('loading'),
            )),
            if (error != null)
              Text(
                EvStrings.of(context).t(errorKey(error!)),
                key: const Key('recurring-error'),
              ),
            if (uncertain) Semantics(liveRegion: true, child: Text(t('unknown'))),
            if (hosted != null)
              btn('continue', () async {
                final url = hosted;
                if (!current(view) || url == null) return;
                try {
                  final ok =
                      await (widget.openProvider?.call(url) ??
                          launchUrl(
                            url,
                            mode: LaunchMode.externalApplication,
                          ));
                  if (!ok && current(view))
                    setState(() => error = ApiException(503, t('unsupported')));
                } catch (e) {
                  if (current(view)) setState(() => error = e);
                }
              }),
            if (result != null && kind == 'methods') ...[
              if (result!['hosted_available'] == true) ...[
                CheckboxListTile(
                  value: consent,
                  title: Text(t('consent')),
                  onChanged: busy
                      ? null
                      : (v) { if (current(view) && !busy) setState(() => consent = v == true); },
                ),
                FilledButton(
                  onPressed: !busy && consent
                      ? () {
                          if (!current(view) || busy || !consent || result == null) return;
                          enrollmentKey ??=
                              'native-${DateTime.now().microsecondsSinceEpoch}';
                          mutate(
                            'commercial/payment-enrollments',
                            body: {
                              'consent': true,
                              'consent_version': result!['consent_version'],
                              'idempotency_key': enrollmentKey,
                            },
                            enrollment: true,
                          );
                        }
                      : null,
                  child: Text(t('add')),
                ),
              ] else
                Text(t('unavailable')),
            ],
            if (result != null && rows.isEmpty) Text(t('empty')),
            for (final row in rows)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      if (kind == 'methods') ...[
                        Text(
                          '${row['brand']} •••• ${row['last_four']}',
                          style: Theme.of(context).textTheme.titleMedium,
                        ),
                        Text('${row['exp_month']}/${row['exp_year']}'),
                        Text(t('${row['status']}')),
                        Text('${t('expiry')}: ${serverEventTime(context, row['consent_expires_at'])}'),
                        if (row['id'] == result!['default_method_id'])
                          Text(t('default')),
                        if (row['status'] == 'active')
                          Wrap(
                            children: [
                              btn(
                                'setDefault',
                                () => mutate(
                                  'commercial/payment-methods/${row['id']}/default',
                                  body: {
                                    'expected_version': result!['version'],
                                  },
                                ),
                              ),
                              btn(
                                'revoke',
                                () => mutate(
                                  'commercial/payment-methods/${row['id']}',
                                  method: 'DELETE',
                                  body: {'expected_version': row['version']},
                                ),
                              ),
                            ],
                          )
                        else if (row['detach_status'] != 'detached')
                          btn(
                            'remove',
                            () => mutate(
                              'commercial/payment-methods/${row['id']}/detach',
                            ),
                          ),
                      ] else if (kind == 'enrollments') ...[
                        Text('#${row['id']} · ${row['status']}'),
                        Text(serverEventTime(context, row['expires_at'])),
                        btn(
                          'inspect',
                          () => mutate(
                            'commercial/payment-enrollments/${row['id']}/inspect',
                          ),
                        ),
                      ] else if (kind == 'subscriptions') ...[
                        btn(
                          'history',
                          () => Navigator.of(context).push(
                            MaterialPageRoute<void>(
                              builder: (_) => SubscriptionPaymentHistory(
                                api: widget.api,
                                subscription: row['id'] as int,
                                onExpired: widget.onExpired,
                              ),
                            ),
                          ),
                        ),
                        Text('#${row['id']} · ${row['status']}'),
                        Text(
                          t(
                            row['collection_policy']?['enabled'] == true ||
                                    row['collection_policy']?['enabled'] == 1
                                ? 'enabled'
                                : 'disabled',
                          ),
                        ),
                        if (row['latest_collection'] != null) ...[
                          Text(t('${row['latest_collection']['state']}')),
                          Text(
                            row['latest_collection']['failure_code'] == null ? '' : t('${row['latest_collection']['failure_code']}'),
                          ),
                          if (row['latest_collection']['next_attempt_at'] != null)
                            Text(serverEventTime(context, row['latest_collection']['next_attempt_at'])),
                        ],
                        if (row['collection_policy']?['enabled'] == true ||
                            row['collection_policy']?['enabled'] == 1)
                          btn(
                            'disable',
                            () => mutate(
                              'commercial/subscriptions/${row['id']}/collection-policy',
                              method: 'PUT',
                              body: {
                                'enabled': false,
                                'expected_version':
                                    row['collection_policy']['version'],
                              },
                            ),
                          )
                        else if (row['status'] != 'cancelled')
                          btn(
                            'enable',
                            () => enable(Map<String, dynamic>.from(row)),
                          ),
                        if (row['latest_collection']?['state'] ==
                            'action_required')
                          btn(
                            'authenticate',
                            () => mutate(
                              'commercial/subscription-checkouts/${row['latest_collection']['checkout_id']}/authentication',
                            ),
                          ),
                      ] else ...[
                        Text('${row['subject']}'),
                        Text(t('${row['kind']}')),
                        Text(serverEventTime(context, row['created_at'])),
                      ],
                    ],
                  ),
                ),
              ),
            Wrap(
              children: [
                if (page > 1)
                  btn('previous', () {
                    page--;
                    load();
                  }),
                if (data != null && page < (data['last_page'] as int))
                  btn('next', () {
                    page++;
                    load();
                  }),
                btn('refresh', load),
              ],
            ),
            btn(
              'history',
              () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) => InvoiceHistoryView(
                    api: widget.api,
                    onExpired: widget.onExpired,
                  ),
                ),
              ),
            ),
            ],
          ],
        ),
      ),
    );
  }
}

/// Displays immutable invoices, receipts and credits from the canonical ledger.
class SubscriptionPaymentHistory extends StatefulWidget {
  final EvApi api;
  final int subscription;
  final VoidCallback onExpired;
  const SubscriptionPaymentHistory({
    super.key,
    required this.api,
    required this.subscription,
    required this.onExpired,
  });
  @override
  State<SubscriptionPaymentHistory> createState() =>
      _SubscriptionHistoryState();
}

class _SubscriptionHistoryState extends State<SubscriptionPaymentHistory>
    with WidgetsBindingObserver {
  Map<String, dynamic>? data;
  Object? error;
  bool busy = false;
  int generation = 0;
  late final EvApi originalApi;
  late final bool Function() originalSession;
  StreamSubscription<int>? session;
  bool retired = false, foreground = true;
  bool get visible => mounted && foreground && !retired &&
      identical(originalApi, widget.api) && originalSession();
  bool current(int view) => visible && generation == view;

  void clearPrivate() {
    generation++;
    data = null;
    error = null;
    busy = false;
  }
  String t(String k) =>
      (Localizations.localeOf(context).languageCode == 'ar'
          ? recurringAr
          : recurringEn)[k] ??
      k;
  @override
  void initState() {
    super.initState();
    originalApi = widget.api;
    originalSession = originalApi.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    session = originalApi.sessionEvents.listen((_) {
      if (mounted) setState(() {
        retired = true;
        clearPrivate();
      });
    });
    if (visible) load();
  }

  @override
  void didUpdateWidget(covariant SubscriptionPaymentHistory oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.api, widget.api) ||
        oldWidget.subscription != widget.subscription) {
      retired = true;
      clearPrivate();
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (!mounted) return;
    setState(() {
      foreground = state == AppLifecycleState.resumed;
      if (!foreground) clearPrivate();
    });
  }

  @override
  void dispose() {
    retired = true;
    generation++;
    session?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  Future<void> load() async {
    if (!visible) return;
    final epoch = ++generation;
    final subscription = widget.subscription;
    setState(() {
      busy = true;
      data = null;
      error = null;
    });
    try {
      final me = await originalApi.request('me');
      if (!current(epoch)) return;
      if (me is! Map || me['id'] is! int || me['id'] < 1 ||
          !['customer', 'vendor'].contains(me['role'])) {
        throw const ApiException(403, 'Role required.');
      }
      final r = Map<String, dynamic>.from(
        await originalApi.request(
              'commercial/subscriptions/$subscription',
            )
            as Map,
      );
      if (!current(epoch)) return;
      final source = r['subscription'];
      if (source is! Map || source['id'] != subscription ||
          source['user_id'] != me['id'] || r['ledger_balanced'] != true ||
          r['real_payment_processed'] != false || r['invoices'] is! List ||
          r['receipts'] is! List || r['credits'] is! List) {
        throw const ApiException(502, 'Unsupported subscription history');
      }
      final invoices = <int>{};
      for (final i in r['invoices'] as List) {
        if (i is! Map || i['id'] is! int || i['id'] < 1 ||
            !invoices.add(i['id'] as int) || i['subscription_id'] != subscription ||
            i['paid'] is! bool || i['total_minor'] is! int ||
            i['minor_units'] is! int ||
            i['minor_units'] < 0 ||
            i['minor_units'] > 3 ||
            i['total_minor'] < 0)
          throw const ApiException(502, 'Unsupported monetary precision');
      }
      for (final row in [...r['receipts'] as List, ...r['credits'] as List]) {
        if (row is! Map || row['id'] is! int || row['id'] < 1 ||
            !invoices.contains(row['invoice_id']) ||
            row['amount_minor'] is! int || row['amount_minor'] < 0)
          throw const ApiException(502, 'Unsupported monetary precision');
      }
      if (current(epoch)) setState(() => data = r);
    } catch (e) {
      if (current(epoch)) {
        setState(() => error = e);
        if (e is ApiException && [401, 419].contains(e.status))
          widget.onExpired();
      }
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final view = generation;
    return Scaffold(
    appBar: AppBar(title: Text(t('history'))),
    body: SafeArea(
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(t('notice')),
          if (!visible) Semantics(liveRegion: true, child: Text(t('closed'))),
          if (visible) ...[
          if (busy) Semantics(liveRegion: true, child: LinearProgressIndicator(
            semanticsLabel: t('loading'),
          )),
          if (error != null) Text(EvStrings.of(context).t(errorKey(error!))),
          if (data != null)
            for (final i in data!['invoices'] as List)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('${i['number']}'),
                      Text(
                        '${i['currency']} ${minorDecimal(i['total_minor'] as int, i['minor_units'] as int)}',
                      ),
                      Text(t(i['paid'] == true ? 'paid' : 'unpaid')),
                      Text('${serverEventTime(context, i['period_start'])} — ${serverEventTime(context, i['period_end'])}'),
                      for (final receipt in (data!['receipts'] as List).where(
                        (r) => r['invoice_id'] == i['id'],
                      ))
                        Text(
                          '${t('receipt')} #${receipt['id']} · ${i['currency']} ${minorDecimal(receipt['amount_minor'] as int, i['minor_units'] as int)} · ${receipt['evidence']}',
                        ),
                      for (final credit in (data!['credits'] as List).where(
                        (r) => r['invoice_id'] == i['id'],
                      ))
                        Text(
                          '${t('credit')} #${credit['id']} · ${i['currency']} ${minorDecimal(credit['amount_minor'] as int, i['minor_units'] as int)}',
                        ),
                    ],
                  ),
                ),
              ),
          TextButton(onPressed: busy ? null : () { if (current(view)) load(); },
            child: Text(t('refresh'))),
          ],
        ],
      ),
    ),
  );
  }
}
