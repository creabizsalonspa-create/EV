import 'dart:async';

import 'package:flutter/material.dart';
import 'api.dart';
import 'money_input.dart';
import 'reservation_times.dart';
import 'strings.dart';
import 'subscriptions.dart';
import 'financial_documents.dart';

const recoveryEn = {
  'subscriptionDetail': 'Review subscription',
  'invoiceDocument': 'Private invoice document',
  'title': 'Payment recovery',
  'notices': 'Subscription notices',
  'stage': 'Reminder stage',
  'payment_due': 'Payment due: review your subscription checkout',
  'recovery_required':
      'Review the existing uncertain payment before further action',
  'settled': 'Invoice settled',
  'cancelled': 'Subscription cancelled',
  'dunningNotice':
      'These in-app reminders do not initiate collection. Check renewal collection for payment attempts. Current invoice status comes from the server.',
  'notice':
      'Test-provider evidence only. A completed operation does not necessarily mean a paid invoice. Inspecting status never initiates a new charge or refund.',
  'empty': 'No payment recovery operations.',
  'emptyNotices': 'No subscription notices.',
  'refresh': 'Refresh status',
  'inspect': 'Inspect provider status',
  'confirm':
      'Read the configured provider status for this operation? This cannot initiate a new payment or refund.',
  'cancel': 'Cancel',
  'history': 'Recovery history',
  'unknown':
      'Outcome remains uncertain. Review history and refresh before any further action.',
  'none': 'No recorded events.',
  'next': 'Next',
  'previous': 'Previous',
  'amount': 'Amount',
  'scope': 'Scope',
  'kind': 'Operation',
  'status': 'Status',
  'charging': 'Charging',
  'subscription': 'Subscription',
  'authorize': 'Authorization',
  'capture': 'Capture',
  'refund': 'Refund',
  'cancelOperation': 'Cancellation',
  'prepared': 'Prepared',
  'executing': 'Executing',
  'needs_review': 'Needs review',
  'pending': 'Pending',
  'in_flight': 'In flight',
  'uncertain': 'Uncertain',
  'completed': 'Operation completed',
  'failed': 'Failed',
};
const recoveryAr = {
  'subscriptionDetail': 'مراجعة الاشتراك',
  'invoiceDocument': 'مستند الفاتورة الخاص',
  'title': 'استرداد عمليات الدفع',
  'notices': 'تنبيهات الاشتراك',
  'stage': 'مرحلة التذكير',
  'payment_due': 'دفعة مستحقة: راجع دفع الاشتراك',
  'recovery_required': 'راجع عملية الدفع غير المؤكدة قبل أي إجراء آخر',
  'settled': 'سُددت الفاتورة',
  'cancelled': 'أُلغي الاشتراك',
  'dunningNotice':
      'لا تبدأ هذه التذكيرات التحصيل. راجع تحصيل التجديد لمعرفة محاولات الدفع. حالة الفاتورة الحالية مصدرها الخادم.',
  'notice':
      'أدلة مزود الاختبار فقط. اكتمال العملية لا يعني بالضرورة سداد الفاتورة. فحص الحالة لا ينشئ دفعة أو استرداداً جديداً.',
  'empty': 'لا توجد عمليات دفع للمراجعة.',
  'emptyNotices': 'لا توجد تنبيهات اشتراك.',
  'refresh': 'تحديث الحالة',
  'inspect': 'فحص حالة مزود الدفع',
  'confirm':
      'قراءة حالة هذه العملية من المزود المهيأ؟ لا ينشئ ذلك دفعة أو استرداداً جديداً.',
  'cancel': 'إلغاء',
  'history': 'سجل الاسترداد',
  'unknown':
      'النتيجة ما زالت غير مؤكدة. راجع السجل وحدّث الحالة قبل أي إجراء آخر.',
  'none': 'لا توجد أحداث مسجلة.',
  'next': 'التالي',
  'previous': 'السابق',
  'amount': 'المبلغ',
  'scope': 'النطاق',
  'kind': 'العملية',
  'status': 'الحالة',
  'charging': 'الشحن',
  'subscription': 'الاشتراك',
  'authorize': 'التفويض',
  'capture': 'التحصيل',
  'refund': 'استرداد مبلغ',
  'cancelOperation': 'الإلغاء',
  'prepared': 'مهيأة',
  'executing': 'قيد التنفيذ',
  'needs_review': 'تحتاج مراجعة',
  'pending': 'معلقة',
  'in_flight': 'قيد التنفيذ',
  'uncertain': 'غير مؤكدة',
  'completed': 'اكتملت العملية',
  'failed': 'فشلت',
};
String recoveryText(BuildContext c, String key) =>
    (Localizations.localeOf(c).languageCode == 'ar'
        ? recoveryAr
        : recoveryEn)[key] ??
    key;

/// Reads canonical recovery evidence. Never accepts payment credentials and
/// never retries a mutation, charges a card or infers invoice settlement.
class PaymentRecoveryView extends StatefulWidget {
  final EvApi api;
  final VoidCallback onExpired;
  final int? intent;
  final bool subscriptionNotices;
  const PaymentRecoveryView({
    super.key,
    required this.api,
    required this.onExpired,
    this.intent,
    this.subscriptionNotices = false,
  });
  @override
  State<PaymentRecoveryView> createState() => _RecoveryState();
}

class _RecoveryState extends State<PaymentRecoveryView>
    with WidgetsBindingObserver {
  ApiPage<Map<String, dynamic>>? data;
  Object? error;
  bool busy = false, uncertain = false;
  int generation = 0, target = 1;
  bool foreground = true, revoked = false, confirming = false;
  bool inspecting = false;
  late final bool Function() ownsSession;
  StreamSubscription<int>? session;
  bool get visible => foreground && !revoked && ownsSession();
  bool current(int epoch) => mounted && visible && generation == epoch;
  bool renders(ApiPage<Map<String, dynamic>>? page, int epoch) =>
      current(epoch) && page != null && identical(data, page) && !busy;
  String t(String key) => recoveryText(context, key);
  String get endpoint => widget.subscriptionNotices
      ? 'commercial/subscription-notices'
      : widget.intent == null
      ? 'commercial/payment-recovery'
      : 'commercial/payment-recovery/${widget.intent}/events';
  @override
  void initState() {
    super.initState();
    ownsSession = widget.api.sessionFence();
    final lifecycle = WidgetsBinding.instance.lifecycleState;
    foreground = lifecycle == null || lifecycle == AppLifecycleState.resumed;
    WidgetsBinding.instance.addObserver(this);
    session = widget.api.sessionEvents.listen((_) {
      if (!mounted) return;
      setState(() {
        revoked = true;
        clearPrivate();
      });
    });
    load();
  }

  void clearPrivate() {
    generation++;
    data = null;
    error = null;
    busy = false;
    uncertain = false;
    confirming = false;
    target = 1;
  }

  @override
  void didUpdateWidget(covariant PaymentRecoveryView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (!identical(oldWidget.api, widget.api) ||
        oldWidget.intent != widget.intent ||
        oldWidget.subscriptionNotices != widget.subscriptionNotices) {
      revoked = true;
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
    generation++;
    session?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  void fail(Object e) {
    data = null;
    error = e;
    if (e is ApiException && [401, 419].contains(e.status)) widget.onExpired();
  }

  void notifyTransportExpiry(Object error, EvApi api, int request) {
    // EvApi retires its old epoch before returning an authenticated denial.
    // Only the request retired by that single transition may notify the owner.
    if (mounted &&
        foreground &&
        revoked &&
        identical(widget.api, api) &&
        generation == request + 1 &&
        error is ApiException &&
        error.endsCurrentSession) {
      widget.onExpired();
    }
  }

  Future<void> load({int page = 1}) async {
    if (!visible || busy || confirming) return;
    final api = widget.api;
    final epoch = ++generation;
    target = page;
    setState(() {
      busy = true;
      error = null;
      data = null;
    });
    try {
      final result = ApiPage.fromJson(
        await api.request(endpoint, query: {'page': '$page'}),
        (v) => v,
      );
      if (widget.intent == null) {
        for (final row in result.items) {
          final amount =
              row[widget.subscriptionNotices ? 'total_minor' : 'amount_minor'];
          final digits = row['minor_units'];
          if (row['id'] is! int ||
              row['id'] <= 0 ||
              amount is! int ||
              amount < 0 ||
              digits is! int ||
              digits < 0 ||
              digits > 3 ||
              row['currency'] is! String ||
              !RegExp(r'^[A-Z]{3}$').hasMatch(row['currency'])) {
            throw const ApiException(502, 'Unsupported financial precision.');
          }
        }
      }
      if (current(epoch)) {
        setState(() {
          data = result;
          uncertain = false;
        });
      }
    } catch (e) {
      if (current(epoch)) {
        setState(() => fail(e));
      } else {
        notifyTransportExpiry(e, api, epoch);
      }
    } finally {
      if (current(epoch)) setState(() => busy = false);
    }
  }

  Future<void> inspect(
    int id,
    ApiPage<Map<String, dynamic>>? page,
    int epoch,
  ) async {
    if (id <= 0 || !renders(page, epoch) || confirming || inspecting) return;
    final api = widget.api;
    confirming = true;
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (c) => AlertDialog(
        title: Text(t('inspect')),
        content: Text(t('confirm')),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(c, false),
            child: Text(t('cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(c, true),
            child: Text(t('inspect')),
          ),
        ],
      ),
    );
    if (!renders(page, epoch)) return;
    confirming = false;
    if (confirmed != true || inspecting) return;
    inspecting = true;
    setState(() {
      busy = true;
      data = null;
      error = null;
      uncertain = false;
    });
    try {
      await api.request(
        'commercial/payment-recovery/$id/reconcile',
        method: 'POST',
        body: {},
      );
      if (current(epoch)) {
        busy = false;
        await load(page: target);
      }
    } catch (e) {
      // Lost responses and holds never cause automatic POST replay. A refresh
      // is a GET and cannot create another financial operation.
      if (current(epoch)) {
        setState(() {
          uncertain = true;
          fail(e);
        });
      } else {
        notifyTransportExpiry(e, api, epoch);
      }
    } finally {
      inspecting = false;
      if (current(epoch)) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = EvStrings.of(context), page = visible ? data : null;
    final epoch = generation;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          t(
            widget.subscriptionNotices
                ? 'notices'
                : widget.intent == null
                ? 'title'
                : 'history',
          ),
        ),
      ),
      body: RefreshIndicator(
        onRefresh: () => load(page: target),
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          padding: const EdgeInsets.all(16),
          children: [
            Text(t(widget.subscriptionNotices ? 'dunningNotice' : 'notice')),
            if (busy) const LinearProgressIndicator(),
            if (uncertain)
              Semantics(liveRegion: true, child: Text(t('unknown'))),
            if (error != null) Text(s.t(errorKey(error!))),
            TextButton(
              onPressed: visible && !busy ? () => load(page: target) : null,
              child: Text(t('refresh')),
            ),
            if (page != null && page.items.isEmpty)
              Text(
                t(
                  widget.subscriptionNotices
                      ? 'emptyNotices'
                      : widget.intent == null
                      ? 'empty'
                      : 'none',
                ),
              ),
            for (final row in page?.items ?? <Map<String, dynamic>>[])
              if (widget.subscriptionNotices)
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('${row['number']}'),
                        Text('${t('stage')}: ${row['stage']}'),
                        Text(t('${row['attention']}')),
                        Text(
                          '${t('amount')}: ${minorDecimal(row['total_minor'] as int, row['minor_units'] as int)} ${row['currency']}',
                        ),
                        Text(serverUtcTime(context, row['created_at'])),
                        if (row['subscription_id'] is int &&
                            row['subscription_id'] > 0)
                          OutlinedButton(
                            onPressed: busy
                                ? null
                                : () async {
                                    if (!renders(page, epoch)) return;
                                    await Navigator.of(context).push(
                                      MaterialPageRoute<void>(
                                        builder: (_) => SubscriptionDetailView(
                                          api: widget.api,
                                          onExpired: widget.onExpired,
                                          id: row['subscription_id'] as int,
                                        ),
                                      ),
                                    );
                                    if (current(epoch)) load(page: target);
                                  },
                            child: Text(t('subscriptionDetail')),
                          ),
                        if (row['invoice_id'] is int && row['invoice_id'] > 0)
                          OutlinedButton(
                            onPressed: busy
                                ? null
                                : () async {
                                    if (!renders(page, epoch)) return;
                                    await Navigator.of(context).push(
                                      MaterialPageRoute<void>(
                                        builder: (_) => FinancialDocumentsView(
                                          api: widget.api,
                                          onExpired: widget.onExpired,
                                          sourceKind: 'subscription_invoice',
                                          sourceId: row['invoice_id'] as int,
                                        ),
                                      ),
                                    );
                                    if (current(epoch)) load(page: target);
                                  },
                            child: Text(t('invoiceDocument')),
                          ),
                      ],
                    ),
                  ),
                )
              else
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          '#${row['id']} · ${t('status')}: ${t('${row['status']}')}',
                        ),
                        Text(serverUtcTime(context, row['created_at'])),
                        if (widget.intent == null) ...[
                          Text(
                            '${t('scope')}: ${t('${row['scope']}')} · ${t('kind')}: ${t(row['kind'] == 'cancel' ? 'cancelOperation' : '${row['kind']}')}',
                          ),
                          Text(
                            '${t('amount')}: ${minorDecimal(row['amount_minor'] as int, row['minor_units'] as int)} ${row['currency']}',
                          ),
                          // Deliberate allowlist: never render arbitrary server JSON or
                          // private provider identity, lease, observation or fingerprint.
                          Wrap(
                            spacing: 8,
                            children: [
                              TextButton(
                                onPressed: busy
                                    ? null
                                    : () {
                                        if (!renders(page, epoch)) return;
                                        Navigator.of(context).push(
                                          MaterialPageRoute<void>(
                                            builder: (_) => PaymentRecoveryView(
                                              api: widget.api,
                                              onExpired: widget.onExpired,
                                              intent: row['id'] as int,
                                            ),
                                          ),
                                        );
                                      },
                                child: Text(t('history')),
                              ),
                              if (row['id'] is int &&
                                  row['id'] > 0 &&
                                  row['provider'] == 'stripe_test' &&
                                  row['status'] != 'completed')
                                OutlinedButton(
                                  onPressed: busy
                                      ? null
                                      : () => inspect(
                                          row['id'] as int,
                                          page,
                                          epoch,
                                        ),
                                  child: Text(t('inspect')),
                                ),
                            ],
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
            if (page != null)
              Wrap(
                spacing: 12,
                children: [
                  TextButton(
                    onPressed: !busy && page.current > 1
                        ? () => load(page: page.current - 1)
                        : null,
                    child: Text(t('previous')),
                  ),
                  Text('${page.current} / ${page.last}'),
                  TextButton(
                    onPressed: !busy && page.current < page.last
                        ? () => load(page: page.current + 1)
                        : null,
                    child: Text(t('next')),
                  ),
                ],
              ),
          ],
        ),
      ),
    );
  }
}
